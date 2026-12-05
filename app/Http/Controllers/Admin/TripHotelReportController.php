<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class TripHotelReportController extends Controller
{
    private const NORMALIZED_STATUS_SQL = "LOWER(TRIM(REPLACE(REPLACE(REPLACE(REPLACE(o.booking_status, CHAR(9), ' '), CHAR(10), ' '), CHAR(11), ' '), CHAR(13), ' ')))";

    public function index(Request $request)
    {
        $input = Validator::make($request->query(), [
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'status' => ['sometimes', 'nullable', 'string', 'max:20'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ])->validate();

        $today = now();
        $from = $input['from'] ?? $today->copy()->startOfMonth()->toDateString();
        $to = $input['to'] ?? $today->copy()->endOfMonth()->toDateString();

        Validator::make(
            ['from' => $from, 'to' => $to],
            [
                'from' => ['required', 'date_format:Y-m-d'],
                'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            ],
        )->validate();

        if (Carbon::createFromFormat('Y-m-d', $from)->diffInDays(Carbon::createFromFormat('Y-m-d', $to)) > 366) {
            throw ValidationException::withMessages([
                'to' => 'The selected date range may not exceed 366 days.',
            ]);
        }

        $tenantId = TenantContext::id();
        $operations = $this->operationsInRange($from, $to, $tenantId);
        $hasCustomHotelName = Schema::hasColumn('operations', 'custom_hotel_name');
        $hotelNameExpression = $hasCustomHotelName
            ? "COALESCE(NULLIF(TRIM(o.custom_hotel_name), ''), h.name)"
            : 'h.name';
        $unassignedExpression = $hasCustomHotelName
            ? "o.trip_hotel_id IS NULL AND NULLIF(TRIM(o.custom_hotel_name), '') IS NULL"
            : 'o.trip_hotel_id IS NULL';
        $hasTotalAmount = Schema::hasColumn('operations', 'totalamount');
        $hasAmountTotal = Schema::hasColumn('operations', 'amount_total');
        $revenueExpression = $hasTotalAmount && $hasAmountTotal
            ? "COALESCE(NULLIF(o.totalamount, 0), COALESCE(o.amount_total, 0), 0)"
            : ($hasAmountTotal
                ? 'COALESCE(o.amount_total, 0)'
                : ($hasTotalAmount ? 'COALESCE(o.totalamount, 0)' : '0'));

        $summaryTotals = (clone $operations)
            ->selectRaw(
                'COUNT(*) AS bookings, '.
                'COALESCE(SUM(COALESCE(o.adults, 0) + COALESCE(o.children, 0) + COALESCE(o.infants, 0)), 0) AS passengers, '.
                "COALESCE(SUM(CASE WHEN {$unassignedExpression} THEN 1 ELSE 0 END), 0) AS unassigned_bookings"
            )
            ->first();
        $revenueTotal = (float) (clone $operations)
            ->selectRaw("COALESCE(SUM({$revenueExpression}), 0) AS revenue")
            ->value('revenue');

        $tripReports = (clone $operations)
            ->join('trips as t', function ($join) use ($tenantId): void {
                $join->on('t.id', '=', 'o.id_trip')
                    ->whereColumn('t.tenant_id', 'o.tenant_id')
                    ->where('t.tenant_id', $tenantId);
            })
            ->selectRaw(
                't.id AS trip_id, t.name AS trip_name, COUNT(*) AS bookings, '.
                'COALESCE(SUM(COALESCE(o.adults, 0) + COALESCE(o.children, 0) + COALESCE(o.infants, 0)), 0) AS passengers'
            )
            ->groupBy('t.id', 't.name')
            ->orderBy('t.name')
            ->get();

        $hotelReports = (clone $operations)
            ->leftJoin('trips_hotels as th', function ($join) use ($tenantId): void {
                $join->on('th.id', '=', 'o.trip_hotel_id')
                    ->on('th.trip_id', '=', 'o.id_trip')
                    ->whereColumn('th.tenant_id', 'o.tenant_id')
                    ->where('th.tenant_id', $tenantId);
            })
            ->leftJoin('hotels as h', function ($join) use ($tenantId): void {
                $join->on('h.id', '=', 'th.hotel_id')
                    ->whereColumn('h.tenant_id', 'th.tenant_id')
                    ->where('h.tenant_id', $tenantId);
            })
            ->selectRaw(
                "h.id AS hotel_id, {$hotelNameExpression} AS hotel_name, COUNT(*) AS bookings, ".
                'COALESCE(SUM(COALESCE(o.adults, 0) + COALESCE(o.children, 0) + COALESCE(o.infants, 0)), 0) AS passengers'
            )
            ->where(function ($query) use ($hasCustomHotelName): void {
                $query->whereNotNull('h.id');
                if ($hasCustomHotelName) {
                    $query->orWhereRaw("NULLIF(TRIM(o.custom_hotel_name), '') IS NOT NULL");
                }
            })
            ->groupBy('h.id', 'h.name')
            ->when($hasCustomHotelName, fn ($query) => $query->groupBy('o.custom_hotel_name'))
            ->orderBy('hotel_name')
            ->get();

        $tripRevenueReports = (clone $operations)
            ->join('trips as t', function ($join) use ($tenantId): void {
                $join->on('t.id', '=', 'o.id_trip')
                    ->whereColumn('t.tenant_id', 'o.tenant_id')
                    ->where('t.tenant_id', $tenantId);
            })
            ->selectRaw(
                't.id AS trip_id, t.name AS trip_name, '.
                "COALESCE(SUM({$revenueExpression}), 0) AS revenue"
            )
            ->groupBy('t.id', 't.name')
            ->orderBy('t.name')
            ->get();

        $hotelRevenueReports = (clone $operations)
            ->leftJoin('trips_hotels as th', function ($join) use ($tenantId): void {
                $join->on('th.id', '=', 'o.trip_hotel_id')
                    ->on('th.trip_id', '=', 'o.id_trip')
                    ->whereColumn('th.tenant_id', 'o.tenant_id')
                    ->where('th.tenant_id', $tenantId);
            })
            ->leftJoin('hotels as h', function ($join) use ($tenantId): void {
                $join->on('h.id', '=', 'th.hotel_id')
                    ->whereColumn('h.tenant_id', 'th.tenant_id')
                    ->where('h.tenant_id', $tenantId);
            })
            ->selectRaw(
                "h.id AS hotel_id, {$hotelNameExpression} AS hotel_name, ".
                "COALESCE(SUM({$revenueExpression}), 0) AS revenue"
            )
            ->where(function ($query) use ($hasCustomHotelName): void {
                $query->whereNotNull('h.id');
                if ($hasCustomHotelName) {
                    $query->orWhereRaw("NULLIF(TRIM(o.custom_hotel_name), '') IS NOT NULL");
                }
            })
            ->groupBy('h.id', 'h.name')
            ->when($hasCustomHotelName, fn ($query) => $query->groupBy('o.custom_hotel_name'))
            ->orderBy('hotel_name')
            ->get();

        $companyReports = collect();
        if (Schema::hasTable('companies') && Schema::hasColumn('operations', 'id_company') && Schema::hasColumn('companies', 'tenant_id')) {
            $companyReports = (clone $operations)
                ->join('companies as c', function ($join) use ($tenantId): void {
                    $join->on('c.id', '=', 'o.id_company')
                        ->where('c.tenant_id', $tenantId);
                })
                ->selectRaw(
                    'c.id AS company_id, c.name AS company_name, COUNT(*) AS bookings, '.
                    'COALESCE(SUM(COALESCE(o.adults, 0) + COALESCE(o.children, 0) + COALESCE(o.infants, 0)), 0) AS passengers, '.
                    "COALESCE(SUM({$revenueExpression}), 0) AS revenue"
                )
                ->groupBy('c.id', 'c.name')
                ->orderBy('c.name')
                ->get();
        }

        $statusRows = (clone $operations)
            ->selectRaw(
                'o.booking_status AS status, COUNT(*) AS bookings, '.
                'COALESCE(SUM(COALESCE(o.adults, 0) + COALESCE(o.children, 0) + COALESCE(o.infants, 0)), 0) AS passengers'
            )
            ->groupBy('o.booking_status')
            ->orderBy('o.booking_status')
            ->get();

        $statusReports = $statusRows
            ->groupBy(fn ($row): string => $this->normalizeStatus($row->status))
            ->map(fn ($rows, string $status): object => (object) [
                'status' => $status,
                'bookings' => (int) $rows->sum('bookings'),
                'passengers' => (int) $rows->sum('passengers'),
            ])
            ->values();

        $selectedStatus = $input['status'] ?? null;
        if ($selectedStatus !== null) {
            $selectedStatus = $this->normalizeStatus($selectedStatus);
        }

        $bookingDetails = null;
        if ($selectedStatus !== null) {
            $bookingQuery = $this->operationsInRange($from, $to, $tenantId)
                ->join('trips as t', function ($join) use ($tenantId): void {
                    $join->on('t.id', '=', 'o.id_trip')
                        ->whereColumn('t.tenant_id', 'o.tenant_id')
                        ->where('t.tenant_id', $tenantId);
                })
                ->leftJoin('trips_hotels as th', function ($join) use ($tenantId): void {
                    $join->on('th.id', '=', 'o.trip_hotel_id')
                        ->on('th.trip_id', '=', 'o.id_trip')
                        ->whereColumn('th.tenant_id', 'o.tenant_id')
                        ->where('th.tenant_id', $tenantId);
                })
                ->leftJoin('hotels as h', function ($join) use ($tenantId): void {
                    $join->on('h.id', '=', 'th.hotel_id')
                        ->whereColumn('h.tenant_id', 'th.tenant_id')
                        ->where('h.tenant_id', $tenantId);
                })
                ->select([
                    'o.booking_id AS booking_id',
                    't.name AS trip_name',
                    DB::raw("{$hotelNameExpression} AS hotel_name"),
                    'o.trip_date AS trip_date',
                    'o.adults AS adults',
                    'o.children AS children',
                    'o.infants AS infants',
                    'o.booking_status AS booking_status',
                ]);

            if ($selectedStatus === 'unknown') {
                $bookingQuery->where(function ($query): void {
                    $query->whereNull('o.booking_status')
                        ->orWhereRaw(self::NORMALIZED_STATUS_SQL.' = ?', [''])
                        ->orWhereRaw(self::NORMALIZED_STATUS_SQL.' = ?', ['unknown']);
                });
            } else {
                $bookingQuery->whereRaw(self::NORMALIZED_STATUS_SQL.' = ?', [$selectedStatus]);
            }

            $bookingDetails = $bookingQuery
                ->orderBy('o.trip_date')
                ->orderBy('o.booking_id')
                ->paginate(25, ['*'], 'page', (int) ($input['page'] ?? 1))
                ->appends([
                    'from' => $from,
                    'to' => $to,
                    'status' => $selectedStatus,
                ]);
        }

        return view('admin.pages.trip_hotel_reports', [
            'from' => $from,
            'to' => $to,
            'summary' => [
                'bookings' => (int) $summaryTotals->bookings,
                'passengers' => (int) $summaryTotals->passengers,
                'trips' => $tripReports->count(),
                'hotels' => $hotelReports->count(),
                'unassigned_bookings' => (int) $summaryTotals->unassigned_bookings,
            ],
            'tripReports' => $tripReports,
            'hotelReports' => $hotelReports,
            'companyReports' => $companyReports,
            'tripRevenueReports' => $tripRevenueReports,
            'hotelRevenueReports' => $hotelRevenueReports,
            'statusReports' => $statusReports,
            'selectedStatus' => $selectedStatus,
            'bookingDetails' => $bookingDetails,
            'revenueTotal' => $revenueTotal,
            'user' => $request->user(),
            'roleName' => 'مدير النظام',
        ]);
    }

    private function normalizeStatus(?string $status): string
    {
        $status = strtolower(trim((string) $status));

        return $status === '' || $status === 'unknown' ? 'unknown' : $status;
    }

    private function operationsInRange(string $from, string $to, ?int $tenantId): Builder
    {
        $query = DB::table('operations as o')
            ->whereBetween('o.trip_date', [$from, $to]);

        if ($tenantId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('o.tenant_id', $tenantId);
    }
}
