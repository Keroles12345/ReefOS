<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SupplierAccountingService;
use App\Support\TenantContext;
use App\Support\TenantDatabase;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

class SupplierBalanceController extends Controller
{
    public function index(Request $request, SupplierAccountingService $accounting)
    {
        $filters = $this->validatedFilters($request);
        $asOfDate = $filters['to'] ?? now()->toDateString();
        $filters['to'] = $asOfDate;

        $readinessMessage = $this->readinessMessage($accounting);
        if ($readinessMessage !== null) {
            return view('admin.pages.supplier-balances', [
                'user' => $request->user(),
                'roleName' => 'محاسب',
                'rows' => collect(),
                'summary' => [
                    'supplier_count' => 0,
                    'total_liabilities' => 0,
                    'total_payments' => 0,
                    'total_payable' => 0,
                    'total_advance' => 0,
                    'settled_count' => 0,
                ],
                'search' => $filters['search'] ?? '',
                'status' => $filters['status'] ?? '',
                'from' => $filters['from'] ?? '',
                'to' => $filters['to'],
                'asOfDate' => $asOfDate,
                'readinessMessage' => $readinessMessage,
            ]);
        }

        $query = $this->balanceQuery($filters);
        $allRows = (clone $query)->get();
        $summary = [
            'supplier_count' => $allRows->count(),
            'total_liabilities' => round((float) $allRows->sum('liabilities'), 2),
            'total_payments' => round((float) $allRows->sum('payments'), 2),
            'total_payable' => round((float) $allRows->filter(fn ($row) => $row->closing_balance > 0)->sum('closing_balance'), 2),
            'total_advance' => round(abs((float) $allRows->filter(fn ($row) => $row->closing_balance < 0)->sum('closing_balance')), 2),
            'settled_count' => $allRows->where('status', 'settled')->count(),
        ];

        $rows = (clone $query)->paginate(25)->withQueryString();

        return view('admin.pages.supplier-balances', [
            'user' => $request->user(),
            'roleName' => 'محاسب',
            'rows' => $rows,
            'summary' => $summary,
            'search' => $filters['search'] ?? '',
            'status' => $filters['status'] ?? '',
            'from' => $filters['from'] ?? '',
            'to' => $filters['to'],
            'asOfDate' => $asOfDate,
            'readinessMessage' => null,
        ]);
    }

