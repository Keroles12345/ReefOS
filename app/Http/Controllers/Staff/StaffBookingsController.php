<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Companies;
use App\Models\Currencies;
use App\Models\Extras;
use App\Models\OperationAssignment;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\Trips;
use App\Models\Trips_hotels;
use App\Models\User;
use App\Models\customers;
use App\Models\operations;
use App\Services\StaffRegionAccess;
use App\Services\SplitCurrencyPaymentAccountingService;
use App\Support\TenantDatabase;
use App\Support\SystemPermissions;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StaffBookingsController extends Controller
{
    public function collectPayments(
        Request $request,
        int $operation,
        SplitCurrencyPaymentAccountingService $payments,
        \App\Services\BookingLifecycleService $lifecycle,
        \App\Services\BookingNotificationDispatcher $notifications,
    ): \Illuminate\Http\JsonResponse {
        $staff = $this->staff();
        $booking = $this->findAccessibleBooking($operation);
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || ! \Illuminate\Support\Str::isUuid($key)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'Idempotency-Key' => 'A UUID Idempotency-Key header is required.',
            ]);
        }

        $data = $request->validate([
            'tenders' => ['required', 'array', 'min:1', 'max:20'],
            'tenders.*.payment_method' => ['required', 'string', \Illuminate\Validation\Rule::in(['cash', 'visa', 'ewallet'])],
            'tenders.*.currency_id' => ['required', 'integer', \Illuminate\Validation\Rule::exists('currencies', 'id')->where('is_active', true)],
            'tenders.*.amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
        ]);
        $result = $payments->collectStaffBatch($booking, $data['tenders'], $key);
        $updated = $booking->fresh();
        if ((float) $updated->amount_remaining <= 0.001) {
            if ($updated->booking_status === 'pending') {
                $updated = $lifecycle->transition(
                    (int) $updated->id,
                    (int) $updated->tenant_id,
                    'confirmed',
                    (int) $staff->id,
                    'Booking confirmed after staff payment collection.',
                    'user',
                    (string) $staff->id,
                );
                $notifications->dispatch($updated, 'confirmed', 'The booking was confirmed after payment collection.');
            }
            if ($updated->booking_status === 'confirmed') {
                $updated = $lifecycle->transition(
                    (int) $updated->id,
                    (int) $updated->tenant_id,
                    'paid',
                    (int) $staff->id,
                    'Booking fully paid through staff collection.',
                    'user',
                    (string) $staff->id,
                );
                $notifications->dispatch($updated, 'paid', 'The booking was fully paid.');
            }
        }

        return response()->json([
            'data' => [
                'batch_id' => $result['batch_id'],
                'replayed' => $result['replayed'],
                'payments' => $result['payments'],
                'amount_paid' => $updated->amount_paid,
                'amount_remaining' => $updated->amount_remaining,
            ],
        ], $result['replayed'] ? 200 : 201);
    }

    private const PAGE_SIZE = 10;

    private const BOOKING_STATUSES = [
        'pending',
        'confirmed',
        'paid',
        'cancelled',
        'refunded',
    ];

    public function index(Request $request)
    {
        $staff = $this->staff();
        $canViewTickets = $this->canViewTickets($staff);
        $filters = $this->validatedFilters($request, $staff);
        $relations = ['trip.region', 'tripHotel.hotel', 'customer', 'createdBy:id,name'];
        if ($canViewTickets) {
            $relations[] = 'ticket';
        }
        $bookings = $this->filteredBookings($staff, $filters)
            ->with($relations)
            ->orderByDesc('operations.id')
            ->paginate(self::PAGE_SIZE)
            ->withPath(route('staff.bookings.feed'))
            ->withQueryString();
        $bookings->setCollection(
            $bookings->getCollection()
                ->map(fn (operations $operation): array => $this->bookingRow($operation, $canViewTickets))
                ->values(),
        );

        return view('staff.bookings.index', [
            'bookings' => $bookings,
            'filters' => $filters,
            'regions' => $this->assignedRegions($staff),
        ]);
    }

    public function feed(Request $request)
    {
        $staff = $this->staff();
        $canViewTickets = $this->canViewTickets($staff);
        $canViewBookings = SystemPermissions::allows($staff, 'staff_bookings', 'view');
        $canUpdateBookings = SystemPermissions::allows($staff, 'staff_bookings', 'update');
        $filters = $this->validatedFilters($request, $staff);
        $relations = ['trip.region', 'tripHotel.hotel', 'customer', 'createdBy:id,name'];
        if ($canViewTickets) {
            $relations[] = 'ticket';
        }
        $bookings = $this->filteredBookings($staff, $filters)
            ->with($relations)
            ->orderByDesc('operations.id')
            ->paginate(self::PAGE_SIZE)
            ->withQueryString();

        $rows = $bookings->getCollection()
            ->map(fn (operations $operation): array => $this->bookingRow($operation, $canViewTickets))
            ->values();

        return response()->json([
            'html' => view('staff.bookings.partials.rows', [
                'bookings' => $rows,
                'canViewBookings' => $canViewBookings,
                'canUpdateBookings' => $canUpdateBookings,
                'canViewTickets' => $canViewTickets,
            ])->render(),
            'nextPageUrl' => $bookings->nextPageUrl(),
            'hasMore' => $bookings->hasMorePages(),
            'summary' => __('عرض :from إلى :to من أصل :total حجز', [
                'from' => number_format($bookings->firstItem() ?? 0),
                'to' => number_format($bookings->lastItem() ?? 0),
                'total' => number_format($bookings->total()),
            ]),
        ]);
    }

    public function show(int $operation)
    {
        $staff = $this->staff();
        $canViewTickets = $this->canViewTickets($staff);
        $booking = $this->findAccessibleBooking($operation, $canViewTickets);
        $relations = ['trip.region', 'tripHotel.hotel', 'customer', 'currency'];
        if ($canViewTickets) {
            $relations[] = 'ticket';
        }
        $booking->load($relations);
        $this->prepareBookingDetails($booking, $canViewTickets);
        $extraIds = TenantDatabase::table('operation_extras')
            ->where('operation_id', $booking->id)
            ->pluck('extra_id')
            ->all();
        $extraNames = $extraIds === []
            ? collect()
            : Extras::query()->whereIn('id', $extraIds)->get(['id', 'name'])->keyBy('id');
        $booking->setAttribute('extras', collect($extraIds)
            ->map(fn ($id) => ['name' => $extraNames->get($id)?->name])
            ->filter()
            ->values()
            ->all());
        $unappliedAdvanceAmount = 0.0;
        if (Schema::hasColumn('payments', 'unapplied_base_amount')) {
            $unappliedAdvanceAmount = (float) Payment::query()
                ->where('operation_id', $booking->id)
                ->whereIn('status', ['succeeded', 'partially_refunded', 'refunded'])
                ->whereNotNull('journal_entry_id')
                ->get(['amount', 'amount_refunded', 'unapplied_base_amount'])
                ->sum(function (Payment $payment): float {
                    $refundRatio = (float) $payment->amount > 0
                        ? min(1, (float) $payment->amount_refunded / (float) $payment->amount)
                        : 0;

                    return (float) $payment->unapplied_base_amount * (1 - $refundRatio);
                });
        }

        return view('staff.bookings.show', [
            'booking' => $booking,
            'extras' => $booking->extras,
            'unappliedAdvanceAmount' => round($unappliedAdvanceAmount, 2),
            'bookingRow' => $this->bookingRow($booking, $canViewTickets),
            'paymentMethods' => $this->paymentMethodOptions(),
            'currencies' => currency()->allForTenant()
                ->map(fn (Currencies $currency): array => [
                    'id' => (int) $currency->id,
                    'name' => (string) $currency->name,
                    'code' => (string) $currency->code,
                    'exchange_rate' => (float) $currency->exchange_rate,
                ])
                ->values(),
        ]);
    }

    public function edit(int $operation)
    {
        $staff = $this->staff();
        $canViewTickets = $this->canViewTickets($staff);
        $booking = $this->findAccessibleBooking($operation, $canViewTickets);
        $relations = ['trip.region', 'tripHotel.hotel', 'customer', 'currency'];
        if ($canViewTickets) {
            $relations[] = 'ticket';
        }
        $booking->load($relations);
        $this->prepareBookingDetails($booking, $canViewTickets);
        $selectedExtraIds = TenantDatabase::table('operation_extras')
            ->where('operation_id', $booking->id)
            ->pluck('extra_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
        $financialLocked = $this->isFinanciallyLocked($booking);
        $tripScheduleLocked = $this->hasPostedAccountingEntry($booking)
            || $this->hasResourceAssignments($booking);
        $booking->setAttribute('extra_ids', $selectedExtraIds);

        $editData = array_merge(
            $this->editOptions($staff, $booking),
            [
                'operation' => $booking,
                'booking' => $booking,
                'selectedExtraIds' => $selectedExtraIds,
                'financialEditable' => ! $financialLocked,
                'tripScheduleEditable' => ! $tripScheduleLocked,
                'financialEditBlockedReason' => $financialLocked
                    ? 'Financial fields are locked because recorded payments or posted accounting entries exist.'
                    : null,
            ],
        );
        if ($canViewTickets) {
            $editData['ticketUrl'] = $booking->ticket_url;
        }

        return view('staff.bookings.edit', $editData);
    }

    public function update(Request $request, int $operation)
    {
        $staff = $this->staff();
        // Avoid returning field-validation details for an ID the staff member
        // cannot access; the transaction below repeats this lookup under lock.
        $existingBooking = $this->findAccessibleBooking($operation);
        if ($this->isFinanciallyLocked($existingBooking)) {
            $existingExtraIds = TenantDatabase::table('operation_extras')
                ->where('operation_id', $existingBooking->id)
                ->pluck('extra_id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();
            $lockedDefaults = [
                'extras' => $existingExtraIds,
                'currency_id' => $existingBooking->id_currency,
                'price' => max(
                    0,
                    (float) $existingBooking->subtotal
                    - (float) $existingBooking->amount_extra
                    + (float) $existingBooking->amount_discount,
                ),
                'discount' => $existingBooking->amount_discount,
                'rate_tax' => $existingBooking->rate_tax,
                'method_payment' => $existingBooking->method_payment,
                'paid' => $existingBooking->amount_paid,
                'company_id' => $existingBooking->id_company,
                'trip_id' => $existingBooking->id_trip,
                'adults' => $existingBooking->adults,
                'children' => $existingBooking->children,
                'infants' => $existingBooking->infants,
            ];
            foreach ($lockedDefaults as $key => $value) {
                if (! array_key_exists($key, $request->all())) {
                    $request->merge([$key => $value]);
                }
            }
        }
        if ($this->hasPostedAccountingEntry($existingBooking)
            || $this->hasResourceAssignments($existingBooking)) {
            foreach ([
                'trip_id' => $existingBooking->id_trip,
                'trip_date' => $existingBooking->trip_date?->format('Y-m-d') ?? (string) $existingBooking->trip_date,
            ] as $key => $value) {
                if (! array_key_exists($key, $request->all())) {
                    $request->merge([$key => $value]);
                }
            }
        }
        $input = $request->all();
        // The original booking form calls this field "info"; accept it for
        // compatibility while using "infants" in the edit form contract.
        if (! array_key_exists('infants', $input) && array_key_exists('info', $input)) {
            $input['infants'] = $input['info'];
            $request->merge(['infants' => $input['info']]);
        }
        $withoutTransfer = in_array(
            strtolower((string) $request->input('without_transfer', '0')),
            ['1', 'true', 'on', 'yes'],
            true,
        );
        if ($withoutTransfer) {
            $request->merge(['pick_time' => null]);
        }

        $validated = $request->validate([
            'customer_id' => ['nullable', 'integer'],
            'company_id' => ['required', 'integer'],
            'trip_id' => ['required', 'integer'],
            'hotel_id' => ['nullable', 'integer'],
            'hotel_name' => ['required', 'string', 'max:255'],
            'without_transfer' => ['nullable', 'boolean'],
            'pick_time' => $withoutTransfer
                ? ['exclude']
                : ['nullable', 'date_format:H:i'],
            'trip_date' => ['required', 'date_format:Y-m-d'],
            'trip_time' => ['required', 'date_format:H:i'],
            'adults' => ['required', 'integer', 'min:0'],
            'children' => ['required', 'integer', 'min:0'],
            'infants' => ['required', 'integer', 'min:0'],
            'number_room' => ['nullable', 'string', 'max:50'],
            'extras' => ['nullable', 'array'],
            'extras.*' => ['required', 'integer', 'distinct'],
            'currency_id' => ['required', 'integer'],
            'price' => ['required', 'numeric', 'min:0'],
            'discount' => ['required', 'numeric', 'min:0'],
            'rate_tax' => ['required', 'numeric', 'min:0', 'max:100'],
            'paid' => ['nullable', 'numeric', 'min:0'],
            'remarks' => ['nullable', 'string', 'max:5000'],
        ]);
        $validated['without_transfer'] = $withoutTransfer;
        $validated['method_payment'] = $existingBooking->method_payment ?: 'credit';

        $updated = DB::transaction(function () use ($validated, $staff, $operation): operations {
            // Every lookup starts from the regional-access query and then locks
            // the row to prevent an access/financial-state race during editing.
            $booking = StaffRegionAccess::operationQuery($staff)
                ->whereKey($operation)
                ->lockForUpdate()
                ->firstOrFail();

            $trip = StaffRegionAccess::tripQuery($staff)
                ->whereKey($validated['trip_id'])
                ->where('trips.status', true)
                ->first();
            if (! $trip) {
                throw ValidationException::withMessages([
                    'trip_id' => 'Select an active trip in one of your assigned regions.',
                ]);
            }

            $company = Companies::query()
                ->where('status', true)
                ->whereKey($validated['company_id'])
                ->first();
            if (! $company) {
                throw ValidationException::withMessages([
                    'company_id' => 'Select an active company in this tenant.',
                ]);
            }

            if (! empty($validated['customer_id']) && ! customers::query()->whereKey($validated['customer_id'])->exists()) {
                throw ValidationException::withMessages([
                    'customer_id' => 'Select a customer in this tenant.',
                ]);
            }

            $hotelId = isset($validated['hotel_id']) ? (int) $validated['hotel_id'] : null;
            $hotelName = trim($validated['hotel_name']);
            $withoutTransfer = (bool) ($validated['without_transfer'] ?? false);
            $pickupTime = $withoutTransfer ? null : ($validated['pick_time'] ?? null);
            if ($hotelId !== null) {
                if (! StaffRegionAccess::canAccessTripHotel($hotelId, (int) $trip->id, $staff)) {
                    throw ValidationException::withMessages([
                        'hotel_id' => 'Select an active hotel linked to the selected trip and an assigned region.',
                    ]);
                }
                $hotelLink = Trips_hotels::query()->whereKey($hotelId)->firstOrFail();
                $hotelName = (string) ($hotelLink->hotel?->name ?? $hotelName);
                $pickupTime = $withoutTransfer ? null : ($validated['pick_time'] ?? $hotelLink->pickup_time);
            } else {
                if (! Schema::hasColumn('operations', 'custom_hotel_name')) {
                    throw ValidationException::withMessages([
                        'hotel_name' => 'Custom hotel names are unavailable until the required database update is applied.',
                    ]);
                }
                if ($hotelName === '') {
                    throw ValidationException::withMessages([
                        'hotel_name' => 'Enter a hotel name or select a linked hotel.',
                    ]);
                }
                if (! $withoutTransfer && ! $pickupTime) {
                    throw ValidationException::withMessages([
                        'pick_time' => 'A pickup time is required when transfer is enabled for a custom hotel.',
                    ]);
                }
            }
            if ($withoutTransfer && ! Schema::hasColumn('operations', 'without_transfer')) {
                throw ValidationException::withMessages([
                    'without_transfer' => 'This option is unavailable until the required database update is applied.',
                ]);
            }

            $financialLocked = $this->isFinanciallyLocked($booking);
            $currencyQuery = Currencies::query()->whereKey($validated['currency_id']);
            if (! $financialLocked) {
                $currencyQuery->where('is_active', true);
            }
            $currency = $currencyQuery->first();
            if (! $currency) {
                throw ValidationException::withMessages([
                    'currency_id' => 'Select an active currency.',
                ]);
            }

            $accountingEntryLocked = $this->hasPostedAccountingEntry($booking);
            $resourceAssignmentsExist = $this->hasResourceAssignments($booking);
            $extraIds = array_values(array_unique(array_map('intval', $validated['extras'] ?? [])));
            if ($financialLocked) {
                $currentExtraRows = TenantDatabase::table('operation_extras')
                    ->where('operation_id', $booking->id)
                    ->orderBy('extra_id')
                    ->get(['extra_id', 'price', 'quantity', 'amount_total']);
                $currentExtraIds = $currentExtraRows->pluck('extra_id')
                    ->map(fn ($id): int => (int) $id)
                    ->sort()
                    ->values()
                    ->all();
                $requestedExtraIds = $extraIds;
                sort($requestedExtraIds);
                $lockedContextErrors = [];
                foreach ([
                    'company_id' => ['value' => $validated['company_id'], 'current' => $booking->id_company],
                    'trip_id' => ['value' => $validated['trip_id'], 'current' => $booking->id_trip],
                    'adults' => ['value' => $validated['adults'], 'current' => $booking->adults],
                    'children' => ['value' => $validated['children'], 'current' => $booking->children],
                    'infants' => ['value' => $validated['infants'], 'current' => $booking->infants],
                ] as $field => $values) {
                    if ((int) $values['value'] !== (int) $values['current']) {
                        $lockedContextErrors[$field] = 'This field cannot be changed while payment or accounting records are locked.';
                    }
                }
                if ($lockedContextErrors !== []) {
                    throw ValidationException::withMessages($lockedContextErrors);
                }

                $expectedPrice = max(
                    0,
                    (float) $booking->subtotal
                    - (float) $booking->amount_extra
                    + (float) $booking->amount_discount,
                );
                $financialInputChanged = $requestedExtraIds !== $currentExtraIds
                    || (int) $currency->id !== (int) $booking->id_currency
                    || abs((float) $validated['price'] - $expectedPrice) > 0.009
                    || abs((float) $validated['discount'] - (float) $booking->amount_discount) > 0.009
                    || abs((float) $validated['rate_tax'] - (float) $booking->rate_tax) > 0.009
                    || (string) $validated['method_payment'] !== (string) $booking->method_payment
                    || abs((float) ($validated['paid'] ?? 0) - (float) $booking->amount_paid) > 0.009;
                if ($financialInputChanged) {
                    throw ValidationException::withMessages([
                        'financials' => 'Financial details cannot be changed while recorded payments or posted accounting entries exist.',
                    ]);
                }

                $pricedExtras = $currentExtraRows->map(fn ($row): array => [
                    'extra_id' => (int) $row->extra_id,
                    'price' => (float) $row->price,
                    'quantity' => (int) $row->quantity,
                    'amount_total' => (float) $row->amount_total,
                ]);
                $financialValues = [
                    'id_currency' => (int) $booking->id_currency,
                    'price_adult' => (float) $booking->price_adult,
                    'price_child' => (float) $booking->price_child,
                    'price_infant' => (float) $booking->price_infant,
                    'subtotal' => (float) $booking->subtotal,
                    'amount_extra' => (float) $booking->amount_extra,
                    'amount_discount' => (float) $booking->amount_discount,
                    'rate_tax' => (float) $booking->rate_tax,
                    'amount_tax' => (float) $booking->amount_tax,
                    'amount_total' => (float) $booking->amount_total,
                    'totalamount' => (float) $booking->totalamount,
                    'method_payment' => (string) $booking->method_payment,
                    'amount_paid' => (float) $booking->amount_paid,
                    'amount_remaining' => (float) $booking->amount_remaining,
                    'status_payment' => (string) $booking->status_payment,
                ];
            } else {
                $egpCurrencyId = Currencies::query()->where('code', 'EGP')->value('id');
                $companyPrices = TenantDatabase::table('prices_company')
                    ->where('id_company', $company->id)
                    ->where('id_trip', $trip->id)
                    ->where('id_currency', $egpCurrencyId)
                    ->first();
                if (! $companyPrices) {
                    throw ValidationException::withMessages([
                        'company_id' => 'No base prices are configured for this company and trip.',
                    ]);
                }

                $tenantCurrencyRate = TenantDatabase::table('tenant_currency_rates')
                    ->where('currency_id', $currency->id)
                    ->value('exchange_rate');
                $currencyRate = $tenantCurrencyRate !== null
                    ? (float) $tenantCurrencyRate
                    : (float) $currency->exchange_rate;
                if ($currencyRate <= 0) {
                    throw ValidationException::withMessages([
                        'currency_id' => 'The selected currency has an invalid exchange rate.',
                    ]);
                }

                $extras = $extraIds === []
                    ? collect()
                    : Extras::query()->whereIn('id', $extraIds)->where('status', true)->get();
                if ($extras->count() !== count($extraIds)) {
                    throw ValidationException::withMessages([
                        'extras' => 'One or more selected extras are unavailable in this tenant.',
                    ]);
                }

                $guestCount = (int) $validated['adults']
                    + (int) $validated['children']
                    + (int) $validated['infants'];
                $pricedExtras = $extras->map(function (Extras $extra) use ($currencyRate, $guestCount): array {
                    $unitPrice = round((float) $extra->price / $currencyRate, 2);

                    return [
                        'extra_id' => $extra->id,
                        'price' => $unitPrice,
                        'quantity' => $guestCount,
                        'amount_total' => round($unitPrice * $guestCount, 2),
                    ];
                });
                $extraAmount = round((float) $pricedExtras->sum('amount_total'), 2);
                $subtotal = max(0, (float) $validated['price'] + $extraAmount - (float) $validated['discount']);
                $taxAmount = round($subtotal * (float) $validated['rate_tax'] / 100, 2);
                $total = round($subtotal + $taxAmount, 2);
                $paid = (float) ($validated['paid'] ?? 0);
                if ($paid > $total) {
                    throw ValidationException::withMessages([
                        'paid' => 'The recorded amount cannot exceed the booking total.',
                    ]);
                }

                $priceAdult = round((float) $companyPrices->price_adult / $currencyRate, 2);
                $priceChild = round((float) $companyPrices->price_child / $currencyRate, 2);
                $priceInfant = round((float) $companyPrices->price_infant / $currencyRate, 2);
                $financialValues = [
                    'id_currency' => (int) $currency->id,
                    'price_adult' => $priceAdult,
                    'price_child' => $priceChild,
                    'price_infant' => $priceInfant,
                    'subtotal' => $subtotal,
                    'amount_extra' => $extraAmount,
                    'amount_discount' => (float) $validated['discount'],
                    'rate_tax' => (float) $validated['rate_tax'],
                    'amount_tax' => $taxAmount,
                    'amount_total' => $total,
                    'totalamount' => round($total * $currencyRate, 2),
                    'method_payment' => $validated['method_payment'],
                    'amount_paid' => $paid,
                    'amount_remaining' => max(0, $total - $paid),
                    'status_payment' => $paid >= $total && $total > 0
                        ? 'paid'
                        : ($paid > 0 ? 'partial' : 'pending'),
                ];
            }
            if ($financialValues['status_payment'] !== (string) $booking->status_payment) {
                throw ValidationException::withMessages([
                    'paid' => 'The edit would change the booking payment state. Use the existing payment workflow to change it.',
                ]);
            }
            if ($booking->booking_status === 'paid' && $financialValues['status_payment'] !== 'paid') {
                throw ValidationException::withMessages([
                    'paid' => 'A paid booking must remain fully paid; use the existing payment workflow to change its payment state.',
                ]);
            }
            if (! $financialLocked) {
                $extrasChanged = $this->extrasDiffer($booking, $pricedExtras);
                $financiallyChanged = $extrasChanged || $this->financialValuesDiffer($booking, $financialValues);
                if ($financiallyChanged && $this->hasRecordedPayments($booking)) {
                    throw ValidationException::withMessages([
                        'financials' => 'Financial details cannot be changed while recorded payments exist.',
                    ]);
                }
                if ($financiallyChanged && $accountingEntryLocked) {
                    throw ValidationException::withMessages([
                        'financials' => 'Financial details cannot be changed after accounting entries have been posted.',
                    ]);
                }
            }
            if (($accountingEntryLocked || $resourceAssignmentsExist)
                && ((int) $validated['trip_id'] !== (int) $booking->id_trip
                    || (string) $validated['trip_date'] !== ($booking->trip_date?->format('Y-m-d') ?? (string) $booking->trip_date))) {
                throw ValidationException::withMessages([
                    'trip_date' => 'The trip and date cannot be changed while accounting entries or resource assignments are linked to this booking.',
                ]);
            }

            $bookingValues = [
                'customer_id' => $validated['customer_id'] ?? null,
                'id_company' => $company->id,
                'id_trip' => $trip->id,
                'trip_hotel_id' => $hotelId,
                'time_pickup' => $pickupTime,
                'trip_date' => $validated['trip_date'],
                'trip_time' => $validated['trip_time'],
                'adults' => $validated['adults'],
                'children' => $validated['children'],
                'infants' => $validated['infants'],
                'number_room' => $validated['number_room'] ?? null,
                'remarks' => $validated['remarks'] ?? null,
            ];
            if (Schema::hasColumn('operations', 'custom_hotel_name')) {
                $bookingValues['custom_hotel_name'] = $hotelId === null ? $hotelName : null;
            }
            if (Schema::hasColumn('operations', 'without_transfer')) {
                $bookingValues['without_transfer'] = $withoutTransfer;
            }
            $booking->fill($bookingValues + $financialValues);
            $booking->save();

            if (! $financialLocked) {
                TenantDatabase::table('operation_extras')
                    ->where('operation_id', $booking->id)
                    ->delete();
                foreach ($pricedExtras as $extra) {
                    TenantDatabase::table('operation_extras')->insert([
                        'tenant_id' => $booking->tenant_id,
                        'operation_id' => $booking->id,
                        'extra_id' => $extra['extra_id'],
                        'price' => $extra['price'],
                        'quantity' => $extra['quantity'],
                        'amount_total' => $extra['amount_total'],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            $ticket = Ticket::query()->where('operation_id', $booking->id)->first();
            if ($ticket && $booking->trip_date && $booking->trip_time) {
                $ticket->expires_at = Carbon::parse($booking->trip_date.' '.$booking->trip_time)->addHours(2);
                $ticket->save();
            }

            return $booking->fresh();
        });

        return redirect()
            ->route('staff.bookings.show', $updated->id)
            ->with('status', 'Booking updated.');
    }

    private function staff(): User
    {
        $staff = Auth::guard('staff')->user();
        abort_unless($staff instanceof User, 403);

        return $staff;
    }

    private function findAccessibleBooking(int $id, bool $includeTicket = false): operations
    {
        $relations = ['trip.region', 'tripHotel.hotel', 'customer'];
        if ($includeTicket) {
            $relations[] = 'ticket';
        }

        return StaffRegionAccess::operationQuery($this->staff())
            ->with($relations)
            ->whereKey($id)
            ->firstOrFail();
    }

    /**
     * @return array{q: ?string, region_id: ?int, trip_date_from: ?string, trip_date_to: ?string, booking_status: ?string}
     */
    private function validatedFilters(Request $request, User $staff): array
    {
        $regionIds = StaffRegionAccess::regionIds($staff);
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'region_id' => ['nullable', 'integer', Rule::in($regionIds)],
            'trip_date_from' => ['nullable', 'date_format:Y-m-d'],
            'trip_date_to' => ['nullable', 'date_format:Y-m-d'],
            'booking_status' => ['nullable', Rule::in(self::BOOKING_STATUSES)],
            'cursor' => ['nullable', 'string', 'max:2048'],
        ]);
        if (! empty($validated['trip_date_from']) && ! empty($validated['trip_date_to'])
            && $validated['trip_date_from'] > $validated['trip_date_to']) {
            throw ValidationException::withMessages([
                'trip_date_to' => 'The end date must be on or after the start date.',
            ]);
        }

        return [
            'q' => isset($validated['q']) ? trim($validated['q']) : null,
            'region_id' => isset($validated['region_id']) ? (int) $validated['region_id'] : null,
            'trip_date_from' => $validated['trip_date_from'] ?? null,
            'trip_date_to' => $validated['trip_date_to'] ?? null,
            'booking_status' => $validated['booking_status'] ?? null,
        ];
    }

    private function filteredBookings(User $staff, array $filters): Builder
    {
        // Always scope region access first; user-controlled filters are applied
        // only after the authenticated staff member's operation scope exists.
        $query = StaffRegionAccess::operationQuery($staff);

        if ($filters['q'] !== null && $filters['q'] !== '') {
            $search = '%'.$filters['q'].'%';
            $query->where(function (Builder $query) use ($search): void {
                $query->where('operations.booking_id', 'like', $search)
                    ->orWhereHas('customer', fn (Builder $customer) => $customer->where('name', 'like', $search))
                    ->when(Schema::hasColumn('operations', 'custom_hotel_name'), fn (Builder $query) => $query->orWhere('operations.custom_hotel_name', 'like', $search))
                    ->orWhereHas('tripHotel.hotel', fn (Builder $hotel) => $hotel->where('name', 'like', $search));
            });
        }
        if ($filters['region_id'] !== null) {
            $query->whereHas('trip', fn (Builder $trip) => $trip->where('region_id', $filters['region_id']));
        }
        if ($filters['trip_date_from'] !== null) {
            $query->whereDate('operations.trip_date', '>=', $filters['trip_date_from']);
        }
        if ($filters['trip_date_to'] !== null) {
            $query->whereDate('operations.trip_date', '<=', $filters['trip_date_to']);
        }
        if ($filters['booking_status'] !== null) {
            $query->where('operations.booking_status', $filters['booking_status']);
        }

        return $query;
    }

    private function bookingRow(operations $booking, bool $canViewTickets): array
    {
        $row = [
            'id' => (int) $booking->id,
            'booking_id' => (string) $booking->booking_id,
            'trip_date' => $booking->trip_date?->format('Y-m-d') ?? (string) $booking->trip_date,
            'trip_time' => (string) $booking->trip_time,
            'customer_name' => (string) ($booking->customer?->name ?? ''),
            'created_by_name' => (string) ($booking->createdBy?->name ?? ''),
            'hotel_name' => (string) ($booking->tripHotel?->hotel?->name ?? $booking->custom_hotel_name ?? ''),
            'region_name' => (string) ($booking->trip?->region?->name ?? ''),
            'booking_status' => (string) $booking->booking_status,
            'payment_status' => (string) $booking->status_payment,
            'show_url' => route('staff.bookings.show', $booking->id),
            'edit_url' => route('staff.bookings.edit', $booking->id),
        ];
        if ($canViewTickets) {
            $ticket = $booking->ticket;
            $row['ticket_id'] = $ticket ? (int) $ticket->id : null;
            $row['ticket_url'] = $ticket ? route('operation.ticket.download', $ticket) : null;
        }

        return $row;
    }

    private function canViewTickets(User $staff): bool
    {
        return SystemPermissions::allows($staff, 'tickets', 'view');
    }

    private function assignedRegions(User $staff)
    {
        return $staff->regions()
            ->where('regions.is_active', true)
            ->orderBy('regions.name')
            ->get(['regions.id', 'regions.name']);
    }

    private function editOptions(User $staff, operations $booking): array
    {
        $trips = StaffRegionAccess::tripQuery($staff)
            ->where('trips.status', true)
            ->orderBy('trips.name')
            ->get(['trips.id', 'trips.name', 'trips.region_id']);
        $currencies = Currencies::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code'])
            ->map(fn (Currencies $currency): array => [
                'id' => (int) $currency->id,
                'name' => (string) $currency->name,
                'code' => (string) $currency->code,
            ])
            ->values();
        $regionIds = StaffRegionAccess::regionIds($staff);
        $hotels = $trips->isEmpty() || $regionIds === []
            ? collect()
            : TenantDatabase::table('trips_hotels as th')
            ->join('trips as t', 't.id', '=', 'th.trip_id')
            ->join('hotels as h', 'h.id', '=', 'th.hotel_id')
            ->whereColumn('t.tenant_id', 'th.tenant_id')
            ->whereColumn('h.tenant_id', 'th.tenant_id')
            ->whereIn('th.trip_id', $trips->pluck('id')->all())
            ->where('th.status', true)
            ->where('t.status', true)
            ->where('h.status', true)
            ->whereColumn('h.region_id', 't.region_id')
            ->whereIn('h.region_id', $regionIds)
            ->orderBy('h.name')
            ->get([
                'th.id',
                'th.trip_id',
                'h.name',
                'th.pickup_time',
            ])
            ->map(fn ($link): array => [
                'id' => (int) $link->id,
                'trip_id' => (int) $link->trip_id,
                'name' => (string) $link->name,
                'pickup_time' => $link->pickup_time,
            ]);

        return [
            'trips' => $trips,
            'activeTrips' => $trips,
            'regions' => $this->assignedRegions($staff),
            'companies' => Companies::query()->where('status', true)->orderBy('name')->get(['id', 'name']),
            'customers' => customers::query()->orderBy('name')->get(['id', 'name']),
            'currencies' => $currencies,
            'paymentMethods' => $this->paymentMethodOptions(),
            'extras' => Extras::query()->where('status', true)->orderBy('name')->get(['id', 'name', 'price']),
            'hotels' => $hotels,
            'activeHotels' => $hotels,
        ];
    }

    private function paymentMethodOptions(): array
    {
        return [
            ['value' => 'cash', 'label' => __('نقدًا')],
            ['value' => 'visa', 'label' => __('بطاقة بنكية')],
            ['value' => 'ewallet', 'label' => __('محفظة إلكترونية')],
        ];
    }

    private function prepareBookingDetails(operations $booking, bool $canViewTickets): void
    {
        $booking->setAttribute('customer_name', $booking->customer?->name);
        $booking->setAttribute('company_name', Companies::query()
            ->whereKey($booking->id_company)
            ->value('name'));
        $booking->setAttribute('trip_name', $booking->trip?->name);
        $booking->setAttribute('region_name', $booking->trip?->region?->name);
        $booking->setAttribute(
            'hotel_name',
            $booking->tripHotel?->hotel?->name ?? $booking->custom_hotel_name,
        );
        $booking->setAttribute('currency_name', $booking->currency?->name);
        $booking->setAttribute('price', max(
            0,
            (float) $booking->subtotal
            - (float) $booking->amount_extra
            + (float) $booking->amount_discount,
        ));
        $booking->setAttribute('discount', $booking->amount_discount);
        $booking->setAttribute('paid', $booking->amount_paid);
        if ($canViewTickets) {
            $booking->setAttribute('ticket_id', $booking->ticket?->id);
            $booking->setAttribute(
                'ticket_url',
                $booking->ticket ? route('operation.ticket.download', $booking->ticket) : null,
            );
        }
    }

    private function isFinanciallyLocked(operations $booking): bool
    {
        return $this->hasRecordedPayments($booking) || $this->hasPostedAccountingEntry($booking);
    }

    private function financialValuesDiffer(operations $booking, array $values): bool
    {
        foreach ($values as $key => $value) {
            $current = $booking->getAttribute($key);
            if (is_numeric($value) && is_numeric($current)) {
                if (abs((float) $value - (float) $current) > 0.009) {
                    return true;
                }
            } elseif ((string) $value !== (string) $current) {
                return true;
            }
        }

        return false;
    }

    private function extrasDiffer(operations $booking, $pricedExtras): bool
    {
        $current = TenantDatabase::table('operation_extras')
            ->where('operation_id', $booking->id)
            ->orderBy('extra_id')
            ->get(['extra_id', 'price', 'quantity', 'amount_total'])
            ->map(fn ($row): array => [
                'extra_id' => (int) $row->extra_id,
                'price' => round((float) $row->price, 2),
                'quantity' => (int) $row->quantity,
                'amount_total' => round((float) $row->amount_total, 2),
            ])->values()->all();
        $candidate = $pricedExtras->map(fn (array $row): array => [
            'extra_id' => (int) $row['extra_id'],
            'price' => round((float) $row['price'], 2),
            'quantity' => (int) $row['quantity'],
            'amount_total' => round((float) $row['amount_total'], 2),
        ])->sortBy('extra_id')->values()->all();

        return $current !== $candidate;
    }

    private function hasRecordedPayments(operations $booking): bool
    {
        return Schema::hasTable('payments')
            && Payment::query()->where('operation_id', $booking->id)->exists();
    }

    private function hasResourceAssignments(operations $booking): bool
    {
        return Schema::hasTable('operation_assignments')
            && OperationAssignment::query()->where('operation_id', $booking->id)->exists();
    }

    private function hasPostedAccountingEntry(operations $booking): bool
    {
        if (! Schema::hasColumn('operations', 'accounting_entry_id') || ! $booking->accounting_entry_id
            || ! Schema::hasTable('journal_entries')) {
            return false;
        }

        return TenantDatabase::table('journal_entries')
            ->where('id', $booking->accounting_entry_id)
            ->where('status', 'posted')
            ->exists();
    }
}
