<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Companies;
use App\Models\Currencies;
use App\Models\customers;
use App\Models\Extras;
use App\Models\operations;
use App\Models\Ticket;
use App\Services\BookingLifecycleService;
use App\Services\BookingNotificationDispatcher;
use App\Services\SplitCurrencyPaymentAccountingService;
use App\Services\StaffRegionAccess;
use App\Notifications\CustomerTicketNotification;
use App\Support\TenantDatabase;
use App\Support\SystemPermissions;
use App\Support\TicketMailTransportGuard;
use BaconQrCode\Renderer\Image\Svg;
use BaconQrCode\Writer;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class StaffOperations extends Controller
{
    public function showOperation()
    {
        $staff = Auth::guard('staff')->user();
        $trips = StaffRegionAccess::tripQuery($staff)->with('images')->get();

        return view('staff.Operations.dasboardOperations', compact('trips'));
    }

    public function store($trip)
    {
        // Get trip
        $staff = Auth::guard('staff')->user();
        $regionIds = StaffRegionAccess::regionIds($staff);
        abort_if($regionIds === [], 403, 'لا توجد مناطق مرتبطة بحسابك. تواصل مع الإدارة.');

        $tripModel = StaffRegionAccess::tripQuery($staff)
            ->where('name', $trip)
            ->first();

        if (! $tripModel) {
            return back()->with('error', 'الرحلة غير موجودة.');
        }
        $tripName = $tripModel->name;

        // Resolve the company's default booking entity from the signed-in staff member's tenant.
        $company = Companies::query()
            ->where('tenant_id', $staff->tenant_id)
            ->where('status', true)
            ->orderBy('id')
            ->first();

        if (! $company) {
            return back()->with('error', 'لا توجد شركة مسجلة لحساب شركتك.');
        }

        // Get active hotels for this trip
        $hotels = TenantDatabase::table('trips_hotels as th')
            ->join('hotels as h', 'th.hotel_id', '=', 'h.id')
            ->where('th.trip_id', $tripModel->id)
            ->where('th.status', true)
            ->where('h.status', true)
            ->where('h.region_id', $tripModel->region_id)
            ->select('th.id', 'h.name', 'th.pickup_time')
            ->get();
        $currencies = currency()->allForTenant();
        $companies = Companies::query()
            ->where('tenant_id', $staff->tenant_id)
            ->where('status', true)
            ->orderBy('name')
            ->get(['id', 'name']);
        $prices_company = TenantDatabase::table('prices_company')
            ->select('price_adult', 'price_child', 'price_infant')
            ->where('id_company', $company->id)
            ->where('id_trip', $tripModel->id)
            ->where('id_currency', Currencies::query()->where('code', 'EGP')->value('id'))
            ->first();
        // Get active extras
        $exterTrips = Extras::where('status', 1)->get();

        if ($exterTrips->isEmpty()) {
            return back()->with('error', 'لا توجد خدمات إضافية متاحة.');
        }

        $prefix = date('ym');

        $lastBooking = operations::where('booking_id', 'like', $prefix.'%')
            ->orderByDesc('booking_id')
            ->first();

        if ($lastBooking) {
            $lastNumber = (int) substr($lastBooking->booking_id, 4);
            $nextNumber = $lastNumber + 1;
        } else {
            $nextNumber = 1;
        }

        // Example: 26090001
        $bookingId = $prefix.str_pad(
            $nextNumber,
            4,
            '0',
            STR_PAD_LEFT
        );

        // Current logged-in user
        $byCreated = $staff->id;

        // Create operation
        $operation = operations::create([
            'booking_id' => $bookingId,
            'id_trip' => $tripModel->id,
            'id_company' => $company->id,
            'trip_date' => today(),
            'trip_time' => now()->format('H:i:s'),
            'by_created' => $byCreated,
        ]);

        if (! $operation) {
            return back()->with('error', 'حدث خطأ أثناء إنشاء العملية.');
        }

        // Store only the values needed after redirect
        session([
            'tripName' => $tripName,
            'bookingId' => $bookingId,
            'hotels' => $hotels,
            'exterTrips' => $exterTrips,
            'currencies' => $currencies,
            'companies' => $companies,
            'company_id' => $company->id,
            'prices_company' => $prices_company,
        ]);

        return redirect()->route('created.operations');
    }

    public function showCreatedOperations(Request $request)
    {
        $operation = $this->sessionOperation();
        $customersList = customers::query()
            ->where('tenant_id', $operation->tenant_id)
            ->orderBy('name')
            ->get(['id', 'name', 'email']);
        $currencies = currency()->allForTenant()
            ->map(fn (Currencies $currency): array => [
                'id' => (int) $currency->id,
                'name' => (string) $currency->name,
                'code' => (string) $currency->code,
                'symbol' => (string) $currency->symbol,
                'exchange_rate' => (float) $currency->exchange_rate,
            ])
            ->values();

        return view('staff.Operations.createOperations', [
            'operation' => $operation,
            'customersList' => $customersList,
            'paymentMethods' => [
                ['value' => 'cash', 'label' => __('نقدًا')],
                ['value' => 'visa', 'label' => __('بطاقة بنكية')],
                ['value' => 'ewallet', 'label' => __('محفظة إلكترونية')],
            ],
            'currencies' => $currencies,
        ]);
    }

    public function cancelOperation()
    {
        $operation = $this->sessionOperation();
        TenantDatabase::table('operation_extras')->where('operation_id', $operation->id)->delete();
        $operation->delete();

        session()->forget([
            'tripName',
            'bookingId',
            'hotels',
            'exterTrips',
            'currencies',
            'companies',
            'company_id',
            'prices_company',
            'currency_id',
            'currency_rate',
        ]);

        return redirect()
            ->route('operatoins.dashboard')
            ->with('success', 'تم إلغاء الحجز.');
    }

    public function updateCompanyPrices(Request $request)
    {
        $validated = $request->validate([
            'company_id' => ['required', 'integer', 'tenant_exists:companies,id'],
        ]);

        $operation = $this->sessionOperation();
        $company = Companies::where('status', true)->findOrFail($validated['company_id']);
        $prices = TenantDatabase::table('prices_company')
            ->select('price_adult', 'price_child', 'price_infant')
            ->where('id_company', $company->id)
            ->where('id_trip', $operation->id_trip)
            ->where('id_currency', Currencies::query()->where('code', 'EGP')->value('id'))
            ->first();

        if (! $prices) {
            return response()->json([
                'message' => 'No prices are configured for this company and trip.',
            ], 422);
        }

        session([
            'company_id' => $company->id,
            'prices_company' => $prices,
        ]);

        return response()->json([
            'company_id' => $company->id,
            'prices' => [
                'adult' => (float) $prices->price_adult,
                'child' => (float) $prices->price_child,
                'infant' => (float) $prices->price_infant,
            ],
        ]);
    }

    public function storeCustomer(Request $request)
    {
        $operation = $this->sessionOperation();

        try {

            // Validate customer data
            $validated = $request->validate([
                'name' => 'required|string|max:255',

                'email' => [
                    'nullable',
                    'email',
                    'max:255',
                    Rule::unique('customers', 'email')->where('tenant_id', $operation->tenant_id),
                ],

                'phone' => [
                    'nullable',
                    'string',
                    'max:50',
                    Rule::unique('customers', 'phone')->where('tenant_id', $operation->tenant_id),
                ],

                'address' => 'nullable|string|max:255',

                'notes' => 'nullable|string',

            ], [

                'name.required' => 'Customer name is required.',

                'email.email' => 'Please enter a valid email address.',

                'email.unique' => 'This email already exists.',

                'phone.unique' => 'This phone number already exists.',

            ]);

        } catch (ValidationException $e) {

            // Return to the form with the entered data and errors
            return redirect()
                ->back()
                ->withInput()
                ->with('customer_form', true)
                ->withErrors($e->errors());
        }

        // Create customer
        $customer = new customers([
            'name' => $validated['name'],
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ]);
        $customer->tenant_id = $operation->tenant_id;
        $customer->save();

        // Attach customer to operation
        $operation->update([
            'customer_id' => $customer->id,
        ]);

        // Success
        return redirect()
            ->back()
            ->with('success', 'Customer added successfully.');

    }

    public function saveOperation(
        Request $request,
        BookingLifecycleService $lifecycle,
        BookingNotificationDispatcher $notifications,
        TicketMailTransportGuard $ticketMailTransportGuard,
        ?SplitCurrencyPaymentAccountingService $paymentAccounting = null,
    ) {
        $paymentAccounting = $paymentAccounting ?: app(SplitCurrencyPaymentAccountingService::class);
        try {
            $withoutTransfer = in_array(
                strtolower((string) $request->input('without_transfer', '0')),
                ['1', 'true', 'on', 'yes'],
                true,
            );
            $request->merge([
                'method_payment' => $request->filled('method_payment')
                    ? $request->input('method_payment')
                    : 'credit',
                'paid' => $request->filled('paid') ? $request->input('paid') : 0,
            ]);
            if ($withoutTransfer) {
                $request->merge([
                    'pick_time' => null,
                    'method_payment' => 'credit',
                    'paid' => 0,
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Validation
            |--------------------------------------------------------------------------
            */

            $validated = $request->validate([
                'trip_date' => ['required', 'date'],
                'trip_time' => ['required'],

                'adults' => ['required', 'integer', 'min:0'],
                'children' => ['required', 'integer', 'min:0'],
                'info' => ['required', 'integer', 'min:0'],

                'extras' => ['nullable', 'array'],
                'extras.*' => ['integer', 'tenant_exists:extras,id'],

                'company_id' => [
                    'required',
                    'integer',
                    'tenant_exists:companies,id',
                ],

                'customer_id' => ['nullable', 'integer', 'tenant_exists:customers,id'],

                'hotel_id' => ['nullable', 'integer', 'tenant_exists:trips_hotels,id'],
                'hotel_name' => ['required', 'string', 'max:255'],
                'pick_time' => $withoutTransfer
                    ? ['exclude']
                    : ['nullable', 'date_format:H:i'],
                'without_transfer' => ['nullable', 'boolean'],

                'currency_id' => [
                    'required',
                    'integer',
                    'exists:currencies,id',
                ],

                'price' => ['required', 'numeric', 'min:0'],
                'discount' => ['required', 'numeric', 'min:0'],
                'rate_tax' => ['required', 'numeric', 'min:0'],

                'method_payment' => [
                    'sometimes',
                    'in:cash,credit',
                ],

                'paid' => [
                    'nullable',
                    'numeric',
                    'min:0',
                ],
                'tenders' => ['sometimes', 'array', 'min:1', 'max:20'],
                'tenders.*.payment_method' => ['required_with:tenders', 'string', Rule::in(['cash', 'visa', 'ewallet'])],
                'tenders.*.currency_id' => ['required_with:tenders', 'integer', Rule::exists('currencies', 'id')->where('is_active', true)],
                'tenders.*.amount' => ['required_with:tenders', 'numeric', 'gt:0', 'max:999999999'],
            ]);
            $validated['method_payment'] = $withoutTransfer
                ? 'credit'
                : ($validated['method_payment'] ?? 'credit');
            $validated['paid'] = $withoutTransfer
                ? 0
                : (float) ($validated['paid'] ?? 0);
            $validated['without_transfer'] = $withoutTransfer;
            if (! empty($validated['tenders']) && (float) ($validated['paid'] ?? 0) > 0) {
                throw ValidationException::withMessages([
                    'paid' => 'Use either the legacy paid field or tender rows, not both.',
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Database Transaction
            |--------------------------------------------------------------------------
            */

            $result = DB::transaction(function () use ($validated, $lifecycle, $paymentAccounting) {

                /*
                |--------------------------------------------------------------------------
                | Get Operation
                |--------------------------------------------------------------------------
                */

                $operation = $this->sessionOperation();
                $selectedCustomerId = isset($validated['customer_id'])
                    ? (int) $validated['customer_id']
                    : null;
                $hotelId = isset($validated['hotel_id'])
                    ? (int) $validated['hotel_id']
                    : null;
                $customHotelName = trim((string) ($validated['hotel_name'] ?? ''));
                $staff = Auth::guard('staff')->user();
                $hasCustomHotelName = Schema::hasColumn('operations', 'custom_hotel_name');
                $hasWithoutTransfer = Schema::hasColumn('operations', 'without_transfer');

                if ($validated['without_transfer'] && ! $hasWithoutTransfer) {
                    throw ValidationException::withMessages([
                        'without_transfer' => 'يرجى تطبيق تحديث قاعدة البيانات قبل استخدام خيار بدون ترانسفير.',
                    ]);
                }

                if ($hotelId !== null) {
                    if (! StaffRegionAccess::canAccessTripHotel($hotelId, (int) $operation->id_trip, $staff)) {
                        throw ValidationException::withMessages([
                            'hotel_id' => 'الفندق المحدد لا يتبع إحدى المناطق المصرح بها لحسابك.',
                        ]);
                    }
                } else {
                    if (! $hasCustomHotelName) {
                        throw ValidationException::withMessages([
                            'hotel_name' => 'الإدخال اليدوي للفندق غير متاح حتى تطبيق تحديث قاعدة البيانات.',
                        ]);
                    }

                    if ($customHotelName === '') {
                        throw ValidationException::withMessages([
                            'hotel_name' => 'يرجى اختيار فندق أو كتابة اسم الفندق.',
                        ]);
                    }

                    if (! $validated['without_transfer'] && empty($validated['pick_time'])) {
                        throw ValidationException::withMessages([
                            'pick_time' => 'يرجى تحديد وقت الالتقاط للفندق المكتوب يدويًا.',
                        ]);
                    }

                    if (! StaffRegionAccess::canAccessTrip((int) $operation->id_trip, $staff)) {
                        throw ValidationException::withMessages([
                            'hotel_name' => 'الرحلة المحددة لا تتبع إحدى المناطق المصرح بها لحسابك.',
                        ]);
                    }
                }

                /*
                |--------------------------------------------------------------------------
                | Get Company
                |--------------------------------------------------------------------------
                */

                $company = Companies::where('status', true)
                    ->findOrFail($validated['company_id']);

                /*
                |--------------------------------------------------------------------------
                | Get Company Prices
                |--------------------------------------------------------------------------
                */

                $pricesCompany = TenantDatabase::table('prices_company')
                    ->where('id_company', $company->id)
                    ->where('id_trip', $operation->id_trip)
                    ->where('id_currency', Currencies::query()->where('code', 'EGP')->value('id'))
                    ->firstOrFail();

                /*
                |--------------------------------------------------------------------------
                | Currency
                |--------------------------------------------------------------------------
                */

                currency()->set($validated['currency_id']);

                $currency = currency()->selected();

                $currencyRate = currency()->rate();

                if ($currencyRate <= 0) {
                    throw new \Exception('سعر العملة غير صحيح.');
                }

                /*
                |--------------------------------------------------------------------------
                | Base Prices
                |--------------------------------------------------------------------------
                |
                | الأسعار الموجودة في prices_company هي EGP
                |
                */

                $baseAdult = (float) ($pricesCompany->price_adult ?? 0);
                $baseChild = (float) ($pricesCompany->price_child ?? 0);
                $baseInfant = (float) ($pricesCompany->price_infant ?? 0);

                /*
                |--------------------------------------------------------------------------
                | Convert EGP -> Selected Currency
                |--------------------------------------------------------------------------
                */

                $priceAdult = currency()->convert($baseAdult);
                $priceChild = currency()->convert($baseChild);
                $priceInfant = currency()->convert($baseInfant);

                /*
                |--------------------------------------------------------------------------
                | Selected Extras
                |--------------------------------------------------------------------------
                */

                $selectedExtras = Extras::whereIn(
                    'id',
                    $validated['extras'] ?? []
                )
                    ->where('status', true)
                    ->get();

                /*
                |--------------------------------------------------------------------------
                | Delete Old Extras
                |--------------------------------------------------------------------------
                */

                TenantDatabase::table('operation_extras')
                    ->where('operation_id', $operation->id)
                    ->delete();

                /*
                |--------------------------------------------------------------------------
                | Save Selected Extras
                |--------------------------------------------------------------------------
                */

                $guestCount = (int) $validated['adults']
                    + (int) $validated['children']
                    + (int) $validated['info'];
                $extraAmount = 0;

                foreach ($selectedExtras as $extra) {

                    $extraPrice = round(currency()->convert(
                        (float) $extra->price
                    ), 2);
                    $extraTotal = round($extraPrice * $guestCount, 2);

                    TenantDatabase::table('operation_extras')->insert([
                        'operation_id' => $operation->id,
                        'extra_id' => $extra->id,
                        'price' => $extraPrice,
                        'quantity' => $guestCount,
                        'amount_total' => $extraTotal,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $extraAmount += $extraTotal;
                }
                $extraAmount = round($extraAmount, 2);

                /*
                |--------------------------------------------------------------------------
                | Save Session Data
                |--------------------------------------------------------------------------
                */

                session([
                    'company_id' => $company->id,
                    'prices_company' => $pricesCompany,
                    'currency_id' => $currency->id,
                    'currency_rate' => $currencyRate,
                ]);

                /*
                |--------------------------------------------------------------------------
                | Calculate Subtotal
                |--------------------------------------------------------------------------
                */

                $calculatedPrice = round(
                    ($priceAdult * (int) $validated['adults'])
                    + ($priceChild * (int) $validated['children'])
                    + ($priceInfant * (int) $validated['info']),
                    2,
                );
                $discount = round((float) $validated['discount'], 2);
                $subtotal = max(
                    0,
                    $calculatedPrice
                    + $extraAmount
                    - $discount
                );

                /*
                |--------------------------------------------------------------------------
                | Calculate Tax
                |--------------------------------------------------------------------------
                */

                $taxAmount = $subtotal
                    * (float) $validated['rate_tax']
                    / 100;

                /*
                |--------------------------------------------------------------------------
                | Calculate Total
                |--------------------------------------------------------------------------
                */

                $total = $subtotal + $taxAmount;

                /*
                |--------------------------------------------------------------------------
                | Keep Permanent EGP Total
                |--------------------------------------------------------------------------
                */

                $totalAmountEgp = round(
                    $total * $currencyRate,
                    2
                );

                /*
                |--------------------------------------------------------------------------
                | Calculate Paid
                |--------------------------------------------------------------------------
                */

                $initialTenders = $validated['tenders'] ?? [];
                if ($initialTenders === [] && $validated['method_payment'] === 'cash' && (float) ($validated['paid'] ?? 0) > 0) {
                    $initialTenders[] = [
                        'payment_method' => 'cash',
                        'currency_id' => (int) $validated['currency_id'],
                        'amount' => (float) $validated['paid'],
                    ];
                }
                $paid = 0.0;

                /*
                |--------------------------------------------------------------------------
                | Update Operation
                |--------------------------------------------------------------------------
                */

                if ($hasCustomHotelName) {
                    $operation->custom_hotel_name = $hotelId === null
                        ? $customHotelName
                        : null;
                }
                if ($hasWithoutTransfer) {
                    $operation->without_transfer = $validated['without_transfer'];
                }

                $operation->update([

                    'id_company' => $company->id,

                    'customer_id' => $selectedCustomerId,

                    'status' => 'complete',

                    'trip_date' => $validated['trip_date'],

                    'trip_time' => $validated['trip_time'],

                    'trip_hotel_id' => $hotelId,

                    'id_currency' => $validated['currency_id'],

                    'time_pickup' => $validated['without_transfer'] ? null : ($validated['pick_time'] ?? null),

                    /*
                    |--------------------------------------------------------------------------
                    | Guests
                    |--------------------------------------------------------------------------
                    */

                    'adults' => $validated['adults'],

                    'children' => $validated['children'],

                    'infants' => $validated['info'],

                    /*
                    |--------------------------------------------------------------------------
                    | Prices
                    |--------------------------------------------------------------------------
                    */

                    'price_adult' => $priceAdult,

                    'price_child' => $priceChild,

                    'price_infant' => $priceInfant,

                    /*
                    |--------------------------------------------------------------------------
                    | Financial Data
                    |--------------------------------------------------------------------------
                    */

                    'subtotal' => $subtotal,

                    'amount_extra' => $extraAmount,

                    'amount_discount' => $validated['discount'],

                    'rate_tax' => $validated['rate_tax'],

                    'amount_tax' => $taxAmount,

                    'amount_total' => $total,

                    /*
                    | Permanent EGP amount
                    */
                    'totalamount' => $totalAmountEgp,

                    'method_payment' => $validated['method_payment'],

                    'amount_paid' => $paid,

                    'amount_remaining' => max(
                        0,
                        $total - $paid
                    ),

                    /*
                    |--------------------------------------------------------------------------
                    | Payment Status
                    |--------------------------------------------------------------------------
                    */

                    'status_payment' => $paid >= $total && $total > 0

                            ? 'paid'

                            : (
                                $paid > 0
                                    ? 'partial'
                                    : 'pending'
                            ),
                ]);
                $operation->refresh();
                if ($initialTenders !== []) {
                    $paymentAccounting->collectStaffBatch($operation, $initialTenders, (string) Str::uuid());
                    $operation->refresh();
                    $paid = (float) $operation->amount_paid;
                }
                $operation = $lifecycle->transition(
                    (int) $operation->id,
                    (int) $operation->tenant_id,
                    'confirmed',
                    (int) Auth::guard('staff')->id(),
                    'Booking completed through staff operations.',
                    'user',
                    (string) Auth::guard('staff')->id(),
                );
                if ($paid >= $total && $total > 0) {
                    $operation = $lifecycle->transition(
                        (int) $operation->id,
                        (int) $operation->tenant_id,
                        'paid',
                        (int) Auth::guard('staff')->id(),
                        'Booking was fully paid when recorded.',
                        'user',
                        (string) Auth::guard('staff')->id(),
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Ticket
                |--------------------------------------------------------------------------
                */

                $ticket = Ticket::where(
                    'operation_id',
                    $operation->id
                )->first();

                if (! $ticket) {

                    $expiresAt = Carbon::parse(
                        Carbon::parse(
                            $operation->trip_date
                        )->format('Y-m-d')
                        .' '
                        .$operation->trip_time
                    )->addHours(2);

                    $ticket = Ticket::create([

                        'operation_id' => $operation->id,

                        'ticket_code' => 'HST-'
                            .now()->format('Y')
                            .'-'
                            .str_pad(
                                $operation->id,
                                6,
                                '0',
                                STR_PAD_LEFT
                            ),

                        'token' => Str::random(40),

                        'status' => 'active',

                        'expires_at' => $expiresAt,
                    ]);
                }

                return [
                    'ticket' => $ticket,
                    'operation' => $operation,
                    'paid' => $paid,
                ];
            });
            $ticket = $result['ticket'];
            $notifications->dispatch($result['operation'], 'created', 'A new booking was recorded by staff.');
            $notifications->dispatch($result['operation'], 'confirmed', 'The booking was confirmed.');
            if ($result['paid'] > 0) {
                $notifications->dispatch($result['operation'], 'payment_update', 'A booking payment was recorded.');
            }
            if ($result['operation']->booking_status === 'paid') {
                $notifications->dispatch($result['operation'], 'paid', 'The booking was fully paid.');
            }

            $customer = $result['operation']->customer;
            $customerEmail = trim((string) ($customer?->email ?? ''));
            if (
                $customer !== null
                && $customerEmail !== ''
                && filter_var($customerEmail, FILTER_VALIDATE_EMAIL) !== false
            ) {
                try {
                    $ticketMailTransportGuard->assertDeliveryCapable();

                    Notification::route('mail', $customerEmail)->notify(
                        new CustomerTicketNotification($ticket->ticket_code, $ticket->token)
                    );
                } catch (\Throwable $emailException) {
                    Log::warning('Customer ticket email could not be sent.', [
                        'tenant_id' => $result['operation']->tenant_id,
                        'operation_id' => $result['operation']->id,
                        'ticket_id' => $ticket->id,
                        'exception' => get_class($emailException),
                    ]);

                    return redirect()
                        ->route('operatoins.dashboard')
                        ->with('error', 'تعذر إرسال رابط التذكرة. تحقق من إعدادات البريد.');
                }

                return redirect()
                    ->route('operatoins.dashboard')
                    ->with('success', 'تم إرسال رابط التذكرة إلى بريد العميل.');
            }

            if ($customer !== null) {
                return redirect()
                    ->route('operation.ticket.download', $ticket)
                    ->with('ticket_email_warning', 'لا يوجد بريد إلكتروني صالح لهذا العميل. يمكنك تنزيل التذكرة يدويًا.');
            }

            return redirect()->route('operation.ticket.download', $ticket);

        } catch (ValidationException $e) {

            /*
            |--------------------------------------------------------------------------
            | Validation Error
            |--------------------------------------------------------------------------
            |
            | Laravel handles validation automatically.
            |
            */

            throw $e;
        } catch (\Throwable $e) {

            /*
            |--------------------------------------------------------------------------
            | Log Error
            |--------------------------------------------------------------------------
            */

            Log::error('Save Operation Error', [

                'message' => $e->getMessage(),

                'file' => $e->getFile(),

                'line' => $e->getLine(),

                'request' => $request->except([
                    '_token',
                ]),

                'booking_id' => session('bookingId'),

            ]);

            /*
            |--------------------------------------------------------------------------
            | Return Back With Request Data
            |--------------------------------------------------------------------------
            */

            $paymentSetupMessages = [
                'Split-currency payment accounting is not installed. Apply the approved additive schema migration first.'
                    => 'لم يكتمل حفظ الحجز أو تسجيل الدفعة؛ تحديث محاسبة العملات غير مثبت. يرجى إبلاغ مسؤول النظام لتثبيت التحديث وإعداد الحسابات، ثم إعادة المحاولة.',
                'Atomic payment batches are not installed.'
                    => 'لم يكتمل حفظ الحجز أو تسجيل الدفعة؛ مكوّن تسجيل الدفعات غير مثبت. يرجى إبلاغ مسؤول النظام لاستكمال إعداد المحاسبة، ثم إعادة المحاولة.',
                'Payment accounting accounts are not configured for this tenant.'
                    => 'لم يكتمل حفظ الحجز أو تسجيل الدفعة؛ إعداد حسابات الدفع غير مكتمل. يرجى من مسؤول النظام فتح «إعداد طرق الدفع» وربط طريقة الدفع والعملة بالحساب المناسب وإكمال الحسابات الأساسية، ثم إعادة المحاولة.',
            ];
            $paymentSetupMessage = $e instanceof HttpExceptionInterface
                ? ($paymentSetupMessages[$e->getMessage()] ?? null)
                : null;
            $message = $paymentSetupMessage
                ?? (app()->environment('local')
                    ? $e->getMessage()
                    : 'حدث خطأ أثناء حفظ الحجز، برجاء المحاولة مرة أخرى.');

            return redirect()
                ->back()
                ->withInput()
                ->with('error', $message);
        }
    }

    public function ticketDownloadPage(Ticket $ticket)
    {
        $this->authorizeStaffTicket($ticket);
        $ticket->loadMissing(['operation.currency', 'operation.tripHotel.hotel']);

        return view('staff.Operations.ticket-download', [
            'ticket' => $ticket,
            'pdfUrl' => route('operation.ticket.pdf', $ticket),
        ]);
    }

    public function ticketPdf(Ticket $ticket)
    {
        $this->authorizeStaffTicket($ticket);
        $ticket->loadMissing(['operation.currency', 'operation.tripHotel.hotel']);
        $pdf = $this->ticketsPdf([$ticket]);

        return $pdf->download(($ticket->operation?->booking_id ?: $ticket->ticket_code).'.pdf');
    }

    public function printSelectedBookingTickets(Request $request)
    {
        $staff = Auth::guard('staff')->user();
        abort_unless($staff && SystemPermissions::allows($staff, 'tickets', 'view'), 403);

        $validated = $request->validate([
            'ticket_ids' => ['required', 'array', 'min:1', 'max:60'],
            'ticket_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
        ]);
        $operationIds = array_map('intval', $validated['ticket_ids']);
        $accessibleOperationIds = StaffRegionAccess::operationQuery($staff)
            ->whereIn('operations.id', $operationIds)
            ->select('operations.id');
        $tickets = Ticket::query()
            ->with(['operation.currency', 'operation.tripHotel.hotel'])
            ->whereIn('operation_id', $accessibleOperationIds)
            ->whereIn('operation_id', $operationIds)
            ->get()
            ->keyBy('operation_id');

        if ($tickets->count() !== count($operationIds)) {
            throw ValidationException::withMessages([
                'ticket_ids' => 'Select only bookings in your assigned regions that have tickets.',
            ]);
        }

        $orderedTickets = collect($operationIds)
            ->map(fn (int $operationId): Ticket => $tickets->get($operationId))
            ->all();

        return $this->ticketsPdf($orderedTickets)->stream('staff-booking-tickets.pdf');
    }

    /**
     * @param  array<int, Ticket>  $tickets
     */
    private function ticketsPdf(array $tickets)
    {
        $companyIds = collect($tickets)
            ->map(fn (Ticket $ticket) => $ticket->operation?->id_company)
            ->filter()
            ->unique()
            ->values();
        $companies = Companies::query()
            ->whereIn('id', $companyIds)
            ->get()
            ->keyBy('id');
        $logoPath = public_path('images/reefos-logo.png');
        if (! is_file($logoPath)) {
            $logoPath = base_path('public_html/images/reefos-logo.png');
        }
        $companyLogo = is_file($logoPath)
            ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath))
            : null;
        $ticketCards = collect($tickets)
            ->map(function (Ticket $ticket) use ($companies, $companyLogo): array {
                $render = new Svg;
                $render->setWidth(200);
                $render->setHeight(200);
                $qrCode = base64_encode((new Writer($render))->writeString(
                    route('operation.ticket', $ticket->token)
                ));
                $company = $companies->get($ticket->operation?->id_company);

                return [
                    'ticket' => $ticket,
                    'qrCode' => $qrCode,
                    'companyName' => $company?->name ?: 'ReefOS',
                    'companyLogo' => $companyLogo,
                ];
            })
            ->all();

        return Pdf::loadView('staff.Operations.ticket-pdf', compact('ticketCards'))
            ->setPaper('A4', 'portrait');
    }

    private function authorizeStaffTicket(Ticket $ticket): void
    {
        $staff = Auth::guard('staff')->user();

        abort_unless(
            $staff
                && $ticket->operation_id
                && StaffRegionAccess::operationQuery($staff)
                    ->whereKey($ticket->operation_id)
                    ->exists(),
            404
        );
    }

    public function showTicket(string $token)
    {
        $ticket = Ticket::query()
            ->where('token', $token)
            ->firstOrFail();
        $ticket->loadMissing(['operation.currency', 'operation.tripHotel.hotel']);

        if (
            $ticket->status == 'active' &&
            $ticket->expires_at &&
            now()->greaterThan($ticket->expires_at)
        ) {
            $ticket->update([
                'status' => 'expired',
            ]);
        }

        $renderer = new Svg;

        $renderer->setWidth(200);
        $renderer->setHeight(200);

        $qrCode = base64_encode(
            (new Writer($renderer))->writeString(
                route('operation.ticket', $ticket->token)
            )
        );

        return view(
            'staff.Operations.ticket',
            compact('ticket', 'qrCode')
        );
    }

    private function sessionOperation(): operations
    {
        return operations::query()
            ->where('booking_id', session('bookingId'))
            ->where('by_created', Auth::guard('staff')->id())
            ->firstOrFail();
    }
}