    public function export(Request $request, SupplierAccountingService $accounting)
    {
        $this->assertDashboardReady($accounting);
        $filters = $this->validatedFilters($request);
        $filters['to'] = $filters['to'] ?? now()->toDateString();
        $rows = $this->balanceQuery($filters)->get();
        $path = tempnam(sys_get_temp_dir(), 'reef-supplier-balances-');
        if ($path === false) {
            throw new \RuntimeException('تعذر إنشاء ملف تصدير أرصدة الموردين.');
        }

        $writer = new Writer();
        try {
            $writer->openToFile($path);
            $writer->getCurrentSheet()->setName('أرصدة الموردين');
            $writer->addRow(Row::fromValues(['كشف أرصدة الموردين']));
            $writer->addRow(Row::fromValues([
                'المورد',
                'رقم الحساب',
                'الرصيد الافتتاحي',
                'المستحقات خلال الفترة',
                'المدفوعات خلال الفترة',
                'الرصيد الختامي',
                'حالة الرصيد',
                'آخر حركة',
            ], (new Style())->setFontBold()));
            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues([
                    $row->supplier_name,
                    $row->account_no,
                    (float) $row->opening_balance,
                    (float) $row->liabilities,
                    (float) $row->payments,
                    (float) $row->closing_balance,
                    match ($row->status) {
                        'payable' => 'مستحق للمورد',
                        'advance' => 'رصيد مدين / دفعة مقدمة',
                        default => 'مسدد',
                    },
                    $row->last_transaction_date,
                ]));
            }
            $writer->close();
        } catch (\Throwable $exception) {
            if (is_file($path)) {
                unlink($path);
            }

            throw $exception;
        }

        return response()->download($path, 'supplier-balances.xlsx')->deleteFileAfterSend(true);
    }

    private function readinessMessage(SupplierAccountingService $accounting): ?string
    {
        if (! $accounting->schemaReady()) {
            return 'كشف أرصدة الموردين غير متاح حتى تطبيق ترحيل محاسبة الموردين 2026_12_01_000001_add_supplier_accounting.php على قاعدة بيانات التطبيق.';
        }

        try {
            $accounting->assertPayablesParentReady();
        } catch (ValidationException $exception) {
            return $exception->errors()['supplier'][0] ?? 'تعذر التحقق من حساب ذمم الموردين 2101.';
        }

        return null;
    }

    private function assertDashboardReady(SupplierAccountingService $accounting): void
    {
        $readinessMessage = $this->readinessMessage($accounting);
        if ($readinessMessage !== null) {
            throw ValidationException::withMessages(['supplier' => $readinessMessage]);
        }
    }

    private function validatedFilters(Request $request): array
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:payable,advance,settled'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if (! empty($filters['from']) && ! empty($filters['to']) && $filters['from'] > $filters['to']) {
            throw ValidationException::withMessages([
                'to' => 'تاريخ النهاية يجب أن يكون بعد تاريخ البداية.',
            ]);
        }

        return $filters;
    }

    private function balanceQuery(array $filters)
    {
        $tenantId = TenantContext::id();
        abort_unless(TenantContext::isInitialized() && $tenantId !== null, 403, 'تعذر تحديد الشركة الحالية.');

        $from = $filters['from'] ?? null;
        $asOfDate = $filters['to'];
        $movements = TenantDatabase::table('journal_lines as jl')
            ->join('journal_entries as je', function ($join): void {
                $join->on('je.id', '=', 'jl.entry_id')
                    ->on('je.tenant_id', '=', 'jl.tenant_id');
            })
            ->where('je.status', 'posted')
            ->where('je.entry_date', '<=', $asOfDate)
            ->select('jl.tenant_id', 'jl.account_id')
            ->selectRaw(
                $from === null
                    ? '0 AS opening_movement'
                    : 'COALESCE(SUM(CASE WHEN je.entry_date < ? THEN jl.credit - jl.debit ELSE 0 END), 0) AS opening_movement',
                $from === null ? [] : [$from],
            )
            ->selectRaw(
                $from === null
                    ? 'COALESCE(SUM(jl.credit), 0) AS period_credit'
                    : 'COALESCE(SUM(CASE WHEN je.entry_date >= ? THEN jl.credit ELSE 0 END), 0) AS period_credit',
                $from === null ? [] : [$from],
            )
            ->selectRaw(
                $from === null
                    ? 'COALESCE(SUM(jl.debit), 0) AS period_debit'
                    : 'COALESCE(SUM(CASE WHEN je.entry_date >= ? THEN jl.debit ELSE 0 END), 0) AS period_debit',
                $from === null ? [] : [$from],
            )
            ->selectRaw('MAX(je.entry_date) AS last_transaction_date')
            ->groupBy('jl.tenant_id', 'jl.account_id');

        $openingExpression = '(-COALESCE(a.opening_balance, 0) + COALESCE(movement.opening_movement, 0))';
        $periodCreditExpression = 'COALESCE(movement.period_credit, 0)';
        $periodDebitExpression = 'COALESCE(movement.period_debit, 0)';
        $closingExpression = "({$openingExpression} + {$periodCreditExpression} - {$periodDebitExpression})";

        $query = TenantDatabase::table('suppliers as s')
            ->join('accounts as a', function ($join): void {
                $join->on('a.id', '=', 's.account_id')
                    ->on('a.tenant_id', '=', 's.tenant_id');
            })
            ->leftJoinSub($movements, 'movement', function ($join): void {
                $join->on('movement.account_id', '=', 'a.id')
                    ->on('movement.tenant_id', '=', 'a.tenant_id');
            })
            ->where('a.is_supplier_account', true)
            ->where('a.type', 'خصوم')
            ->select([
                's.id as supplier_id',
                's.name as supplier_name',
                'a.acc_no as account_no',
                'a.name as account_name',
                'movement.last_transaction_date',
            ])
            ->selectRaw("ROUND({$openingExpression}, 2) AS opening_balance")
            ->selectRaw("ROUND({$periodCreditExpression}, 2) AS liabilities")
            ->selectRaw("ROUND({$periodDebitExpression}, 2) AS payments")
            ->selectRaw("ROUND({$closingExpression}, 2) AS closing_balance")
            ->selectRaw(
                "CASE WHEN {$closingExpression} > 0.004 THEN 'payable' ".
                "WHEN {$closingExpression} < -0.004 THEN 'advance' ELSE 'settled' END AS status"
            );

        if ($search = trim((string) ($filters['search'] ?? ''))) {
            $query->where(function ($builder) use ($search): void {
                $builder->where('s.name', 'like', "%{$search}%")
                    ->orWhere('a.acc_no', 'like', "%{$search}%")
                    ->orWhere('a.name', 'like', "%{$search}%");
            });
        }
        if (($filters['status'] ?? '') === 'payable') {
            $query->whereRaw("{$closingExpression} > 0.004");
        } elseif (($filters['status'] ?? '') === 'advance') {
            $query->whereRaw("{$closingExpression} < -0.004");
        } elseif (($filters['status'] ?? '') === 'settled') {
            $query->whereRaw("{$closingExpression} BETWEEN -0.004 AND 0.004");
        }

        return $query->orderBy('s.name')->orderBy('s.id');
    }
}
