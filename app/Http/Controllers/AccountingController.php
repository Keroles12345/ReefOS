<?php

namespace App\Http\Controllers;

use App\Models\accounts;
use App\Models\Currencies;
use App\Models\User;
use App\Support\TenantContext;
use App\Support\TenantDatabase;
use App\Support\SystemPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;

class AccountingController extends Controller
{
    private const BACKUP_TABLES = ['users', 'accounts', 'suppliers', 'regions', 'journal_entries', 'journal_lines', 'settings', 'audit_log', 'employee_custody_deposits', 'company_collection_deposits', 'supplier_transactions', 'inventory_items', 'inventory_movements'];

    private const BACKUP_FORMAT_V1 = 'smartaccounting-mysql-v1';

    private const BACKUP_FORMAT_V2 = 'smartaccounting-mysql-v2';

    private const BACKUP_FORMAT_V3 = 'smartaccounting-mysql-v3';

    private const ENTRY_TYPES = ['عادي', 'تسوية', 'افتتاحي', 'إقفال'];

    private const ACCOUNT_TYPES = ['أصول', 'خصوم', 'حقوق ملكية', 'إيرادات', 'مصروفات', 'أخرى'];

    private const MAX_CASH_TRANSFER_AMOUNT = '9999999999999.99';

    private const USER_ROLES = ['admin', 'accountant', 'viewer', 'account_user', 'staff', 'supervisor', 'customer'];

    public function loginForm()
    {
        return view('login');
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string'],
        ]);
        $key = Str::transliterate(Str::lower($data['username']).'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withErrors(['username' => 'تم حظر تسجيل الدخول مؤقتًا — حاول بعد 5 دقائق'])->onlyInput('username');
        }

        $user = User::where('username', $data['username'])->first();
        if (! $user || ! $this->passwordMatches($data['password'], $user->password_hash)) {
            RateLimiter::hit($key, 300);

            $message = $user && ! in_array(password_get_info($user->password_hash)['algoName'], ['bcrypt', 'argon2i', 'argon2id'], true)
                ? 'كلمة المرور القديمة تحتاج إعادة ضبط بواسطة مدير النظام'
                : 'اسم المستخدم أو كلمة المرور غير صحيحة';

            return back()->withErrors(['username' => $message])->onlyInput('username');
        }

        if (! in_array($user->role, ['admin', 'accountant', 'viewer'], true)) {
            return back()->withErrors(['username' => 'هذا النوع من المستخدمين يسجل الدخول من صفحة الأدمن فقط'])->onlyInput('username');
        }

        Auth::guard('admin')->login($user);
        RateLimiter::clear($key);
        $request->session()->regenerate();
        $this->audit($user->name, 'تسجيل دخول');

        return redirect('/accounting');
    }

    public function logout(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->audit($user->name, 'تسجيل خروج');
        Auth::guard('admin')->logout();
        $request->session()->regenerate();

        return redirect('/admin');
    }

    public function forgotForm()
    {
        return view('forgot', ['step' => 'ask', 'question' => '', 'username' => '']);
    }

    public function forgot(Request $request)
    {
        $rateKey = Str::transliterate('forgot|'.$request->ip());
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            return back()->withErrors(['username' => 'محاولات كثيرة، يرجى الانتظار 5 دقائق'])->withInput();
        }
        $username = trim((string) $request->input('username'));
        $user = User::where('username', $username)->first();
        if (! $user) {
            RateLimiter::hit($rateKey, 300);

            return back()->withErrors(['username' => 'لا يوجد مستخدم بهذا الاسم'])->withInput();
        }

        if ($request->input('act') !== 'setup') {
            if (! $user->security_question || ! $user->security_answer_hash) {
                RateLimiter::hit($rateKey, 300);

                return back()->withErrors(['username' => 'هذا الحساب لا يوجد له سؤال أمان — تواصل مع مدير النظام'])->withInput();
            }

            return view('forgot', ['step' => 'answer', 'question' => $user->security_question, 'username' => $username]);
        }

        $request->validate([
            'answer' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:8', 'regex:/[A-Za-z]/', 'regex:/\d/'],
        ], [
            'new_password.regex' => 'كلمة المرور يجب أن تحتوي على حروف وأرقام',
        ]);
        if (! $this->passwordMatches(trim($request->input('answer')), $user->security_answer_hash)) {
            RateLimiter::hit($rateKey, 300);

            return view('forgot', [
                'step' => 'answer',
                'question' => $user->security_question,
                'username' => $username,
            ])->withErrors(['answer' => 'إجابة سؤال الأمان غير صحيحة']);
        }

        $user->password = $request->input('new_password');
        $user->password_hash = Hash::make($request->input('new_password'));
        $user->save();
        RateLimiter::clear($rateKey);
        $this->audit($user->name, 'استعادة كلمة مرور', 'تم تغيير كلمة المرور عبر سؤال الأمان');

        return view('forgot', ['step' => 'done', 'question' => '', 'username' => $username, 'ok' => 'تم تغيير كلمة المرور بنجاح — يمكنك الآن تسجيل الدخول']);
    }

    public function page(string $view)
    {
        $data = $this->viewData();
        if ($view === 'accounts') {
            $data['currencies'] = Currencies::query()
                ->where('is_active', true)
                ->orderBy('code')
                ->get(['id', 'name', 'code']);
        }

        return view('admin.pages.'.$view, $data);
    }

    public function cashPage()
    {
        $tenantId = TenantContext::id();
        abort_if($tenantId === null, 403);

        abort_if(
            ! Schema::hasColumn('accounts', 'currency_id')
                || ! Schema::hasColumn('journal_lines', 'currency_id')
                || ! Schema::hasColumn('journal_lines', 'currency_amount'),
            503,
            'دعم عملات الحسابات غير مثبت بعد.',
        );

        $accounts = TenantDatabase::table('accounts')
            ->where('type', 'أصول')
            ->where('is_cashbox', true)
            ->where('is_active', true)
            ->orderByRaw('CAST(acc_no AS UNSIGNED), acc_no')
            ->get(['id', 'acc_no', 'name', 'currency_id', 'opening_balance']);

        $currencies = Currencies::query()
            ->get(['id', 'name', 'code', 'symbol', 'exchange_rate'])
            ->keyBy('id');
        $egp = $currencies->firstWhere('code', 'EGP');
        abort_if(! $egp, 500, 'العملة الأساسية EGP غير معرفة.');
        $egpCurrencyId = (int) $egp->id;

        $overrides = TenantDatabase::table('tenant_currency_rates')
            ->pluck('exchange_rate', 'currency_id');

        $movements = collect();
        if ($accounts->isNotEmpty()) {
            $invalidCurrencyLine = '(jl.currency_id IS NULL AND jl.currency_amount IS NOT NULL)'
                .' OR (jl.currency_id IS NULL AND jl.currency_amount IS NULL'
                .' AND COALESCE(a.currency_id, ?) <> ?)'
                .' OR (jl.currency_id IS NOT NULL AND (jl.currency_amount IS NULL'
                .' OR jl.currency_id <> COALESCE(a.currency_id, ?)))';

            $movements = TenantDatabase::table('journal_lines as jl')
                ->join('journal_entries as je', 'je.id', '=', 'jl.entry_id')
                ->join('accounts as a', 'a.id', '=', 'jl.account_id')
                ->where('jl.tenant_id', $tenantId)
                ->where('a.tenant_id', $tenantId)
                ->where('je.tenant_id', $tenantId)
                ->where('je.status', 'posted')
                ->whereIn('jl.account_id', $accounts->pluck('id'))
                ->select('jl.account_id')
                ->selectRaw(
                    'COALESCE(SUM(CASE'
                        .' WHEN jl.currency_id IS NULL AND jl.currency_amount IS NULL'
                        .' AND COALESCE(a.currency_id, ?) = ? THEN jl.debit - jl.credit'
                        .' WHEN jl.currency_amount IS NOT NULL'
                        .' AND jl.currency_id = COALESCE(a.currency_id, ?)'
                        .' THEN CASE WHEN jl.debit > 0 THEN jl.currency_amount ELSE -jl.currency_amount END'
                        .' ELSE 0 END), 0) AS movement',
                    [$egpCurrencyId, $egpCurrencyId, $egpCurrencyId],
                )
                ->selectRaw(
                    "SUM(CASE WHEN {$invalidCurrencyLine} THEN 1 ELSE 0 END) AS invalid_currency_lines",
                    [$egpCurrencyId, $egpCurrencyId, $egpCurrencyId],
                )
                ->selectRaw(
                    "COALESCE(SUM(CASE WHEN {$invalidCurrencyLine} THEN jl.debit - jl.credit ELSE 0 END), 0) AS invalid_egp_movement",
                    [$egpCurrencyId, $egpCurrencyId, $egpCurrencyId],
                )
                ->groupBy('jl.account_id', 'a.currency_id')
                ->get()
                ->keyBy('account_id');
        }

        $cashCurrencyExceptions = $movements
            ->filter(fn ($movement): bool => (int) $movement->invalid_currency_lines > 0)
            ->map(function ($movement) use ($accounts): array {
                $account = $accounts->firstWhere('id', $movement->account_id);

                return [
                    'account_name' => $account->name,
                    'account_number' => $account->acc_no,
                    'count' => (int) $movement->invalid_currency_lines,
                    'egp_amount' => round((float) $movement->invalid_egp_movement, 2),
                ];
            })
            ->values();

        $balances = $accounts
            ->map(function ($account) use ($currencies, $egp, $movements, $overrides): array {
                $currency = $account->currency_id === null
                    ? $egp
                    : $currencies->get($account->currency_id);
                abort_if(! $currency, 500, 'عملة أحد حسابات الصندوق غير معرفة.');

                $rate = $currency->code === 'EGP'
                    ? 1.0
                    : (float) ($overrides->get($currency->id) ?? $currency->exchange_rate);
                abort_if($rate <= 0, 500, 'سعر صرف إحدى عملات الصندوق غير صالح.');

                $account->currency_code = (string) $currency->code;
                $account->currency_name = (string) $currency->name;
                $account->current_balance = round(
                    (float) $account->opening_balance
                        + (float) ($movements->get($account->id)->movement ?? 0),
                    2,
                );
                $account->currency_name = $currency->name;
                $account->currency_code = $currency->code;

                return [
                    'currency_name' => $currency->name,
                    'currency_code' => $currency->code,
                    'currency_symbol' => $currency->symbol ?: $currency->code,
                    'exchange_rate' => $rate,
                    'amount' => $account->current_balance,
                    'egp_amount' => round($account->current_balance * $rate, 2),
                    'account' => $account,
                ];
            })
            ->groupBy('currency_code')
            ->map(function ($rows) {
                $first = $rows->first();

                return [
                    'currency_name' => $first['currency_name'],
                    'currency_code' => $first['currency_code'],
                    'currency_symbol' => $first['currency_symbol'],
                    'exchange_rate' => $first['exchange_rate'],
                    'amount' => round($rows->sum('amount'), 2),
                    'egp_amount' => round($rows->sum('amount') * $first['exchange_rate'], 2),
                    'accounts' => $rows->pluck('account'),
                ];
            })
            ->sortBy(fn (array $row): string => $row['currency_code'] === 'EGP' ? '0' : $row['currency_code'])
            ->values();
        $transferRegions = TenantDatabase::table('regions')
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name');
        $cashTransferAccounts = $balances->flatMap(
            fn (array $balance) => $balance['accounts']->map(fn ($account): array => [
                'id' => (int) $account->id,
                'acc_no' => (string) $account->acc_no,
                'name' => (string) $account->name,
                'currency_code' => (string) $account->currency_code,
                'currency_name' => (string) $account->currency_name,
                'balance' => (float) $account->current_balance,
            ]),
        )->values();

        return view('admin.pages.cash', $this->viewData([
            'cashBalances' => $balances,
            'cashTransferAccounts' => $cashTransferAccounts,
            'transferRegions' => $transferRegions,
            'cashCurrencyExceptions' => $cashCurrencyExceptions,
            'cashTotalEgp' => round(
                $balances->sum('egp_amount') + $cashCurrencyExceptions->sum('egp_amount'),
                2,
            ),
        ]));
    }

    public function dashboard()
    {
        return view('admin.pages.dashboard', $this->viewData());
    }

    public function usersPage()
    {
        return view('admin.pages.users', $this->viewData([
            'users' => User::query()
                ->with('regions:id,name')
                ->select('id', 'username', 'name', 'email', 'role', 'security_question', 'created_at')
                ->orderBy('id')
                ->get(),
            'regions' => TenantDatabase::table('regions')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]));
    }

    public function auditPage(Request $request)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $query = TenantDatabase::table('audit_log');
        if (! empty($filters['q'])) {
            $term = trim($filters['q']);
            $query->where(fn ($builder) => $builder
                ->where('user', 'like', "%{$term}%")
                ->orWhere('action', 'like', "%{$term}%")
                ->orWhere('details', 'like', "%{$term}%"));
        }
        if (! empty($filters['from'])) {
            $query->whereDate('at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('at', '<=', $filters['to']);
        }

        $logs = $query->orderByDesc('id')->paginate(10)->withQueryString();

        if ($request->expectsJson()) {
            return response()->json([
                'html' => view('admin.pages.partials.audit-rows', compact('logs'))->render(),
                'nextPageUrl' => $logs->nextPageUrl(),
                'hasMore' => $logs->hasMorePages(),
                'summary' => __('عرض :from إلى :to من أصل :total عملية', [
                    'from' => number_format($logs->firstItem()),
                    'to' => number_format($logs->lastItem()),
                    'total' => number_format($logs->total()),
                ]),
            ]);
        }

        return view('admin.pages.audit', $this->viewData([
            'logs' => $logs,
            'filters' => $filters,
        ]));
    }

    public function dashboardData(): JsonResponse
    {
        $stats = [
            'accounts' => TenantDatabase::table('accounts')->count(),
            'entries' => TenantDatabase::table('journal_entries')->count(),
            'drafts' => TenantDatabase::table('journal_entries')->where('status', 'draft')->count(),
            'total_debit' => (float) TenantDatabase::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.entry_id')
                ->where('journal_entries.status', 'posted')->sum('journal_lines.debit'),
            'total_credit' => (float) TenantDatabase::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.entry_id')
                ->where('journal_entries.status', 'posted')->sum('journal_lines.credit'),
        ];
        $recent = TenantDatabase::table('journal_entries')
            ->select('journal_entries.*')
            ->selectSub(
                TenantDatabase::table('journal_lines')->selectRaw('COALESCE(SUM(debit), 0)')->whereColumn('entry_id', 'journal_entries.id'),
                'total_debit'
            )->orderByDesc('id')->limit(8)->get();

        return response()->json(['stats' => $stats, 'recent' => $recent]);
    }

    public function accounts(Request $request): JsonResponse
    {
        $query = TenantDatabase::table('accounts')->select('accounts.*')->selectSub(
            TenantDatabase::table('journal_lines as jl')
                ->join('journal_entries as je', 'je.id', '=', 'jl.entry_id')
                ->whereColumn('jl.account_id', 'accounts.id')
                ->where('je.status', 'posted')
                ->selectRaw('COALESCE(SUM(jl.debit - jl.credit), 0)'),
            'posted_movement'
        );
        $accounts = $query->orderByRaw('CAST(acc_no AS UNSIGNED), acc_no')->get();
        $accounts->each(fn ($account) => $account->current_balance = round(
            (float) $account->opening_balance + (float) $account->posted_movement,
            2,
        ));
        foreach (['4103', '4104'] as $parentNumber) {
            $parent = $accounts->first(fn ($account) => (string) $account->acc_no === $parentNumber);
            if (! $parent) {
                continue;
            }

            $parent->current_balance = round(
                (float) $parent->current_balance
                    + (float) $accounts
                        ->filter(fn ($account) => str_starts_with((string) $account->acc_no, $parentNumber)
                            && (string) $account->acc_no !== $parentNumber)
                        ->sum('current_balance'),
                2,
            );
            $parent->current_balance_includes_children = true;
        }
        if (Schema::hasColumn('accounts', 'is_supplier_payables_parent')) {
            foreach ($accounts->filter(fn ($parent) => (bool) $parent->is_supplier_payables_parent
                && ! ((string) $parent->acc_no === '2101'
                    && $parent->type === 'خصوم'
                    && $parent->parent_account_id === null)) as $parent) {
                $parent->current_balance = round(
                    (float) $parent->current_balance
                        + (float) $accounts->where('parent_account_id', $parent->id)->sum('current_balance'),
                    2,
                );
                $parent->current_balance_includes_children = true;
            }
        }
        if (Schema::hasColumn('accounts', 'is_supplier_account')) {
            foreach ($accounts->filter(fn ($account) => (string) $account->acc_no === '2101'
                && $account->type === 'خصوم'
                && $account->parent_account_id === null) as $parent) {
                $supplierChildren = $accounts->filter(fn ($account) => (int) $account->parent_account_id === (int) $parent->id
                    && (bool) $account->is_supplier_account);
                if ($supplierChildren->isEmpty()) {
                    continue;
                }

                $parent->current_balance = round(
                    (float) $parent->current_balance + (float) $supplierChildren->sum('current_balance'),
                    2,
                );
                $parent->current_balance_includes_children = true;
            }
        }
        $accounts->each(function ($account): void {
            if ((string) $account->acc_no === '2101'
                && $account->type === 'خصوم'
                && ! isset($account->parent_account_id)) {
                $account->display_name = 'الموردون';
            }
        });
        if ($search = trim((string) $request->query('q'))) {
            $accounts = $accounts->filter(fn ($account) => str_contains((string) $account->acc_no, $search)
                || str_contains((string) ($account->display_name ?? $account->name), $search)
                || str_contains((string) $account->name, $search))->values();
        }

        return response()->json(['accounts' => $accounts]);
    }

    public function createAccount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'acc_no' => ['required', 'string', 'max:100', Rule::unique('accounts', 'acc_no')->where('tenant_id', TenantContext::id())],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['nullable', 'string', 'in:'.implode(',', self::ACCOUNT_TYPES)],
            'parent_account_id' => ['nullable', 'integer', 'tenant_exists:accounts,id'],
            'opening_balance' => ['nullable', 'numeric'],
            'budget' => ['nullable', 'numeric', 'min:0'],
            'is_cashbox' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'currency_id' => ['sometimes', 'nullable', 'integer', Rule::exists('currencies', 'id')->where('is_active', true)],
        ]);
        $parent = ! empty($data['parent_account_id'])
            ? TenantDatabase::table('accounts')->find((int) $data['parent_account_id'])
            : null;
        $type = trim((string) ($data['type'] ?? '')) ?: (string) ($parent->type ?? '');
        $this->validateAccountParent($parent, null, $type);
        $isCashbox = (bool) ($data['is_cashbox'] ?? false);
        $this->validateCashboxDesignation(trim($data['acc_no']), $type, $isCashbox);
        $accountFields = [];
        if (array_key_exists('currency_id', $data)) {
            if (! Schema::hasColumn('accounts', 'currency_id')) {
                abort(503, 'Account currency support is not installed.');
            }
            if (! empty($data['currency_id']) && $type !== 'أصول') {
                throw ValidationException::withMessages(['currency_id' => 'Only asset accounts may be denominated in a foreign currency.']);
            }
            $accountFields['currency_id'] = $data['currency_id'] ?: null;
        }
        if (Schema::hasColumn('accounts', 'parent_account_id')) {
            $accountFields['parent_account_id'] = $parent?->id;
        }
        if (Schema::hasColumn('accounts', 'is_cashbox')) {
            $accountFields['is_cashbox'] = $isCashbox;
        }
        if (Schema::hasColumn('accounts', 'is_active')) {
            $accountFields['is_active'] = (bool) ($data['is_active'] ?? true);
        }
        $id = TenantDatabase::table('accounts')->insertGetId([
            'acc_no' => trim($data['acc_no']),
            'name' => trim($data['name']),
            'type' => $type,
            'opening_balance' => $data['opening_balance'] ?? 0,
            'budget' => $data['budget'] ?? 0,
            ...$accountFields,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit(Auth::user()->name, 'إضافة حساب', $data['acc_no'].' - '.$data['name']);

        return response()->json(['ok' => true, 'id' => $id]);
    }

    public function updateAccount(Request $request, int $id): JsonResponse
    {
        $account = TenantDatabase::table('accounts')->find($id);
        abort_if(! $account, 404, 'الحساب غير موجود');
        if ($this->isInventoryAccountingAccount($id)) {
            return response()->json(['error' => 'لا يمكن تعديل حساب مرتبط بحركات مخزون مثبتة.'], 409);
        }
        if ($this->isSupplierAccountingAccount($id)) {
            throw ValidationException::withMessages([
                'account' => 'حساب المورد أو حساب ذمم الموردين محمي؛ استخدم إجراءات الموردين المالية.',
            ]);
        }
        $data = $request->validate([
            'acc_no' => ['required', 'string', 'max:100', Rule::unique('accounts', 'acc_no')->ignore($id)->where('tenant_id', TenantContext::id())],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['nullable', 'string', 'in:'.implode(',', self::ACCOUNT_TYPES)],
            'parent_account_id' => ['nullable', 'integer', 'tenant_exists:accounts,id'],
            'opening_balance' => ['nullable', 'numeric'],
            'budget' => ['nullable', 'numeric', 'min:0'],
            'is_cashbox' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'currency_id' => ['sometimes', 'nullable', 'integer', Rule::exists('currencies', 'id')->where('is_active', true)],
        ]);
        $parentProvided = array_key_exists('parent_account_id', $data);
        $parent = $parentProvided && ! empty($data['parent_account_id'])
            ? TenantDatabase::table('accounts')->find((int) $data['parent_account_id'])
            : null;
        $type = $account->is_system
            ? (string) $account->type
            : (trim((string) ($data['type'] ?? '')) ?: (string) ($parent->type ?? ''));
        if ($parentProvided) {
            $this->validateAccountParent($parent, $id, $type);
        }
        $isCashbox = (bool) ($data['is_cashbox'] ?? $account->is_cashbox ?? false);
        $this->validateCashboxDesignation((string) $account->acc_no, $type, $isCashbox);
        $currencyChange = null;
        if (array_key_exists('currency_id', $data)) {
            if (! Schema::hasColumn('accounts', 'currency_id')) {
                abort(503, 'Account currency support is not installed.');
            }
            if (! empty($data['currency_id']) && $type !== 'أصول') {
                throw ValidationException::withMessages(['currency_id' => 'Only asset accounts may be denominated in a foreign currency.']);
            }
            $newCurrency = $data['currency_id'] ?: null;
            if ((int) ($newCurrency ?? 0) !== (int) ($account->currency_id ?? 0)) {
                $hasPaymentMapping = Schema::hasTable('payment_method_accounts')
                    && DB::table('payment_method_accounts')->where('tenant_id', TenantContext::id())->where('account_id', $id)->exists();
                $hasPaymentHistory = Schema::hasTable('payments')
                    && Schema::hasColumn('payments', 'account_id')
                    && DB::table('payments')->where('tenant_id', TenantContext::id())->where('account_id', $id)->exists();
                $hasJournalHistory = Schema::hasTable('journal_lines')
                    && DB::table('journal_lines')->where('tenant_id', TenantContext::id())->where('account_id', $id)->exists();
                if ($hasPaymentMapping || $hasPaymentHistory || $hasJournalHistory) {
                    throw ValidationException::withMessages([
                        'currency_id' => 'An account with payment mappings or accounting history cannot be re-denominated.',
                    ]);
                }
            }
            $currencyChange = $newCurrency;
        }
        if ($account->is_system && (
            trim($data['acc_no']) !== (string) $account->acc_no
            || ($data['type'] ?? '') !== (string) $account->type
        )) {
            throw ValidationException::withMessages([
                'account' => 'الحساب أساسي ومشترك؛ لا يمكن تغيير رقمه أو نوعه.',
            ]);
        }
        if (in_array((string) $account->acc_no, ['4103', '4104'], true)) {
            if (! $account->is_system) {
                return response()->json(['error' => 'حسابات إيرادات العمليات الرئيسية محمية لأنها تحتوي حسابات فرعية للمركبات'], 400);
            }
        }
        $accountChanges = [
            'acc_no' => $account->is_system ? $account->acc_no : trim($data['acc_no']),
            'name' => trim($data['name']),
            'type' => $type,
            'opening_balance' => $data['opening_balance'] ?? 0,
            'budget' => $data['budget'] ?? 0,
            'updated_at' => now(),
        ];
        if (array_key_exists('currency_id', $data)) {
            $accountChanges['currency_id'] = $currencyChange;
        }
        if (Schema::hasColumn('accounts', 'parent_account_id') && $parentProvided && ! $account->is_system) {
            $accountChanges['parent_account_id'] = $parent?->id;
        }
        if (Schema::hasColumn('accounts', 'is_cashbox')) {
            $accountChanges['is_cashbox'] = $isCashbox;
        }
        if (Schema::hasColumn('accounts', 'is_active')) {
            $accountChanges['is_active'] = (bool) ($data['is_active'] ?? $account->is_active ?? true);
        }
        TenantDatabase::table('accounts')->where('id', $id)->update($accountChanges);
        $this->audit(Auth::user()->name, 'تعديل حساب', $data['acc_no'].' - '.$data['name']);

        return response()->json(['ok' => true]);
    }

    public function deleteAccount(int $id): JsonResponse
    {
        $account = TenantDatabase::table('accounts')->find($id);
        abort_if(! $account, 404, 'الحساب غير موجود');
        if ($this->isInventoryAccountingAccount($id)) {
            return response()->json(['error' => 'لا يمكن حذف حساب مرتبط بحركات مخزون مثبتة.'], 409);
        }
        if ($this->isSupplierAccountingAccount($id)) {
            return response()->json(['error' => 'لا يمكن حذف حساب مورد أو حساب ذمم الموردين.'], 409);
        }
        if ($account->is_system) {
            return response()->json(['error' => 'لا يمكن حذف الحساب الأساسي المشترك.'], 400);
        }
        if (in_array((string) $account->acc_no, ['4103', '4104'], true)) {
            return response()->json(['error' => 'لا يمكن حذف حساب إيرادات العمليات الرئيسي'], 400);
        }
        if (TenantDatabase::table('journal_lines')->where('account_id', $id)->exists()) {
            return response()->json(['error' => 'لا يمكن حذف الحساب لوجود حركات مرتبطة به'], 400);
        }
        TenantDatabase::table('accounts')->where('id', $id)->delete();
        $this->audit(Auth::user()->name, 'حذف حساب', $account->acc_no);

        return response()->json(['ok' => true]);
    }

    public function wipeAccounts(): JsonResponse
    {
        if (TenantDatabase::table('accounts')->doesntExist()) {
            return response()->json(['error' => 'لا توجد حسابات لمسحها'], 400);
        }
        if (Schema::hasTable('company_collection_deposits')
            && TenantDatabase::table('company_collection_deposits')->exists()) {
            return response()->json(['error' => 'لا يمكن مسح دليل الحسابات لوجود سجل تحصيلات شركات دائم.'], 409);
        }
        if ($this->hasSupplierAccountingHistory()) {
            return response()->json(['error' => 'لا يمكن مسح دليل الحسابات لوجود حسابات أو قيود موردين دائمة.'], 409);
        }
        if (Schema::hasTable('inventory_movements')
            && TenantDatabase::table('inventory_movements')->exists()) {
            return response()->json(['error' => 'لا يمكن مسح دليل الحسابات لوجود حركات مخزون وقيود محاسبية دائمة.'], 409);
        }
        $counts = [
            'deleted_accounts' => TenantDatabase::table('accounts')->where('is_system', false)->count(),
            'deleted_entries' => TenantDatabase::table('journal_entries')->count(),
        ];
        DB::transaction(function () {
            TenantDatabase::table('journal_entries')->delete();
            TenantDatabase::table('accounts')->where('is_system', false)->delete();
        });
        $this->audit(Auth::user()->name, 'مسح شجرة الحسابات');

        return response()->json($counts);
    }

    public function updateBudgets(Request $request): JsonResponse
    {
        $data = $request->validate(['items' => ['required', 'array'], 'items.*.id' => ['required', 'integer', 'tenant_exists:accounts,id'], 'items.*.budget' => ['required', 'numeric', 'min:0']]);
        if (collect($data['items'])->contains(fn (array $item): bool => $this->isSupplierAccountingAccount((int) $item['id']))) {
            throw ValidationException::withMessages([
                'items' => 'لا يمكن تغيير ميزانية حساب مورد أو حساب ذمم الموردين من دليل الحسابات العام.',
            ]);
        }
        $containsOperationRevenueGroup = TenantDatabase::table('accounts')
            ->whereIn('id', collect($data['items'])->pluck('id')->unique())
            ->whereIn('acc_no', ['4103', '4104'])
            ->exists();
        if ($containsOperationRevenueGroup) {
            throw ValidationException::withMessages([
                'items' => 'حدد ميزانية حسابات المراكب والسيارات الفرعية، ولا تضع ميزانية على الحسابين التجميعيين 4103 و4104.',
            ]);
        }

        DB::transaction(function () use ($data) {
            foreach ($data['items'] as $item) {
                TenantDatabase::table('accounts')->where('id', $item['id'])->update(['budget' => $item['budget'], 'updated_at' => now()]);
            }
        });
        $this->audit(Auth::user()->name, 'تحديث ميزانيات الحسابات');

        return response()->json(['ok' => true]);
    }

    public function accountsTree(): JsonResponse
    {
        $tenantId = TenantContext::id();
        abort_unless(TenantContext::isInitialized() && $tenantId !== null, 403, 'تعذر تحديد الشركة الحالية');

        $accounts = accounts::query()->where('accounts.tenant_id', $tenantId)->select('accounts.*')->selectSub(
            TenantDatabase::table('journal_lines as jl')
                ->join('journal_entries as je', 'je.id', '=', 'jl.entry_id')
                ->whereColumn('jl.account_id', 'accounts.id')
                ->where('je.status', 'posted')
                ->selectRaw('COALESCE(SUM(jl.debit - jl.credit), 0)'),
            'posted_movement'
        )->get();
        $accounts->each(fn ($account) => $account->current_balance = round(
            (float) $account->opening_balance + (float) $account->posted_movement,
            2,
        ));
        if (Schema::hasColumn('accounts', 'parent_account_id')) {
            $accountsById = $accounts->keyBy('id');
            foreach ($accounts as $account) {
                $parentId = (int) ($account->parent_account_id ?? 0);
                $parent = $accountsById->get($parentId);
                if ($parent && $parent->id !== $account->id && (string) $parent->type === (string) $account->type) {
                    $parent->tree_children = collect($parent->tree_children ?? [])->push($account);
                    $account->tree_parent_id = $parentId;
                }
            }
        }
        foreach (['4103', '4104'] as $parentNumber) {
            $parent = $accounts->first(fn ($account) => (string) $account->acc_no === $parentNumber);
            if (! $parent) {
                continue;
            }

            $children = $accounts->filter(fn ($account) => ! isset($account->tree_parent_id)
                && str_starts_with((string) $account->acc_no, $parentNumber)
                && (string) $account->acc_no !== $parentNumber)->values();
            if ($children->isNotEmpty()) {
                $parent->tree_children = collect($parent->tree_children ?? [])->concat($children);
                foreach ($children as $child) {
                    $child->tree_parent_id = (int) $parent->id;
                }
            }
        }
        $includeChildBalances = function ($account) use (&$includeChildBalances): void {
            $children = collect($account->tree_children ?? []);
            foreach ($children as $child) {
                $includeChildBalances($child);
            }
            if ($children->isNotEmpty()) {
                $account->current_balance = round(
                    (float) $account->current_balance + (float) $children->sum('current_balance'),
                    2,
                );
            }
        };
        foreach ($accounts->reject(fn ($account) => isset($account->tree_parent_id)) as $account) {
            $includeChildBalances($account);
        }
        $tree = [];
        foreach (self::ACCOUNT_TYPES as $type) {
            $groups = [];
            $typeAccounts = $type === 'أخرى'
                ? $accounts->filter(fn ($account) => ! in_array($account->type, array_slice(self::ACCOUNT_TYPES, 0, 5), true))
                : $accounts->where('type', $type);
            foreach ($typeAccounts as $account) {
                if (isset($account->tree_parent_id)) {
                    continue;
                }
                $key = substr((string) $account->acc_no, 0, 2);
                $groups[$key][] = $account;
            }
            if (! $groups) {
                continue;
            }
            $labels = [
                'أصول' => ['11' => 'أصول متداولة', '12' => 'حسابات مدينة', '13' => 'مخزون', '14' => 'أصول ثابتة', '15' => 'أخرى'],
                'خصوم' => ['21' => 'خصوم متداولة', '22' => 'خصوم طويلة الأجل', '25' => 'أخرى'],
                'حقوق ملكية' => ['31' => 'رأس المال والأرباح', '39' => 'أخرى'],
                'إيرادات' => ['41' => 'إيرادات التشغيل', '42' => 'إيرادات أخرى', '49' => 'أخرى'],
                'مصروفات' => ['51' => 'رواتب وأجور', '52' => 'خدمات', '53' => 'مصاريف إدارية', '54' => 'سفر ومهمات', '55' => 'صرفيات أخرى', '59' => 'أخرى'],
            ];
            $tree[] = [
                'type' => $type,
                'children' => collect($groups)->map(fn ($items, $key) => [
                    'code' => $key,
                    'label' => $labels[$type][$key] ?? 'حسابات عامة',
                    'children' => array_values($items),
                ])->values(),
            ];
        }

        return response()->json(['tree' => $tree]);
    }

    public function nextMovementNo(): JsonResponse
    {
        $max = 0;
        foreach (TenantDatabase::table('journal_entries')->pluck('movement_no') as $movement) {
            if (is_numeric(str_replace(',', '', $movement))) {
                $max = max($max, (int) str_replace(',', '', $movement));
            }
        }

        return response()->json(['no' => (string) ($max + 1)]);
    }

    public function journal(Request $request): JsonResponse
    {
        $query = TenantDatabase::table('journal_entries as je');
        $this->applyJournalFilters($query, $request);
        $limit = min(max((int) $request->query('limit', 500), 1), 2000);
        $entries = $query->select('je.*')
            ->orderByDesc('je.entry_date')->orderByDesc('je.id')->limit($limit)->get();
        $ids = $entries->pluck('id');
        $lines = TenantDatabase::table('journal_lines as jl')->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->whereIn('jl.entry_id', $ids)->select('jl.id', 'jl.entry_id', 'jl.account_id', 'a.acc_no', 'a.name', 'jl.debit', 'jl.credit')
            ->orderBy('jl.id')->get()->groupBy('entry_id');
        $result = $entries->map(function ($entry) use ($lines) {
            $entry->lines = $lines->get($entry->id, collect())->values();
            $entry->total_debit = round((float) $entry->lines->sum('debit'), 2);
            $entry->total_credit = round((float) $entry->lines->sum('credit'), 2);

            return $entry;
        });

        return response()->json(['entries' => $result, 'truncated' => $entries->count() >= $limit]);
    }

    public function createCashTransfer(Request $request): JsonResponse
    {
        $user = Auth::user();
        abort_unless(
            $user
                && TenantContext::id() !== null
                && (int) $user->tenant_id === (int) TenantContext::id()
                && SystemPermissions::allows($user, 'journal', 'create'),
            403
        );

        abort_unless(
            Schema::hasColumn('accounts', 'currency_id')
                && Schema::hasColumn('accounts', 'opening_balance')
                && Schema::hasColumn('journal_entries', 'tenant_id')
                && Schema::hasColumn('journal_lines', 'tenant_id')
                && Schema::hasColumn('journal_lines', 'currency_id')
                && Schema::hasColumn('journal_lines', 'currency_amount')
                && Schema::hasColumn('journal_lines', 'exchange_rate')
                && Schema::hasTable('tenant_currency_rates'),
            503,
            'Cash transfer currency accounting is not installed.'
        );

        $data = $request->validate([
            'source_account_id' => ['required', 'integer', 'min:1'],
            'destination_account_id' => ['required', 'integer', 'min:1', 'different:source_account_id'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:'.self::MAX_CASH_TRANSFER_AMOUNT],
            'date' => ['required', 'date_format:Y-m-d'],
            'region' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:4000'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        if ((int) $data['source_account_id'] === (int) $data['destination_account_id']) {
            throw ValidationException::withMessages([
                'destination_account_id' => 'The source and destination accounts must be different.',
            ]);
        }

        $tenantId = (int) TenantContext::id();
        $movementNo = 'CASH-TRANSFER-'.Str::lower($data['idempotency_key']);
        $amount = number_format((float) $data['amount'], 2, '.', '');
        $description = trim((string) ($data['description'] ?? ''));
        $description = $description === '' ? null : $description;
        $created = false;

        try {
            $entry = DB::transaction(function () use ($data, $tenantId, $movementNo, $amount, $description, &$created) {
                $existing = DB::table('journal_entries')
                    ->where('tenant_id', $tenantId)
                    ->where('movement_no', $movementNo)
                    ->first();
                if ($existing) {
                    $this->assertCashTransferReplayMatches(
                        $existing,
                        $data,
                        $tenantId,
                        $amount,
                        $description,
                    );

                    return $existing;
                }

                $accountIds = [(int) $data['source_account_id'], (int) $data['destination_account_id']];
                sort($accountIds, SORT_NUMERIC);
                $accounts = DB::table('accounts')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $accountIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                if ($accounts->count() !== 2) {
                    throw ValidationException::withMessages([
                        'accounts' => 'Select two active cashbox accounts owned by this tenant.',
                    ]);
                }

                $source = $accounts->get((int) $data['source_account_id']);
                $destination = $accounts->get((int) $data['destination_account_id']);
                foreach ([$source, $destination] as $account) {
                    if (! (bool) ($account->is_active ?? false)
                        || ! (bool) ($account->is_cashbox ?? false)
                        || (string) $account->type !== 'أصول') {
                        throw ValidationException::withMessages([
                            'accounts' => 'Select two active cashbox accounts owned by this tenant.',
                        ]);
                    }
                }

                $egp = DB::table('currencies')->where('code', 'EGP')->where('is_active', true)->first();
                if (! $egp) {
                    throw ValidationException::withMessages(['currency' => 'The tenant base currency is not configured.']);
                }
                $sourceCurrencyId = $source->currency_id === null ? (int) $egp->id : (int) $source->currency_id;
                $destinationCurrencyId = $destination->currency_id === null ? (int) $egp->id : (int) $destination->currency_id;
                if ($sourceCurrencyId !== $destinationCurrencyId) {
                    throw ValidationException::withMessages([
                        'destination_account_id' => 'Cash transfers must use accounts denominated in the same currency.',
                    ]);
                }

                $currency = DB::table('currencies')
                    ->where('id', $sourceCurrencyId)
                    ->where('is_active', true)
                    ->first();
                if (! $currency) {
                    throw ValidationException::withMessages(['currency' => 'The account currency is unavailable.']);
                }
                $tenantRate = $sourceCurrencyId === (int) $egp->id
                    ? null
                    : DB::table('tenant_currency_rates')
                        ->where('tenant_id', $tenantId)
                        ->where('currency_id', $sourceCurrencyId)
                        ->value('exchange_rate');
                $rate = $sourceCurrencyId === (int) $egp->id
                    ? 1.0
                    : (float) ($tenantRate ?? $currency->exchange_rate);
                if (! is_finite($rate) || $rate <= 0) {
                    throw ValidationException::withMessages([
                        'currency' => 'A valid tenant exchange rate is required for this currency.',
                    ]);
                }
                $baseAmount = round((float) $amount * $rate, 2);
                if (! is_finite($baseAmount) || $baseAmount <= 0) {
                    throw ValidationException::withMessages(['amount' => 'The converted transfer amount is invalid.']);
                }
                if ($baseAmount > (float) self::MAX_CASH_TRANSFER_AMOUNT) {
                    throw ValidationException::withMessages([
                        'amount' => 'The converted transfer amount exceeds the journal amount limit.',
                    ]);
                }

                $this->assertCashTransferSourceBalance(
                    $source,
                    $tenantId,
                    $sourceCurrencyId,
                    (int) $egp->id,
                    $amount,
                );

                $region = DB::table('regions')
                    ->where('tenant_id', $tenantId)
                    ->where('name', $data['region'])
                    ->where('is_active', true)
                    ->first();
                if (! $region) {
                    throw ValidationException::withMessages([
                        'region' => 'Select an active region owned by this tenant.',
                    ]);
                }

                $now = now();
                $entryId = DB::table('journal_entries')->insertGetId([
                    'tenant_id' => $tenantId,
                    'movement_no' => $movementNo,
                    'entry_date' => $data['date'],
                    'description' => $description,
                    'region' => $region->name,
                    'status' => 'posted',
                    'entry_type' => 'عادي',
                    'created_by' => Auth::id(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                foreach ([
                    ['account_id' => (int) $destination->id, 'debit' => $baseAmount, 'credit' => 0],
                    ['account_id' => (int) $source->id, 'debit' => 0, 'credit' => $baseAmount],
                ] as $line) {
                    DB::table('journal_lines')->insert($line + [
                        'tenant_id' => $tenantId,
                        'entry_id' => $entryId,
                        'currency_id' => $sourceCurrencyId,
                        'currency_amount' => (float) $amount,
                        'exchange_rate' => $rate,
                    ]);
                }
                $created = true;

                return DB::table('journal_entries')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $entryId)
                    ->first();
            });
        } catch (\Illuminate\Database\QueryException $exception) {
            if (! in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw $exception;
            }
            $entry = DB::table('journal_entries')
                ->where('tenant_id', $tenantId)
                ->where('movement_no', $movementNo)
                ->first();
            if (! $entry) {
                throw $exception;
            }
            $this->assertCashTransferReplayMatches($entry, $data, $tenantId, $amount, $description);
        }

        if ($created) {
            $this->audit(
                Auth::user()->name,
                'ترحيل تحويل نقدي',
                'رقم الحركة '.$movementNo,
            );
        }

        return response()->json(
            ['ok' => true, 'id' => (int) $entry->id, 'movement_no' => $movementNo],
            $created ? 201 : 200,
        );
    }

    private function assertCashTransferSourceBalance(
        object $source,
        int $tenantId,
        int $currencyId,
        int $egpCurrencyId,
        string $amount,
    ): void {
        $movementExpression = 'CASE'
            .' WHEN jl.currency_id IS NULL AND jl.currency_amount IS NULL AND ? = ? THEN jl.debit - jl.credit'
            .' WHEN jl.currency_amount IS NOT NULL AND jl.currency_id = ?'
            .' THEN CASE WHEN jl.debit > 0 THEN jl.currency_amount ELSE -jl.currency_amount END'
            .' ELSE 0 END';
        $invalidCurrencyLine = '(jl.currency_id IS NULL AND jl.currency_amount IS NOT NULL)'
            .' OR (jl.currency_id IS NULL AND jl.currency_amount IS NULL AND ? <> ?)'
            .' OR (jl.currency_id IS NOT NULL AND (jl.currency_amount IS NULL OR jl.currency_id <> ?))'
            .' OR jl.tenant_id <> ? OR jl.debit < 0 OR jl.credit < 0'
            .' OR jl.currency_amount < 0 OR (jl.debit > 0 AND jl.credit > 0)';

        $balance = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.entry_id')
            ->where('jl.account_id', $source->id)
            ->where('je.tenant_id', $tenantId)
            ->where('je.status', 'posted')
            ->selectRaw(
                'COALESCE(SUM('.$movementExpression.'), 0) AS movement',
                [$currencyId, $egpCurrencyId, $currencyId],
            )
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN {$invalidCurrencyLine} THEN 1 ELSE 0 END), 0) AS invalid_lines",
                [$currencyId, $egpCurrencyId, $currencyId, $tenantId],
            )
            ->first();

        if ((int) $balance->invalid_lines > 0) {
            throw ValidationException::withMessages([
                'amount' => 'The source account has inconsistent posted movements; review them before transferring.',
            ]);
        }
        $availableCents = $this->signedCashTransferAmountToCents($source->opening_balance)
            + $this->signedCashTransferAmountToCents($balance->movement);
        $amountCents = $this->signedCashTransferAmountToCents($amount);
        if ($amountCents > $availableCents) {
            throw ValidationException::withMessages([
                'amount' => 'The transfer amount exceeds the source account balance.',
            ]);
        }
    }

    private function signedCashTransferAmountToCents(mixed $amount): int
    {
        $value = trim((string) $amount);
        $negative = str_starts_with($value, '-');
        $magnitude = $negative ? substr($value, 1) : $value;
        if (! preg_match('/^(\d{1,15})(?:\.(\d{1,2}))?$/D', $magnitude, $matches)) {
            throw ValidationException::withMessages([
                'amount' => 'The source account balance contains an invalid amount.',
            ]);
        }

        $cents = ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '', 2, '0');

        return $negative ? -$cents : $cents;
    }

    private function assertCashTransferReplayMatches(
        object $entry,
        array $data,
        int $tenantId,
        string $amount,
        ?string $description,
    ): void {
        $sameHeader = (string) $entry->entry_date === (string) $data['date']
            && (string) $entry->region === (string) $data['region']
            && ($entry->description === null ? null : (string) $entry->description) === $description;
        $lines = DB::table('journal_lines')
            ->where('tenant_id', $tenantId)
            ->where('entry_id', $entry->id)
            ->orderBy('id')
            ->get();
        $source = $lines->firstWhere('account_id', (int) $data['source_account_id']);
        $destination = $lines->firstWhere('account_id', (int) $data['destination_account_id']);
        $sameLines = $lines->count() === 2
            && $source
            && $destination
            && (float) $source->debit === 0.0
            && number_format((float) $source->credit, 2, '.', '') === number_format((float) $destination->debit, 2, '.', '')
            && (float) $destination->credit === 0.0
            && number_format((float) $source->currency_amount, 2, '.', '') === $amount
            && number_format((float) $destination->currency_amount, 2, '.', '') === $amount
            && (int) $source->currency_id === (int) $destination->currency_id
            && number_format((float) $source->exchange_rate, 6, '.', '') === number_format((float) $destination->exchange_rate, 6, '.', '');

        if (! $sameHeader || ! $sameLines || $entry->status !== 'posted') {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This idempotency key was already used for a different transfer payload.',
            ]);
        }
    }

    public function createJournal(Request $request): JsonResponse
    {
        $data = $this->validatedJournal($request);
        if (TenantDatabase::table('journal_entries')->where('movement_no', $data['movement_no'])->exists()) {
            return response()->json(['error' => 'رقم الحركة مستخدم بالفعل'], 400);
        }
        $id = DB::transaction(function () use ($data) {
            $id = TenantDatabase::table('journal_entries')->insertGetId([
                'movement_no' => $data['movement_no'],
                'entry_date' => $data['entry_date'],
                'description' => $data['description'],
                'region' => $data['region'],
                'status' => $data['status'],
                'entry_type' => $data['entry_type'],
                'created_by' => Auth::id(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            foreach ($data['lines'] as $line) {
                TenantDatabase::table('journal_lines')->insert($line + ['entry_id' => $id]);
            }

            return $id;
        });
        $this->audit(Auth::user()->name, $data['status'] === 'posted' ? 'إنشاء قيد وترحيله' : 'إنشاء قيد (مسودة)', 'رقم الحركة '.$data['movement_no']);

        return response()->json(['ok' => true, 'id' => $id]);
    }

    public function updateJournal(Request $request, int $id): JsonResponse
    {
        $data = $this->validatedJournal($request);
        $error = DB::transaction(function () use ($id, $data): ?string {
            $entry = TenantDatabase::table('journal_entries')->where('id', $id)->lockForUpdate()->first();
            abort_if(! $entry, 404, 'القيد غير موجود');
            if ($this->isCompanyCollectionEntry($id)) {
                return 'لا يمكن تعديل قيد تحصيل شركة مثبت.';
            }
            if ($entry->status === 'posted') {
                return 'لا يمكن تعديل قيد مرحل — قم بإلغاء الترحيل أولًا';
            }
            if ($this->isEmployeeCustodyEntry($id)) {
                return 'لا يمكن تعديل قيد توريد عهدة موظف';
            }
            if ($this->isSupplierTransactionEntry($id)) {
                return 'لا يمكن تعديل قيد مورد مرحّل؛ سجّل قيدًا عكسيًا عند الحاجة.';
            }
            if ($this->isInventoryEntry($id)) {
                return 'لا يمكن تعديل قيد مخزون مرحّل؛ استخدم حركة تصحيح معتمدة.';
            }
            if (TenantDatabase::table('journal_entries')->where('movement_no', $data['movement_no'])->where('id', '<>', $id)->exists()) {
                return 'رقم الحركة مستخدم بالفعل';
            }

            TenantDatabase::table('journal_entries')->where('id', $id)->update(collect($data)->except('lines')->all() + ['updated_at' => now()]);
            TenantDatabase::table('journal_lines')->where('entry_id', $id)->delete();
            foreach ($data['lines'] as $line) {
                TenantDatabase::table('journal_lines')->insert($line + ['entry_id' => $id]);
            }

            return null;
        });
        if ($error !== null) {
            return response()->json(['error' => $error], 400);
        }

        $this->audit(Auth::user()->name, 'تعديل قيد', 'رقم الحركة '.$data['movement_no']);

        return response()->json(['ok' => true]);
    }

    public function deleteJournal(int $id): JsonResponse
    {
        $entry = TenantDatabase::table('journal_entries')->find($id);
        abort_if(! $entry, 404, 'القيد غير موجود');
        if ($this->isCompanyCollectionEntry($id)) {
            return response()->json(['error' => 'لا يمكن حذف قيد تحصيل شركة مثبت.'], 400);
        }
        if ($this->isEmployeeCustodyEntry($id)) {
            return response()->json(['error' => 'لا يمكن حذف قيد توريد عهدة موظف'], 400);
        }
        if ($this->isSupplierTransactionEntry($id)) {
            return response()->json(['error' => 'لا يمكن حذف قيد مورد مرحّل؛ استخدم إجراء العكس.'], 409);
        }
        if ($this->isInventoryEntry($id)) {
            return response()->json(['error' => 'لا يمكن حذف قيد مخزون مرحّل.'], 409);
        }
        if ($this->isInventoryControlAccountEntry($id)) {
            return response()->json(['error' => 'لا يمكن حذف قيد يستخدم حساب المخزون 1301.'], 409);
        }
        if ($entry->status === 'posted' && Auth::user()->role !== 'admin') {
            return response()->json(['error' => 'حذف القيود المرحلة لمدير النظام فقط'], 403);
        }
        TenantDatabase::table('journal_entries')->where('id', $id)->delete();
        $this->audit(Auth::user()->name, 'حذف قيد', 'رقم الحركة '.$entry->movement_no);

        return response()->json(['ok' => true]);
    }

    public function bulkDeleteJournal(Request $request): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['required', 'in:all,month'],
            'month' => ['required_if:scope,month', 'nullable', 'date_format:Y-m'],
        ]);
        $query = TenantDatabase::table('journal_entries');
        if (Schema::hasTable('supplier_transactions')) {
            $query->whereNotIn(
                'id',
                TenantDatabase::table('supplier_transactions')->select('journal_entry_id')
            );
        }
        $query->whereNotIn('id', TenantDatabase::table('employee_custody_deposits')->select('journal_entry_id')->whereNotNull('journal_entry_id'));
        if (Schema::hasTable('company_collection_deposits')) {
            $query->whereNotIn(
                'id',
                TenantDatabase::table('company_collection_deposits')
                    ->select('journal_entry_id')
                    ->whereNotNull('journal_entry_id')
            );
        }
        if (Schema::hasTable('inventory_movements')) {
            $query->whereNotIn(
                'id',
                TenantDatabase::table('inventory_movements')->select('journal_entry_id')
            );
        }
        if (Schema::hasTable('inventory_items')) {
            $query->whereNotIn(
                'id',
                TenantDatabase::table('journal_lines')->select('entry_id')->whereIn(
                    'account_id',
                    TenantDatabase::table('accounts')->select('id')->where('acc_no', '1301')
                )
            );
        }
        if ($data['scope'] === 'month') {
            $query->whereBetween('entry_date', [$data['month'].'-01', date('Y-m-t', strtotime($data['month'].'-01'))]);
        }
        $deleted = $query->count();
        $query->delete();
        $this->audit(Auth::user()->name, 'حذف قيود متعددة', $deleted.' قيد');

        return response()->json(['ok' => true, 'deleted' => $deleted]);
    }

    public function postJournal(int $id): JsonResponse
    {
        return $this->changeJournalStatus($id, 'posted');
    }

    public function unpostJournal(int $id): JsonResponse
    {
        return $this->changeJournalStatus($id, 'draft');
    }

    private function changeJournalStatus(int $id, string $status): JsonResponse
    {
        $entry = DB::transaction(function () use ($id, $status) {
            $entry = TenantDatabase::table('journal_entries')->where('id', $id)->lockForUpdate()->first();
            abort_if(! $entry, 404, 'القيد غير موجود');
            if ($this->isCompanyCollectionEntry($id)) {
                throw ValidationException::withMessages([
                    'entry' => 'لا يمكن تغيير حالة قيد تحصيل شركة مثبت.',
                ]);
            }
            if ($this->isEmployeeCustodyEntry($id)) {
                throw ValidationException::withMessages([
                    'entry' => 'لا يمكن تغيير حالة قيد توريد عهدة موظف.',
                ]);
            }
            if ($this->isSupplierTransactionEntry($id)) {
                throw ValidationException::withMessages([
                    'entry' => 'لا يمكن تغيير حالة قيد مورد مرحّل؛ استخدم إجراء العكس.',
                ]);
            }
            if ($this->isInventoryEntry($id)) {
                throw ValidationException::withMessages([
                    'entry' => 'لا يمكن تغيير حالة قيد مخزون مرحّل.',
                ]);
            }
            if ($this->isInventoryControlAccountEntry($id)) {
                throw ValidationException::withMessages([
                    'entry' => 'لا يمكن تغيير حالة قيد يستخدم حساب المخزون 1301.',
                ]);
            }

            if ($status === 'posted') {
                $totals = TenantDatabase::table('journal_lines')->where('entry_id', $id)
                    ->selectRaw('COUNT(*) as line_count')
                    ->selectRaw('COALESCE(SUM(debit), 0) as debit_total')
                    ->selectRaw('COALESCE(SUM(credit), 0) as credit_total')
                    ->selectRaw('COALESCE(SUM(CASE WHEN debit < 0 OR credit < 0 OR (debit > 0 AND credit > 0) OR (debit = 0 AND credit = 0) THEN 1 ELSE 0 END), 0) as invalid_lines')
                    ->first();

                if (
                    $totals->line_count < 2
                    || $totals->debit_total <= 0
                    || abs((float) $totals->debit_total - (float) $totals->credit_total) > 0.004
                    || $totals->invalid_lines > 0
                ) {
                    throw ValidationException::withMessages([
                        'lines' => 'لا يمكن ترحيل القيد — يجب أن يحتوي على سطرين صالحين على الأقل وأن يتوازن المدين والدائن',
                    ]);
                }
            }

            TenantDatabase::table('journal_entries')->where('id', $id)->update(['status' => $status, 'updated_at' => now()]);

            return $entry;
        });
        $this->audit(Auth::user()->name, $status === 'posted' ? 'ترحيل قيد' : 'إلغاء ترحيل قيد', 'رقم الحركة '.$entry->movement_no);

        return response()->json(['ok' => true]);
    }

    private function validatedJournal(Request $request): array
    {
        $data = $request->validate([
            'movement_no' => ['required', 'string', 'max:120'],
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'region' => ['required', 'string', 'tenant_exists:regions,name'],
            'description' => ['nullable', 'string', 'max:4000'],
            'status' => ['nullable', 'in:draft,posted'],
            'entry_type' => ['nullable', 'in:'.implode(',', self::ENTRY_TYPES)],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_id' => ['required', 'integer', 'tenant_exists:accounts,id'],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0'],
        ]);
        $lines = [];
        foreach ($data['lines'] as $line) {
            $debit = round((float) ($line['debit'] ?? 0), 2);
            $credit = round((float) ($line['credit'] ?? 0), 2);
            if (($debit > 0 && $credit > 0) || ($debit == 0 && $credit == 0)) {
                if ($debit == 0 && $credit == 0) {
                    continue;
                }
                throw ValidationException::withMessages(['lines' => 'لا يمكن أن يكون السطر مدينًا ودائنًا معًا']);
            }
            $lines[] = ['account_id' => (int) $line['account_id'], 'debit' => $debit, 'credit' => $credit];
        }
        $debitTotal = round(array_sum(array_column($lines, 'debit')), 2);
        $creditTotal = round(array_sum(array_column($lines, 'credit')), 2);
        if (count($lines) < 2 || $debitTotal <= 0 || abs($debitTotal - $creditTotal) > 0.004) {
            throw ValidationException::withMessages(['lines' => 'القيد يحتاج سطرين على الأقل ويجب أن يتوازن المدين والدائن']);
        }
        $supplierAccountUsed = Schema::hasColumn('accounts', 'is_supplier_account')
            && TenantDatabase::table('accounts')
                ->whereIn('id', array_column($lines, 'account_id'))
                ->where(function ($query): void {
                    $query->where('is_supplier_account', true)
                        ->orWhere('is_supplier_payables_parent', true);
                })
                ->exists();
        if ($supplierAccountUsed) {
            throw ValidationException::withMessages([
                'lines' => 'استخدم إجراءات حساب المورد لترحيل حركاته؛ لا يمكن إدخاله في قيد يومية عام.',
            ]);
        }
        if (Schema::hasTable('inventory_items')
            && TenantDatabase::table('accounts')
                ->where('acc_no', '1301')
                ->whereIn('id', array_column($lines, 'account_id'))
                ->exists()) {
            throw ValidationException::withMessages([
                'lines' => 'استخدم صفحة المخزون لترحيل حركات حساب 1301.',
            ]);
        }

        return [
            'movement_no' => trim($data['movement_no']),
            'entry_date' => $data['entry_date'],
            'region' => $data['region'],
            'description' => trim($data['description'] ?? ''),
            'status' => $data['status'] ?? 'draft',
            'entry_type' => $data['entry_type'] ?? 'عادي',
            'lines' => $lines,
        ];
    }

    private function applyJournalFilters($query, Request $request): void
    {
        if ($from = $request->query('from')) {
            $query->where('je.entry_date', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->where('je.entry_date', '<=', $to);
        }
        if ($region = $request->query('region')) {
            $query->where('je.region', $region);
        }
        if (in_array($request->query('status'), ['draft', 'posted'], true)) {
            $query->where('je.status', $request->query('status'));
        }
        if (in_array($request->query('type'), self::ENTRY_TYPES, true)) {
            $query->where('je.entry_type', $request->query('type'));
        }
        if ($accountNo = $request->query('acc_no')) {
            $query->whereExists(function ($sub) use ($accountNo) {
                $sub->selectRaw('1')->from('journal_lines as jl')->join('accounts as a', 'a.id', '=', 'jl.account_id')
                    ->whereColumn('jl.entry_id', 'je.id')->where('a.acc_no', 'like', "%{$accountNo}%");
            });
        }
        if ($search = trim((string) $request->query('q'))) {
            $query->where(fn ($q) => $q->where('je.movement_no', 'like', "%{$search}%")->orWhere('je.description', 'like', "%{$search}%"));
        }
    }

    public function ledger(Request $request): JsonResponse
    {
        $data = $request->validate(['acc_no' => ['required', 'string'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'region' => ['nullable', 'string']]);
        $account = TenantDatabase::table('accounts')->where('acc_no', $data['acc_no'])->first();
        if (! $account) {
            return response()->json(['error' => 'رقم الحساب غير موجود'], 404);
        }
        $openQuery = TenantDatabase::table('journal_lines as jl')->join('journal_entries as je', 'je.id', '=', 'jl.entry_id')
            ->where('jl.account_id', $account->id)->where('je.status', 'posted');
        $periodQuery = TenantDatabase::table('journal_lines as jl')->join('journal_entries as je', 'je.id', '=', 'jl.entry_id')
            ->where('jl.account_id', $account->id)->where('je.status', 'posted');
        $this->applyLedgerFilters($openQuery, $data, true);
        $this->applyLedgerFilters($periodQuery, $data, false);
        $opening = (float) $account->opening_balance + (float) $openQuery->sum(DB::raw('jl.debit - jl.credit'));
        $rows = $periodQuery->select('je.entry_date as date', 'je.movement_no', 'je.description', 'je.region', 'jl.debit', 'jl.credit')
            ->orderBy('je.entry_date')->orderBy('je.id')->orderBy('jl.id')->get();
        $balance = round($opening, 2);
        $debit = $credit = 0.0;
        foreach ($rows as $row) {
            $row->debit = round((float) $row->debit, 2);
            $row->credit = round((float) $row->credit, 2);
            $debit += $row->debit;
            $credit += $row->credit;
            $balance = round($balance + $row->debit - $row->credit, 2);
            $row->balance = $balance;
        }

        return response()->json([
            'account' => $account,
            'opening' => round($opening, 2),
            'rows' => $rows,
            'totals' => ['debit' => round($debit, 2), 'credit' => round($credit, 2), 'balance' => round($balance, 2)],
        ]);
    }

    private function applyLedgerFilters($query, array $data, bool $before): void
    {
        if (! empty($data['region'])) {
            $query->where('je.region', $data['region']);
        }
        if ($before && empty($data['from'])) {
            $query->whereRaw('1 = 0');

            return;
        }
        if (! empty($data['from'])) {
            $query->where('je.entry_date', $before ? '<' : '>=', $data['from']);
        }
        if (! empty($data['to']) && ! $before) {
            $query->where('je.entry_date', '<=', $data['to']);
        }
    }

    public function trialBalance(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'region' => ['nullable', 'string']]);
        $accounts = TenantDatabase::table('accounts as a')->select('a.id', 'a.acc_no', 'a.name', 'a.opening_balance')
            ->selectSub(function ($query) use ($data) {
                $query->from('journal_lines as jl')->join('journal_entries as je', 'je.id', '=', 'jl.entry_id')
                    ->whereColumn('jl.account_id', 'a.id')->where('je.status', 'posted');
                if (! empty($data['region'])) {
                    $query->where('je.region', $data['region']);
                }
                if (! empty($data['from'])) {
                    $query->where('je.entry_date', '<', $data['from']);
                } else {
                    $query->whereRaw('1 = 0');
                }
                $query->selectRaw('COALESCE(SUM(jl.debit - jl.credit), 0)');
            }, 'pre')->get();
        $period = TenantDatabase::table('journal_lines as jl')->join('journal_entries as je', 'je.id', '=', 'jl.entry_id')
            ->where('je.status', 'posted')
            ->when(! empty($data['from']), fn ($q) => $q->where('je.entry_date', '>=', $data['from']))
            ->when(! empty($data['to']), fn ($q) => $q->where('je.entry_date', '<=', $data['to']))
            ->when(! empty($data['region']), fn ($q) => $q->where('je.region', $data['region']))
            ->groupBy('jl.account_id')->selectRaw('jl.account_id, SUM(jl.debit) d, SUM(jl.credit) c')->get()->keyBy('account_id');
        $totals = ['o_debit' => 0.0, 'o_credit' => 0.0, 'p_debit' => 0.0, 'p_credit' => 0.0, 'f_debit' => 0.0, 'f_credit' => 0.0];
        $rows = [];
        foreach ($accounts as $account) {
            $mov = $period->get($account->id);
            $pd = round((float) ($mov->d ?? 0), 2);
            $pc = round((float) ($mov->c ?? 0), 2);
            $opening = round((float) $account->opening_balance + (float) $account->pre, 2);
            $od = max($opening, 0);
            $oc = max(-$opening, 0);
            $final = round($opening + $pd - $pc, 2);
            $fd = max($final, 0);
            $fc = max(-$final, 0);
            if ($od == 0 && $oc == 0 && $pd == 0 && $pc == 0) {
                continue;
            }
            $rows[] = [$account->acc_no, $account->name, $od, $oc, $pd, $pc, $fd, $fc];
            foreach (['o_debit' => $od, 'o_credit' => $oc, 'p_debit' => $pd, 'p_credit' => $pc, 'f_debit' => $fd, 'f_credit' => $fc] as $key => $value) {
                $totals[$key] += $value;
            }
        }
        usort($rows, fn ($a, $b) => [strlen((string) $a[0]), $a[0]] <=> [strlen((string) $b[0]), $b[0]]);
        foreach ($totals as &$amount) {
            $amount = round($amount, 2);
        }

        return response()->json(['rows' => $rows, 'totals' => $totals, 'balanced' => abs($totals['p_debit'] - $totals['p_credit']) <= 0.01]);
    }

    public function budget(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'region' => ['nullable', 'string'], 'type' => ['nullable', 'string']]);
        $accounts = TenantDatabase::table('accounts')->orderByRaw('CAST(acc_no AS UNSIGNED), acc_no')
            ->when(! empty($data['type']), fn ($q) => $q->where('type', $data['type']))->get();
        $actuals = TenantDatabase::table('journal_lines as jl')->join('journal_entries as je', 'je.id', '=', 'jl.entry_id')
            ->where('je.status', 'posted')
            ->when(! empty($data['from']), fn ($q) => $q->where('je.entry_date', '>=', $data['from']))
            ->when(! empty($data['to']), fn ($q) => $q->where('je.entry_date', '<=', $data['to']))
            ->when(! empty($data['region']), fn ($q) => $q->where('je.region', $data['region']))
            ->groupBy('jl.account_id')->selectRaw('jl.account_id, SUM(jl.debit) d, SUM(jl.credit) c')->get()->keyBy('account_id');
        $totalBudget = $totalActual = 0.0;
        $rows = $accounts->map(function ($account) use ($actuals, &$totalBudget, &$totalActual) {
            $movement = $actuals->get($account->id);
            $debit = (float) ($movement->d ?? 0);
            $credit = (float) ($movement->c ?? 0);
            $actual = $this->budgetActual($account->type, $debit, $credit);
            $budget = (float) $account->budget;
            $pct = $budget ? round($actual / $budget * 100, 1) : 0;
            $status = ! $budget ? 'بدون ميزانية' : ($pct <= 70 ? 'أقل من المتوقع' : ($pct <= 90 ? 'ضمن الخطة' : ($pct <= 100 ? 'قريب من الحد' : ($pct <= 110 ? 'يزيد قليلاً' : 'تجاوز الحد'))));
            $totalBudget += $budget;
            $totalActual += $actual;

            return ['id' => $account->id, 'acc_no' => $account->acc_no, 'name' => $account->name, 'type' => $account->type, 'budget' => $budget, 'actual' => round($actual, 2), 'variance' => round($budget - $actual, 2), 'pct' => $pct, 'status' => $status];
        });
        $totalBudget = round($totalBudget, 2);
        $totalActual = round($totalActual, 2);

        return response()->json([
            'entries' => $rows,
            'summary' => ['budget' => $totalBudget, 'actual' => $totalActual, 'variance' => round($totalBudget - $totalActual, 2), 'pct' => $totalBudget ? round($totalActual / $totalBudget * 100, 1) : 0],
        ]);
    }

    public function incomeStatement(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'region' => ['nullable', 'string']]);
        $rows = TenantDatabase::table('accounts as a')
            ->leftJoin('journal_lines as jl', 'jl.account_id', '=', 'a.id')
            ->leftJoin('journal_entries as je', function ($join) use ($data) {
                $join->on('je.id', '=', 'jl.entry_id')->where('je.status', 'posted');
                if (! empty($data['region'])) {
                    $join->where('je.region', $data['region']);
                }
                if (! empty($data['from'])) {
                    $join->where('je.entry_date', '>=', $data['from']);
                }
                if (! empty($data['to'])) {
                    $join->where('je.entry_date', '<=', $data['to']);
                }
            })
            ->whereIn('a.type', ['إيرادات', 'مصروفات'])
            ->groupBy('a.id', 'a.acc_no', 'a.name', 'a.type')
            ->orderByRaw('CAST(a.acc_no AS UNSIGNED), a.acc_no')
            ->select('a.acc_no', 'a.name', 'a.type')
            ->selectRaw('COALESCE(SUM(CASE WHEN je.id IS NULL THEN 0 ELSE jl.debit END), 0) d')
            ->selectRaw('COALESCE(SUM(CASE WHEN je.id IS NULL THEN 0 ELSE jl.credit END), 0) c')
            ->get();
        $revenues = [];
        $expenses = [];
        foreach ($rows as $row) {
            if ($row->type === 'إيرادات') {
                $revenues[] = ['acc_no' => $row->acc_no, 'name' => $row->name, 'amount' => round((float) $row->c - (float) $row->d, 2)];
            } else {
                $expenses[] = ['acc_no' => $row->acc_no, 'name' => $row->name, 'amount' => round((float) $row->d - (float) $row->c, 2)];
            }
        }
        $revenueTotal = round(array_sum(array_column($revenues, 'amount')), 2);
        $expenseTotal = round(array_sum(array_column($expenses, 'amount')), 2);

        return response()->json([
            'revenues' => $revenues,
            'revenues_total' => $revenueTotal,
            'expenses' => $expenses,
            'expenses_total' => $expenseTotal,
            'net' => round($revenueTotal - $expenseTotal, 2),
        ]);
    }

    public function balanceSheet(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'region' => ['nullable', 'string']]);
        $balances = $this->balancesAsOf($data['to'] ?? null, $data['region'] ?? null);
        $assets = [];
        $liabilitiesEquity = [];
        $assetsTotal = $liabilitiesTotal = $netCumulative = 0.0;
        foreach ($balances as $account) {
            if ($account['type'] === 'أصول') {
                $assets[] = $account;
                $assetsTotal += $account['amount'];
            } elseif (in_array($account['type'], ['خصوم', 'حقوق ملكية'], true)) {
                $account['amount'] = round(-$account['amount'], 2);
                $liabilitiesEquity[] = $account;
                $liabilitiesTotal += $account['amount'];
            }
            if ($account['type'] === 'إيرادات') {
                $netCumulative -= $account['amount'];
            } elseif ($account['type'] === 'مصروفات') {
                $netCumulative -= $account['amount'];
            }
        }
        $netCumulative = round($netCumulative, 2);
        $income = $this->incomeStatementData($data['from'] ?? null, $data['to'] ?? null, $data['region'] ?? null);
        $totalWithIncome = round($liabilitiesTotal + $netCumulative, 2);
        $difference = round($assetsTotal - $totalWithIncome, 2);

        return response()->json([
            'assets' => $assets,
            'assets_total' => round($assetsTotal, 2),
            'liabilities_equity' => $liabilitiesEquity,
            'liab_equity_total' => round($liabilitiesTotal, 2),
            'net_cumulative' => $netCumulative,
            'net_period' => $income['net'],
            'total_with_income' => $totalWithIncome,
            'difference' => $difference,
            'balanced' => abs($difference) <= 0.02,
        ]);
    }

    public function cashFlow(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'region' => ['nullable', 'string']]);
        $cashAccounts = TenantDatabase::table('accounts')->where('type', 'أصول')
            ->where(function ($query) {
                $query->where('name', 'like', '%صندوق%')->orWhere('name', 'like', '%بنك%')->orWhere('name', 'like', '%نقد%');
            })->orderByRaw('CAST(acc_no AS UNSIGNED), acc_no')->get();
        $totals = ['opening' => 0.0, 'inflow' => 0.0, 'outflow' => 0.0, 'closing' => 0.0];
        $rows = [];
        foreach ($cashAccounts as $account) {
            $openingQuery = TenantDatabase::table('journal_lines as jl')->join('journal_entries as je', 'je.id', '=', 'jl.entry_id')
                ->where('jl.account_id', $account->id)->where('je.status', 'posted');
            if (! empty($data['region'])) {
                $openingQuery->where('je.region', $data['region']);
            }
            if (! empty($data['from'])) {
                $openingQuery->where('je.entry_date', '<', $data['from']);
            }
            $opening = (float) $account->opening_balance + (float) $openingQuery->sum(DB::raw('jl.debit - jl.credit'));
            $periodQuery = TenantDatabase::table('journal_lines as jl')->join('journal_entries as je', 'je.id', '=', 'jl.entry_id')
                ->where('jl.account_id', $account->id)->where('je.status', 'posted')
                ->when(! empty($data['from']), fn ($q) => $q->where('je.entry_date', '>=', $data['from']))
                ->when(! empty($data['to']), fn ($q) => $q->where('je.entry_date', '<=', $data['to']))
                ->when(! empty($data['region']), fn ($q) => $q->where('je.region', $data['region']));
            $inflow = (float) $periodQuery->sum('jl.debit');
            $outflow = (float) $periodQuery->sum('jl.credit');
            $closing = round($opening + $inflow - $outflow, 2);
            $rows[] = ['acc_no' => $account->acc_no, 'name' => $account->name, 'opening' => round($opening, 2), 'inflow' => round($inflow, 2), 'outflow' => round($outflow, 2), 'closing' => $closing];
            $totals['opening'] += $opening;
            $totals['inflow'] += $inflow;
            $totals['outflow'] += $outflow;
            $totals['closing'] += $closing;
        }
        foreach ($totals as &$amount) {
            $amount = round($amount, 2);
        }

        return response()->json(['rows' => $rows, 'totals' => $totals, 'net_flow' => round($totals['inflow'] - $totals['outflow'], 2)]);
    }

    private function balancesAsOf(?string $to, ?string $region): array
    {
        $accounts = TenantDatabase::table('accounts as a')
            ->leftJoin('journal_lines as jl', 'jl.account_id', '=', 'a.id')
            ->leftJoin('journal_entries as je', function ($join) use ($to, $region) {
                $join->on('je.id', '=', 'jl.entry_id')->where('je.status', 'posted');
                if ($to) {
                    $join->where('je.entry_date', '<=', $to);
                }
                if ($region) {
                    $join->where('je.region', $region);
                }
            })
            ->groupBy('a.id', 'a.acc_no', 'a.name', 'a.type', 'a.opening_balance')
            ->orderByRaw('CAST(a.acc_no AS UNSIGNED), a.acc_no')
            ->select('a.id', 'a.acc_no', 'a.name', 'a.type', 'a.opening_balance')
            ->selectRaw('COALESCE(SUM(CASE WHEN je.id IS NULL THEN 0 ELSE jl.debit - jl.credit END), 0) movement')
            ->get();

        return $accounts->mapWithKeys(fn ($a) => [$a->acc_no => [
            'id' => $a->id,
            'acc_no' => $a->acc_no,
            'name' => $a->name,
            'type' => $a->type,
            'amount' => round((float) $a->opening_balance + (float) $a->movement, 2),
        ]])->all();
    }

    private function incomeStatementData(?string $from, ?string $to, ?string $region): array
    {
        $request = Request::create('/api/income-statement', 'GET', array_filter(['from' => $from, 'to' => $to, 'region' => $region]));

        return $this->incomeStatement($request)->getData(true);
    }

    private function budgetActual(string $type, float $debit, float $credit): float
    {
        return match ($type) {
            'مصروفات' => $debit - $credit,
            'إيرادات' => $credit - $debit,
            default => $debit - $credit,
        };
    }

    public function users(): JsonResponse
    {
        return response()->json(['users' => User::query()->select('id', 'username', 'name', 'email', 'role', 'security_question', 'created_at')->orderBy('id')->get()]);
    }

    public function createUser(Request $request): JsonResponse
    {
        $request->merge([
            'username' => Str::lower(trim((string) $request->input('username'))),
        ]);
        $tenantId = Auth::user()->tenant_id;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', Rule::unique('users', 'username')->where('tenant_id', $tenantId)],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'role' => ['required', 'in:'.implode(',', self::USER_ROLES)],
            'password' => ['required', 'string', 'min:8', 'regex:/[A-Za-z]/', 'regex:/\d/'],
            'security_question' => ['nullable', 'string', 'max:500'],
            'security_answer' => ['nullable', 'string', 'required_with:security_question'],
        ]);
        User::create([
            'username' => Str::lower(trim($data['username'])),
            'name' => trim($data['name']),
            'email' => Str::lower(trim($data['email'])),
            'password' => $data['password'],
            'password_hash' => Hash::make($data['password']),
            'role' => $data['role'],
            'security_question' => trim($data['security_question'] ?? ''),
            'security_answer_hash' => filled($data['security_answer'] ?? null) ? Hash::make(trim($data['security_answer'])) : '',
            'status' => true,
            'tenant_id' => Auth::user()->tenant_id,
        ]);
        $this->audit(Auth::user()->name, 'إضافة مستخدم', trim($data['username']));

        return response()->json(['ok' => true]);
    }

    public function updateUser(Request $request, int $id): JsonResponse
    {
        $user = User::findOrFail($id);
        $request->merge([
            'username' => Str::lower(trim((string) $request->input('username'))),
        ]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', Rule::unique('users', 'username')->where('tenant_id', $user->tenant_id)->ignore($user->id)],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,'.$id],
            'role' => ['required', 'in:'.implode(',', self::USER_ROLES)],
        ]);

        if ($user->role === 'admin' && $data['role'] !== 'admin') {
            if ($user->id === Auth::id() || User::where('role', 'admin')->count() <= 1) {
                return response()->json(['error' => 'لا يمكن تغيير صلاحية آخر مدير نظام'], 400);
            }
        }

        if ($user->role === 'staff' && $data['role'] !== 'staff') {
            $user->regions()->sync([]);
        }

        $user->name = trim($data['name']);
        $user->username = Str::lower(trim($data['username']));
        $user->email = Str::lower(trim($data['email']));
        $user->role = $data['role'];
        $user->save();
        $this->audit(Auth::user()->name, 'تعديل بيانات مستخدم', $user->username);

        return response()->json(['ok' => true]);
    }

    public function setUserSecurity(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['security_question' => ['required', 'string', 'max:500'], 'security_answer' => ['required', 'string']]);
        $user = User::findOrFail($id);
        $user->security_question = trim($data['security_question']);
        $user->security_answer_hash = Hash::make(trim($data['security_answer']));
        $user->save();
        $this->audit(Auth::user()->name, 'تحديث سؤال أمان', $user->username);

        return response()->json(['ok' => true]);
    }

    public function setUserPassword(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'min:8', 'regex:/[A-Za-z]/', 'regex:/\d/']]);
        $user = User::findOrFail($id);
        $user->password = $data['password'];
        $user->password_hash = Hash::make($data['password']);
        $user->save();
        $this->audit(Auth::user()->name, 'تغيير كلمة مرور', $user->username);

        return response()->json(['ok' => true]);
    }

    public function deleteUser(int $id): JsonResponse
    {
        if ($id === Auth::id()) {
            return response()->json(['error' => 'لا يمكنك حذف نفسك'], 400);
        }
        $user = User::findOrFail($id);
        if ($user->role === 'admin' && User::where('role', 'admin')->count() <= 1) {
            return response()->json(['error' => 'لا يمكن حذف آخر مدير نظام'], 400);
        }
        $user->delete();
        $this->audit(Auth::user()->name, 'حذف مستخدم', $user->username);

        return response()->json(['ok' => true]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'old' => ['required', 'string'],
            'new' => ['required', 'string', 'min:8', 'different:old', 'regex:/[A-Za-z]/', 'regex:/\d/'],
        ]);
        $user = Auth::user();
        if (! $this->passwordMatches($data['old'], $user->password_hash)) {
            return response()->json(['error' => 'كلمة المرور الحالية غير صحيحة'], 400);
        }
        $user->password = $data['new'];
        $user->password_hash = Hash::make($data['new']);
        $user->save();
        $this->audit($user->name, 'تغيير كلمة مروره الشخصية');

        return response()->json(['ok' => true]);
    }

    public function regions(): JsonResponse
    {
        return response()->json(['regions' => TenantDatabase::table('regions')->orderBy('id')->get()->map(function ($region) {
            $region->usage_count = TenantDatabase::table('journal_entries')->where('region', $region->name)->count()
                + TenantDatabase::table('hotels')->where('region_id', $region->id)->count()
                + TenantDatabase::table('trips')->where('region_id', $region->id)->count()
                + TenantDatabase::table('boats')->where('region_id', $region->id)->count()
                + TenantDatabase::table('vehicles')->where('region_id', $region->id)->count()
                + TenantDatabase::table('staff_region_assignments')->where('region_id', $region->id)->count();

            return $region;
        })]);
    }

    public function regionHotels(): JsonResponse
    {
        return response()->json([
            'regions' => TenantDatabase::table('regions')->orderByDesc('is_active')->orderBy('name')->get(['id', 'name', 'is_active']),
            'hotels' => TenantDatabase::table('hotels')
                ->leftJoin('regions', 'regions.id', '=', 'hotels.region_id')
                ->orderBy('hotels.name')
                ->get([
                    'hotels.id',
                    'hotels.name',
                    'hotels.region_id',
                    'regions.name as region_name',
                    'regions.is_active as region_is_active',
                ]),
        ]);
    }

    public function regionTrips(): JsonResponse
    {
        return response()->json([
            'regions' => TenantDatabase::table('regions')->orderByDesc('is_active')->orderBy('name')->get(['id', 'name', 'is_active']),
            'trips' => TenantDatabase::table('trips')
                ->leftJoin('regions', 'regions.id', '=', 'trips.region_id')
                ->orderBy('trips.name')
                ->get([
                    'trips.id',
                    'trips.name',
                    'trips.region_id',
                    'regions.name as region_name',
                    'regions.is_active as region_is_active',
                ]),
        ]);
    }

    public function tripHotels(): JsonResponse
    {
        return response()->json([
            'trips' => TenantDatabase::table('trips')
                ->leftJoin('regions', 'regions.id', '=', 'trips.region_id')
                ->orderBy('trips.name')
                ->get([
                    'trips.id',
                    'trips.name',
                    'trips.region_id',
                    'regions.name as region_name',
                    'regions.is_active as region_is_active',
                ]),
            'hotels' => TenantDatabase::table('hotels')
                ->join('regions', 'regions.id', '=', 'hotels.region_id')
                ->where('hotels.status', true)
                ->where('regions.is_active', true)
                ->orderBy('hotels.name')
                ->get([
                    'hotels.id',
                    'hotels.name',
                    'hotels.region_id',
                    'regions.name as region_name',
                ]),
            'assignments' => TenantDatabase::table('trips_hotels')
                ->where('status', true)
                ->get(['trip_id', 'hotel_id', 'pickup_time']),
        ]);
    }

    public function updateTripHotels(Request $request, int $id): JsonResponse
    {
        $trip = TenantDatabase::table('trips')->where('id', $id)->first();
        abort_if(! $trip, 404, 'الرحلة غير موجودة');

        $data = $request->validate([
            'hotel_ids' => ['present', 'array'],
            'hotel_ids.*' => ['required', 'integer', 'distinct', 'tenant_exists:hotels,id'],
            'hotel_times' => ['sometimes', 'array'],
            'hotel_times.*' => ['nullable', 'date_format:H:i'],
        ]);

        if (! $trip->region_id || ! TenantDatabase::table('regions')->where('id', $trip->region_id)->where('is_active', true)->exists()) {
            return response()->json(['error' => 'حدد منطقة نشطة للرحلة أولًا.'], 422);
        }

        $hotelIds = collect($data['hotel_ids'])->map(fn ($hotelId) => (int) $hotelId)->all();
        $validHotelCount = TenantDatabase::table('hotels')
            ->join('regions', 'regions.id', '=', 'hotels.region_id')
            ->whereIn('hotels.id', $hotelIds)
            ->where('hotels.region_id', $trip->region_id)
            ->where('hotels.status', true)
            ->where('regions.is_active', true)
            ->count();

        if ($validHotelCount !== count($hotelIds)) {
            return response()->json(['error' => 'اختر فنادق نشطة تابعة لمنطقة الرحلة فقط.'], 422);
        }

        DB::transaction(function () use ($id, $hotelIds, $data): void {
            $existingAssignments = TenantDatabase::table('trips_hotels')
                ->where('trip_id', $id)
                ->get(['hotel_id', 'pickup_time'])
                ->keyBy(fn ($assignment) => (int) $assignment->hotel_id);

            TenantDatabase::table('trips_hotels')
                ->where('trip_id', $id)
                ->whereNotIn('hotel_id', $hotelIds ?: [0])
                ->where('status', true)
                ->update(['status' => false, 'updated_at' => now()]);

            foreach ($hotelIds as $hotelId) {
                $pickupTime = array_key_exists($hotelId, $data['hotel_times'] ?? [])
                    ? ($data['hotel_times'][$hotelId] ?: null)
                    : ($existingAssignments->get($hotelId)?->pickup_time);
                TenantDatabase::table('trips_hotels')->updateOrInsert(
                    ['trip_id' => $id, 'hotel_id' => $hotelId],
                    [
                        'status' => true,
                        'pickup_time' => $pickupTime,
                        'updated_at' => now(),
                        ...(! $existingAssignments->has($hotelId) ? ['created_at' => now()] : []),
                    ],
                );
            }
        });

        $hotelNames = TenantDatabase::table('hotels')->whereIn('id', $hotelIds)->orderBy('name')->pluck('name')->implode('، ');
        $this->audit(Auth::user()->name, 'ربط فنادق برحلة', $trip->name.' — '.($hotelNames ?: 'تم إلغاء كل الفنادق'));

        return response()->json(['ok' => true]);
    }

    public function assignTripRegion(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'region_id' => [
                'present',
                'nullable',
                'integer',
                Rule::exists('regions', 'id')->where('is_active', true)->where('tenant_id', TenantContext::id()),
            ],
        ]);
        $trip = TenantDatabase::table('trips')->where('id', $id)->first();
        abort_if(! $trip, 404, 'الرحلة غير موجودة');

        TenantDatabase::table('trips')->where('id', $id)->update([
            'region_id' => $data['region_id'],
            'updated_at' => now(),
        ]);
        $regionName = $data['region_id']
            ? TenantDatabase::table('regions')->where('id', $data['region_id'])->value('name')
            : 'بدون منطقة';
        $this->audit(Auth::user()->name, 'تحديد منطقة رحلة', $trip->name.' — '.$regionName);

        return response()->json(['ok' => true]);
    }

    public function assignHotelRegion(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'region_id' => [
                'present',
                'nullable',
                'integer',
                Rule::exists('regions', 'id')->where('is_active', true)->where('tenant_id', TenantContext::id()),
            ],
        ]);
        $hotel = TenantDatabase::table('hotels')->where('id', $id)->first();
        abort_if(! $hotel, 404, 'الفندق غير موجود');

        TenantDatabase::table('hotels')->where('id', $id)->update([
            'region_id' => $data['region_id'],
            'updated_at' => now(),
        ]);
        $this->audit(Auth::user()->name, 'تحديد منطقة فندق', $hotel->name.' — '.($data['region_id'] ? TenantDatabase::table('regions')->where('id', $data['region_id'])->value('name') : 'بدون منطقة'));

        return response()->json(['ok' => true]);
    }

    public function updateUserRegions(Request $request, int $id): JsonResponse
    {
        $user = User::query()->where('role', 'staff')->findOrFail($id);
        $data = $request->validate([
            'region_ids' => ['present', 'array'],
            'region_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('regions', 'id')->where('is_active', true)->where('tenant_id', TenantContext::id()),
            ],
        ]);

        $regionAssignments = array_fill_keys(
            $data['region_ids'],
            ['tenant_id' => TenantContext::id()],
        );
        $user->regions()->sync($regionAssignments);
        $regionNames = TenantDatabase::table('regions')->whereIn('id', $data['region_ids'])->orderBy('name')->pluck('name')->implode('، ');
        $this->audit(Auth::user()->name, 'تحديد مناطق موظف', $user->name.' — '.($regionNames ?: 'بدون مناطق'));

        return response()->json(['ok' => true]);
    }

    public function createRegion(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120', Rule::unique('regions', 'name')->where('tenant_id', TenantContext::id())]]);
        $id = TenantDatabase::table('regions')->insertGetId(['name' => trim($data['name']), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit(Auth::user()->name, 'إضافة منطقة', $data['name']);

        return response()->json(['ok' => true, 'id' => $id]);
    }

    public function renameRegion(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120', Rule::unique('regions', 'name')->ignore($id)->where('tenant_id', TenantContext::id())]]);
        $region = TenantDatabase::table('regions')->find($id);
        abort_if(! $region, 404, 'المنطقة غير موجودة');
        DB::transaction(function () use ($id, $region, $data) {
            TenantDatabase::table('regions')->where('id', $id)->update(['name' => trim($data['name']), 'updated_at' => now()]);
            $entries = TenantDatabase::table('journal_entries')->where('region', $region->name);
            if (Schema::hasTable('company_collection_deposits')
                && Schema::hasColumn('company_collection_deposits', 'journal_entry_id')) {
                $entries->whereNotIn(
                    'id',
                    TenantDatabase::table('company_collection_deposits')
                        ->select('journal_entry_id')
                        ->whereNotNull('journal_entry_id')
                );
            }
            $entries->update(['region' => trim($data['name'])]);
        });
        $this->audit(Auth::user()->name, 'تعديل منطقة', $data['name']);

        return response()->json(['ok' => true]);
    }

    public function deactivateRegion(int $id): JsonResponse
    {
        TenantDatabase::table('regions')->where('id', $id)->update(['is_active' => false, 'updated_at' => now()]);
        $this->audit(Auth::user()->name, 'تعطيل منطقة', (string) $id);

        return response()->json(['ok' => true]);
    }

    public function activateRegion(int $id): JsonResponse
    {
        TenantDatabase::table('regions')->where('id', $id)->update(['is_active' => true, 'updated_at' => now()]);
        $this->audit(Auth::user()->name, 'تفعيل منطقة', (string) $id);

        return response()->json(['ok' => true]);
    }

    public function deleteRegion(int $id): JsonResponse
    {
        $region = TenantDatabase::table('regions')->find($id);
        abort_if(! $region, 404, 'المنطقة غير موجودة');
        $count = TenantDatabase::table('journal_entries')->where('region', $region->name)->count()
            + TenantDatabase::table('hotels')->where('region_id', $region->id)->count()
            + TenantDatabase::table('trips')->where('region_id', $region->id)->count()
            + TenantDatabase::table('boats')->where('region_id', $region->id)->count()
            + TenantDatabase::table('vehicles')->where('region_id', $region->id)->count()
            + TenantDatabase::table('staff_region_assignments')->where('region_id', $region->id)->count();
        if ($count > 0) {
            return response()->json(['error' => "لا يمكن الحذف — توجد {$count} ارتباطات بهذه المنطقة. أزل الارتباطات أو عطّل المنطقة بدلًا من الحذف"], 400);
        }
        TenantDatabase::table('regions')->where('id', $id)->delete();
        $this->audit(Auth::user()->name, 'حذف منطقة', (string) $id);

        return response()->json(['ok' => true]);
    }

    public function importAccounts(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx', 'max:10240']]);
        $rows = $this->spreadsheetRows($request->file('file')->getRealPath());
        [$headerIndex, $headers] = $this->findSpreadsheetHeaders($rows, [
            'name' => ['اسم الحساب', 'الحساب', 'الاسم'],
            'acc_no' => ['رقم الحساب', 'كود الحساب', 'الكود', 'رقم'],
            'type' => ['النوع', 'نوع الحساب'],
            'opening' => ['رصيد افتتاحي', 'افتتاحي'],
        ]);
        if ($headerIndex === null || ! isset($headers['name'], $headers['acc_no'])) {
            return response()->json(['error' => 'لم يتم العثور على عمودي (اسم الحساب / رقم الحساب). تأكد من استخدام القالب الصحيح.'], 400);
        }

        $added = $updated = 0;
        $errors = [];
        DB::transaction(function () use ($rows, $headerIndex, $headers, &$added, &$updated, &$errors) {
            foreach (array_slice($rows, $headerIndex + 1, null, true) as $index => $row) {
                $number = $this->normalizeCell($row[$headers['acc_no']] ?? '');
                $name = $this->normalizeCell($row[$headers['name']] ?? '');
                if ($number === '' && $name === '') {
                    continue;
                }
                if ($number === '' || $name === '') {
                    $errors[] = 'صف '.($index + 1).': اسم الحساب ورقم الحساب مطلوبان معًا — تم تخطيه';

                    continue;
                }
                $account = TenantDatabase::table('accounts')->where('acc_no', $number)->first();
                if ($account && $this->isInventoryAccountingAccount((int) $account->id)) {
                    $errors[] = 'صف '.($index + 1).': حساب مرتبط بحركات مخزون مثبتة؛ لا يمكن تعديله عبر استيراد دليل الحسابات';

                    continue;
                }
                if ($account && $this->isSupplierAccountingAccount((int) $account->id)) {
                    $errors[] = 'صف '.($index + 1).': حساب مورد محمي؛ لا يمكن تعديله عبر استيراد دليل الحسابات';

                    continue;
                }
                $values = ['updated_at' => now()];
                if ($account?->is_system) {
                    $values['opening_balance'] = $this->spreadsheetNumber($row[$headers['opening']] ?? 0);
                    if ($name !== $account->name || $this->normalizeCell($row[$headers['type']] ?? '') !== $account->type) {
                        $errors[] = 'صف '.($index + 1).': الحساب أساسي ومشترك؛ تم تحديث رصيده الافتتاحي فقط';
                    }
                } else {
                    $values += [
                        'name' => $name,
                        'type' => $this->normalizeCell($row[$headers['type']] ?? ''),
                        'opening_balance' => $this->spreadsheetNumber($row[$headers['opening']] ?? 0),
                    ];
                }
                if ($account) {
                    TenantDatabase::table('accounts')->where('id', $account->id)->update($values);
                    $updated++;
                } else {
                    TenantDatabase::table('accounts')->insert($values + ['acc_no' => $number, 'budget' => 0, 'created_at' => now()]);
                    $added++;
                }
            }
        });
        $this->audit(Auth::user()->name, 'استيراد دليل حسابات', "جديد: {$added} | محدّث: {$updated}");

        return response()->json(['ok' => true, 'added' => $added, 'updated' => $updated, 'errors' => array_slice($errors, 0, 10)]);
    }

    public function importJournal(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx', 'max:10240'],
            'region' => ['required', 'string', 'tenant_exists:regions,name'],
            'post' => ['nullable', 'in:0,1'],
        ]);
        $rows = $this->spreadsheetRows($request->file('file')->getRealPath());
        [$headerIndex, $headers] = $this->findSpreadsheetHeaders($rows, [
            'movement' => ['رقم الحركة', 'رقم الحركة', 'رقم القيد', 'قيد', 'الحركة'],
            'date' => ['التاريخ', 'تاريخ'],
            'debit' => ['مدين', 'له'],
            'credit' => ['دائن', 'عليه'],
            'name' => ['اسم الحساب', 'إسم الحساب', 'الحساب', 'الاسم'],
            'acc_no' => ['رقم الحساب', 'كود الحساب', 'الكود'],
            'description' => ['البيان', 'شرح', 'الوصف', 'ملاحظات'],
            'region' => ['المنطقة', 'منطقة', 'الفرع'],
        ]);
        if ($headerIndex === null || ! isset($headers['movement'], $headers['acc_no'])) {
            return response()->json(['error' => 'تعذر التعرف على أعمدة قالب دفتر اليومية.'], 400);
        }

        $groups = [];
        $errors = [];
        $auto = 0;
        foreach (array_slice($rows, $headerIndex + 1, null, true) as $index => $row) {
            $accountNo = $this->normalizeCell($row[$headers['acc_no']] ?? '');
            $debit = round($this->spreadsheetNumber($row[$headers['debit']] ?? 0), 2);
            $credit = round($this->spreadsheetNumber($row[$headers['credit']] ?? 0), 2);
            if ($accountNo === '' && $debit == 0 && $credit == 0) {
                continue;
            }
            if ($debit < 0 || $credit < 0 || ($debit > 0 && $credit > 0) || ($debit == 0 && $credit == 0)) {
                $errors[] = 'صف '.($index + 1).': قيمة المدين أو الدائن غير صالحة — تم تخطيه';

                continue;
            }
            $movement = $this->normalizeCell($row[$headers['movement']] ?? '');
            if ($movement === '') {
                $movement = '#تلقائي-'.(++$auto);
            }
            $date = $this->spreadsheetDate($row[$headers['date']] ?? null);
            $groups[$movement] ??= [
                'movement' => $movement,
                'date' => $date,
                'description' => $this->normalizeCell($row[$headers['description']] ?? ''),
                'region' => $this->normalizeCell($row[$headers['region']] ?? ''),
                'lines' => [],
            ];
            $groups[$movement]['date'] ??= $date;
            if ($groups[$movement]['description'] === '') {
                $groups[$movement]['description'] = $this->normalizeCell($row[$headers['description']] ?? '');
            }
            if ($groups[$movement]['region'] === '') {
                $groups[$movement]['region'] = $this->normalizeCell($row[$headers['region']] ?? '');
            }
            $groups[$movement]['lines'][] = [
                'acc_no' => $accountNo,
                'name' => $this->normalizeCell($row[$headers['name']] ?? ''),
                'debit' => $debit,
                'credit' => $credit,
            ];
        }
        if (! $groups) {
            return response()->json(['ok' => false, 'added' => 0, 'drafts' => 0, 'new_accounts' => 0, 'skipped' => count($errors), 'errors' => array_slice($errors ?: ['لم يتم العثور على بيانات صالحة في الملف'], 0, 10)]);
        }

        $added = $drafts = $newAccounts = 0;
        $fallbackRegion = $request->input('region');
        $shouldPost = $request->input('post') === '1';
        DB::transaction(function () use ($groups, &$errors, &$added, &$drafts, &$newAccounts, $fallbackRegion, $shouldPost) {
            foreach ($groups as $group) {
                $lines = [];
                $containsSupplierAccount = false;
                $containsInventoryAccount = false;
                foreach ($group['lines'] as $line) {
                    if ($line['acc_no'] === '') {
                        $errors[] = 'رقم الحركة '.$group['movement'].': سطر بدون رقم حساب — تم تخطيه';

                        continue;
                    }
                    if (Schema::hasTable('inventory_items') && $line['acc_no'] === '1301') {
                        $containsInventoryAccount = true;

                        break;
                    }
                    $account = TenantDatabase::table('accounts')->where('acc_no', $line['acc_no'])->first();
                    if ($account && $this->isSupplierAccountingAccount((int) $account->id)) {
                        $containsSupplierAccount = true;
                        break;
                    }
                    if (! $account) {
                        $accountId = TenantDatabase::table('accounts')->insertGetId([
                            'acc_no' => $line['acc_no'],
                            'name' => $line['name'] ?: 'حساب مستورد '.$line['acc_no'],
                            'type' => '',
                            'opening_balance' => 0,
                            'budget' => 0,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $newAccounts++;
                    } else {
                        $accountId = $account->id;
                    }
                    $lines[] = ['account_id' => $accountId, 'debit' => $line['debit'], 'credit' => $line['credit']];
                }
                if ($containsInventoryAccount) {
                    $errors[] = 'رقم الحركة '.$group['movement'].': استخدم صفحة المخزون لترحيل حركات حساب 1301 — تم تخطي القيد';

                    continue;
                }
                if ($containsSupplierAccount) {
                    $errors[] = 'رقم الحركة '.$group['movement'].': حساب مورد محمي؛ استخدم إجراء المورد المالي — تم تخطي القيد';

                    continue;
                }
                if (count($lines) < 2) {
                    $errors[] = 'رقم الحركة '.$group['movement'].': يحتاج القيد سطرين صالحين على الأقل — تم تخطيه';

                    continue;
                }
                $debitTotal = round(array_sum(array_column($lines, 'debit')), 2);
                $creditTotal = round(array_sum(array_column($lines, 'credit')), 2);
                $balanced = abs($debitTotal - $creditTotal) <= 0.004 && $debitTotal > 0;
                $status = $balanced && $shouldPost ? 'posted' : 'draft';
                if (! $balanced) {
                    $drafts++;
                    $errors[] = 'رقم الحركة '.$group['movement'].' غير متوازن وأُضيف كمسودة';
                }
                $movement = $group['movement'];
                $suffix = 2;
                while (TenantDatabase::table('journal_entries')->where('movement_no', $movement)->exists()) {
                    $movement = $group['movement'].'-'.$suffix++;
                }
                $region = in_array($group['region'], TenantDatabase::table('regions')->where('is_active', true)->pluck('name')->all(), true)
                    ? $group['region']
                    : $fallbackRegion;
                if ($group['region'] && $region !== $group['region']) {
                    $errors[] = 'رقم الحركة '.$movement.': المنطقة غير معروفة — استُخدمت المنطقة المختارة';
                }
                $entryId = TenantDatabase::table('journal_entries')->insertGetId([
                    'movement_no' => $movement,
                    'entry_date' => $group['date'] ?: now()->toDateString(),
                    'description' => $group['description'],
                    'region' => $region,
                    'status' => $status,
                    'entry_type' => 'عادي',
                    'created_by' => Auth::id(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                foreach ($lines as $line) {
                    TenantDatabase::table('journal_lines')->insert($line + ['entry_id' => $entryId]);
                }
                $added++;
            }
        });
        $this->audit(Auth::user()->name, 'استيراد دفتر يومية', "قيود: {$added} | حسابات جديدة: {$newAccounts}");

        return response()->json(['ok' => true, 'added' => $added, 'drafts' => $drafts, 'new_accounts' => $newAccounts, 'skipped' => count($errors), 'errors' => array_slice($errors, 0, 10)]);
    }

    private function spreadsheetRows(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = array_map(fn ($cell) => $cell->getValue(), $row->getCells());
                }
                break;
            }
        } finally {
            $reader->close();
        }

        return $rows;
    }

    private function findSpreadsheetHeaders(array $rows, array $synonyms): array
    {
        foreach (array_slice($rows, 0, 30, true) as $rowIndex => $row) {
            $map = [];
            foreach ($row as $column => $value) {
                $value = $this->normalizeHeader($value);
                foreach ($synonyms as $field => $labels) {
                    foreach ($labels as $label) {
                        if ($value === $this->normalizeHeader($label) || str_contains($value, $this->normalizeHeader($label))) {
                            $map[$field] = $column;
                            break 2;
                        }
                    }
                }
            }
            if (count($map) >= 2) {
                return [$rowIndex, $map];
            }
        }

        return [null, []];
    }

    private function normalizeHeader(mixed $value): string
    {
        return str_replace(['إ', 'أ', 'آ', 'ة', 'ى', ' '], ['ا', 'ا', 'ا', 'ه', 'ي', ''], mb_strtolower(trim((string) $value)));
    }

    private function normalizeCell(mixed $value): string
    {
        $digits = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];

        return trim(preg_replace('/\s+/u', ' ', strtr((string) $value, $digits)) ?? '');
    }

    private function spreadsheetNumber(mixed $value): float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }
        $value = str_replace(['٬', ',', '٫'], ['', '', '.'], $this->normalizeCell($value));
        if (preg_match('/^\((.*)\)$/', $value, $matches)) {
            return -(float) $matches[1];
        }

        return is_numeric($value) ? (float) $value : 0.0;
    }

    private function spreadsheetDate(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $value = $this->normalizeCell($value);
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d', 'd.m.Y'] as $format) {
            $date = \DateTime::createFromFormat('!'.$format, $value);
            if ($date && $date->format($format) === $value) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    public function exportAccounts()
    {
        $accounts = TenantDatabase::table('accounts')->orderByRaw('CAST(acc_no AS UNSIGNED), acc_no')->get();
        $rows = $accounts->map(fn ($a) => [$a->acc_no, $a->name, $a->type, $a->opening_balance, $a->budget])->all();
        $rows[] = ['', 'الإجمالي', '', $accounts->sum('opening_balance'), $accounts->sum('budget')];

        return $this->downloadWorkbook('دليل الحسابات.xlsx', 'دليل الحسابات', ['رقم الحساب', 'اسم الحساب', 'النوع', 'الرصيد الافتتاحي', 'الميزانية التقديرية'], $rows);
    }

    public function exportJournal(Request $request)
    {
        $query = TenantDatabase::table('journal_entries as je');
        $this->applyJournalFilters($query, $request);
        $entries = $query->orderBy('je.entry_date')->orderBy('je.id')->get();
        $rows = [];
        $debitTotal = $creditTotal = 0.0;
        foreach ($entries as $entry) {
            $lines = TenantDatabase::table('journal_lines as jl')->join('accounts as a', 'a.id', '=', 'jl.account_id')->where('jl.entry_id', $entry->id)->orderBy('jl.id')->get();
            foreach ($lines as $line) {
                $rows[] = [$entry->movement_no, $entry->entry_date, $line->acc_no, $line->name, $entry->description, $entry->region, $entry->entry_type, $entry->status === 'posted' ? 'مرحل' : 'مسودة', $line->debit, $line->credit];
                $debitTotal += (float) $line->debit;
                $creditTotal += (float) $line->credit;
            }
        }
        $rows[] = ['', '', '', '', 'الإجمالي', '', '', '', round($debitTotal, 2), round($creditTotal, 2)];

        return $this->downloadWorkbook('دفتر اليومية.xlsx', 'دفتر اليومية', ['رقم الحركة', 'التاريخ', 'رقم الحساب', 'اسم الحساب', 'البيان', 'المنطقة', 'نوع القيد', 'الحالة', 'مدين', 'دائن'], $rows);
    }

    public function exportLedger(Request $request)
    {
        $data = $this->ledger($request)->getData(true);
        if (isset($data['error'])) {
            abort(404);
        }
        $rows = array_map(fn ($r) => [$r['date'], $r['movement_no'], $r['description'], $r['region'], $r['debit'], $r['credit'], $r['balance']], $data['rows']);
        $rows[] = ['', '', 'الإجمالي', '', $data['totals']['debit'], $data['totals']['credit'], $data['totals']['balance']];

        return $this->downloadWorkbook('الأستاذ العام.xlsx', 'الأستاذ العام', ['التاريخ', 'رقم الحركة', 'البيان', 'المنطقة', 'مدين', 'دائن', 'الرصيد'], $rows, ['الحساب: '.$data['account']['name'], 'الرصيد الافتتاحي: '.$data['opening']]);
    }

    public function exportTrialBalance(Request $request)
    {
        $data = $this->trialBalance($request)->getData(true);

        $rows = $data['rows'];
        $rows[] = ['', 'الإجمالي', $data['totals']['o_debit'], $data['totals']['o_credit'], $data['totals']['p_debit'], $data['totals']['p_credit'], $data['totals']['f_debit'], $data['totals']['f_credit']];

        return $this->downloadWorkbook('ميزان المراجعة.xlsx', 'ميزان المراجعة', ['رقم الحساب', 'اسم الحساب', 'افتتاحي مدين', 'افتتاحي دائن', 'حركة مدين', 'حركة دائن', 'رصيد مدين', 'رصيد دائن'], $rows, ['متوازن: '.($data['balanced'] ? 'نعم' : 'لا')]);
    }

    public function exportBudget(Request $request)
    {
        $data = $this->budget($request)->getData(true);
        $rows = array_map(fn ($a) => [$a['acc_no'], $a['name'], $a['type'], $a['budget'], $a['actual'], $a['variance'], $a['pct'], $a['status']], $data['entries']);
        $rows[] = ['', 'الإجمالي', '', $data['summary']['budget'], $data['summary']['actual'], $data['summary']['variance'], $data['summary']['pct'], ''];

        return $this->downloadWorkbook('الموازنة التقديرية.xlsx', 'الموازنة التقديرية', ['رقم الحساب', 'اسم الحساب', 'النوع', 'الميزانية', 'المنفذ', 'الفرق', 'النسبة %', 'الحالة'], $rows);
    }

    public function exportIncomeStatement(Request $request)
    {
        $data = $this->incomeStatement($request)->getData(true);
        $rows = [['', 'أولاً: الإيرادات', ''], ...array_map(fn ($r) => [$r['acc_no'], $r['name'], $r['amount']], $data['revenues']), ['', 'إجمالي الإيرادات', $data['revenues_total']], ['', 'ثانياً: المصروفات', ''], ...array_map(fn ($r) => [$r['acc_no'], $r['name'], $r['amount']], $data['expenses']), ['', 'إجمالي المصروفات', $data['expenses_total']], ['', 'صافي الدخل / (الخسارة)', $data['net']]];

        return $this->downloadWorkbook('قائمة الدخل.xlsx', 'قائمة الدخل', ['رقم الحساب', 'البيان', 'المبلغ'], $rows);
    }

    public function exportBalanceSheet(Request $request)
    {
        $data = $this->balanceSheet($request)->getData(true);
        $rows = [['', 'أولاً: الموجودات (الأصول)', ''], ...array_map(fn ($r) => [$r['acc_no'], $r['name'], $r['amount']], $data['assets']), ['', 'إجمالي الموجودات', $data['assets_total']], ['', 'ثانياً: الالتزامات وحقوق الملكية', ''], ...array_map(fn ($r) => [$r['acc_no'], $r['name'], $r['amount']], $data['liabilities_equity']), ['', 'إجمالي الالتزامات وحقوق الملكية', $data['total_with_income']]];

        return $this->downloadWorkbook('المركز المالي.xlsx', 'المركز المالي', ['رقم الحساب', 'البيان', 'المبلغ'], $rows);
    }

    public function exportCashFlow(Request $request)
    {
        $data = $this->cashFlow($request)->getData(true);
        $rows = array_map(fn ($r) => [$r['acc_no'], $r['name'], $r['opening'], $r['inflow'], $r['outflow'], $r['closing']], $data['rows']);
        $rows[] = ['', 'الإجمالي', $data['totals']['opening'], $data['totals']['inflow'], $data['totals']['outflow'], $data['totals']['closing']];

        return $this->downloadWorkbook('التدفقات النقدية.xlsx', 'التدفقات النقدية', ['رقم الحساب', 'الحساب', 'رصيد افتتاحي', 'تدفقات داخلة', 'تدفقات خارجة', 'رصيد نهائي'], $rows);
    }

    public function accountsTemplate()
    {
        return $this->downloadWorkbook('قالب دليل حسابات.xlsx', 'دليل حسابات', ['اسم الحساب', 'رقم الحساب'], []);
    }

    public function journalTemplate()
    {
        return $this->downloadWorkbook('قالب دفتر اليومية.xlsx', 'دفتر اليومية', ['رقم الحركة', 'التاريخ', 'مدين', 'دائن', 'اسم الحساب', 'رقم الحساب', 'البيان', 'المنطقة'], []);
    }

    private function downloadWorkbook(string $filename, string $sheetName, array $headers, array $rows, array $subtitles = [])
    {
        $path = tempnam(storage_path('app'), 'xlsx_');
        if ($path === false) {
            throw new \RuntimeException('تعذر إنشاء ملف التصدير المؤقت');
        }
        $writer = new Writer;
        $writer->openToFile($path);
        $sheet = $writer->getCurrentSheet();
        $sheet->setName(mb_substr($sheetName, 0, 31));
        $writer->addRow(Row::fromValues([$this->setting('company_name', 'النظام المحاسبي المتكامل')]));
        $from = $this->setting('period_from');
        $to = $this->setting('period_to');
        if ($from || $to) {
            $writer->addRow(Row::fromValues(['الفترة من '.$from.' إلى '.$to]));
        }
        foreach ($subtitles as $subtitle) {
            $writer->addRow(Row::fromValues([$subtitle]));
        }
        $writer->addRow(Row::fromValues($headers, (new Style)->setFontBold()));
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues(array_values($row)));
        }
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues(['التوقيع: محاسب / '.Auth::user()->name]));
        foreach (json_decode($this->setting('signatures', '[]'), true) ?: [] as $signature) {
            $writer->addRow(Row::fromValues(['التوقيع: '.$signature['name'], $signature['title']]));
        }
        $writer->close();

        return response()->download($path, $filename)->deleteFileAfterSend(true);
    }

    public function createBackup(): JsonResponse
    {
        $this->tenantBackupDirectory();
        $name = 'manual-'.now()->format('Y-m-d_His').'.json';
        $this->storeBackup($name);
        $this->audit(Auth::user()->name, 'نسخة احتياطية يدوية', $name);

        return response()->json(['ok' => true, 'name' => $name]);
    }

    public function backups(): JsonResponse
    {
        $directory = $this->tenantBackupDirectory();
        $files = collect(Storage::disk('local')->files($directory))
            ->filter(fn ($file) => preg_match('/^(manual|auto)-[A-Za-z0-9_.-]+\.json$/', basename($file)))
            ->map(fn ($file) => [
                'name' => basename($file),
                'size' => Storage::disk('local')->size($file),
                'modified' => date('Y-m-d H:i:s', Storage::disk('local')->lastModified($file)),
            ])->sortByDesc('modified')->values();

        return response()->json(['backups' => $files]);
    }

    public function downloadBackup(string $name)
    {
        $path = $this->backupStoragePath($name);
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, $name);
    }

    public function restoreBackup(string $name): JsonResponse
    {
        $path = $this->backupStoragePath($name);
        abort_unless(Storage::disk('local')->exists($path), 404);
        $snapshot = $this->decodeBackupSnapshot(Storage::disk('local')->get($path));
        $this->validateSnapshotForRestore($snapshot);
        $this->storeBackup('auto-'.now()->format('Y-m-d_His').'.json');
        $this->restoreSnapshot($snapshot);
        $this->audit(Auth::user()->name, 'استعادة نسخة احتياطية', $name);

        return response()->json(['ok' => true, 'message' => 'تمت الاستعادة بنجاح']);
    }

    public function restoreUploadedBackup(Request $request): JsonResponse
    {
        $this->tenantBackupDirectory();
        $request->validate(['file' => ['required', 'file', 'mimes:json,txt', 'max:51200']]);
        $contents = file_get_contents($request->file('file')->getRealPath());
        $snapshot = $this->decodeBackupSnapshot($contents);
        $this->validateSnapshotForRestore($snapshot);
        $this->storeBackup('auto-'.now()->format('Y-m-d_His').'.json');
        $this->restoreSnapshot($snapshot);
        $this->audit(Auth::user()->name, 'استعادة نسخة من ملف مرفوع', $request->file('file')->getClientOriginalName());

        return response()->json(['ok' => true, 'message' => 'تمت الاستعادة بنجاح']);
    }

    private function backupStoragePath(string $name): string
    {
        abort_unless(preg_match('/^(manual|auto)-[A-Za-z0-9_.-]+\.json$/', $name), 400);

        return $this->tenantBackupDirectory().'/'.$name;
    }

    private function tenantBackupDirectory(): string
    {
        $tenantId = TenantContext::id();
        abort_unless(TenantContext::isInitialized() && $tenantId !== null, 403, 'تعذر تحديد الشركة الحالية');

        return 'backups/tenants/'.$tenantId;
    }

    private function storeBackup(string $name): void
    {
        $directory = $this->tenantBackupDirectory();
        $hasInventoryItemsTable = Schema::hasTable('inventory_items');
        $hasInventoryMovementsTable = Schema::hasTable('inventory_movements');
        if ($hasInventoryItemsTable !== $hasInventoryMovementsTable) {
            throw new \RuntimeException('Inventory backup schema is incomplete.');
        }
        $inventorySchemaReady = $hasInventoryItemsTable && $hasInventoryMovementsTable;
        $snapshot = [
            'format' => $inventorySchemaReady
                ? self::BACKUP_FORMAT_V3
                : ($this->operationCostBackupSchemaReady()
                    ? self::BACKUP_FORMAT_V2
                    : self::BACKUP_FORMAT_V1),
            'created_at' => now()->toIso8601String(),
            'tables' => [],
        ];
        foreach (self::BACKUP_TABLES as $table) {
            if (in_array($table, [
                'company_collection_deposits',
                'suppliers',
                'supplier_transactions',
                'inventory_items',
                'inventory_movements',
            ], true)
                && ! Schema::hasTable($table)) {
                $snapshot['tables'][$table] = [];

                continue;
            }
            $snapshot['tables'][$table] = TenantDatabase::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }
        if (in_array($snapshot['format'], [self::BACKUP_FORMAT_V2, self::BACKUP_FORMAT_V3], true)
            && Schema::hasTable('operations')
            && Schema::hasColumn('operations', 'accounting_entry_id')) {
            $snapshot['operation_links'] = TenantDatabase::table('operations')
                ->whereNotNull('accounting_entry_id')
                ->get(['id', 'tenant_id', 'accounting_entry_id'])
                ->map(fn ($operation): array => [
                    'id' => (int) $operation->id,
                    'tenant_id' => (int) $operation->tenant_id,
                    'accounting_entry_id' => (int) $operation->accounting_entry_id,
                ])
                ->all();
        } elseif ($snapshot['format'] === self::BACKUP_FORMAT_V3) {
            $snapshot['operation_links'] = [];
        }
        Storage::disk('local')->put($directory.'/'.$name, json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $files = collect(Storage::disk('local')->files($directory))
            ->filter(fn ($file) => preg_match('/^(manual|auto)-[A-Za-z0-9_.-]+\.json$/', basename($file)))
            ->sortByDesc(fn ($file) => Storage::disk('local')->lastModified($file))
            ->values();
        foreach ($files->slice(24) as $oldFile) {
            Storage::disk('local')->delete($oldFile);
        }
    }

    private function assertSupplierBackupCompatible(array $tables, string $format): void
    {
        $tenantId = TenantContext::id();
        if (! Schema::hasTable('supplier_transactions')) {
            $hasCurrentSupplierLinks = Schema::hasTable('suppliers')
                && Schema::hasColumn('suppliers', 'account_id')
                && TenantDatabase::table('suppliers')->whereNotNull('account_id')->exists();
            $hasSnapshotSupplierLinks = collect($tables['suppliers'])
                ->contains(fn (array $supplier): bool => ! empty($supplier['account_id']));
            if ($tables['supplier_transactions'] !== [] || $tables['suppliers'] !== []
                && ! Schema::hasTable('suppliers') || $hasCurrentSupplierLinks || $hasSnapshotSupplierLinks) {
                throw ValidationException::withMessages(['file' => 'نسخة الموردين تتطلب ترحيلات محاسبة الموردين.']);
            }

            return;
        }
        foreach (['accounts', 'suppliers', 'supplier_transactions', 'journal_entries', 'journal_lines'] as $table) {
            $ids = collect($tables[$table])->pluck('id');
            if ($ids->count() !== $ids->unique()->count()) {
                throw ValidationException::withMessages([
                    'file' => "تحتوي النسخة على معرفات مكررة في جدول {$table}.",
                ]);
            }
        }
        $accountRows = collect($tables['accounts'])->keyBy(fn (array $row): int => (int) $row['id']);
        $supplierRows = collect($tables['suppliers'])->keyBy(fn (array $row): int => (int) $row['id']);
        $transactionRows = collect($tables['supplier_transactions'])->keyBy(fn (array $row): int => (int) $row['id']);
        $entryRows = collect($tables['journal_entries'])->keyBy(fn (array $row): int => (int) $row['id']);
        $linesByEntry = collect($tables['journal_lines'])->groupBy(fn (array $row): int => (int) $row['entry_id']);
        $linkedAccountIds = [];
        $requestKeys = [];
        $journalEntryIds = [];
        $reversedTransactionIds = [];
        $operationAssignmentIds = [];
        $postingRowsBySupplier = [];
        $openingSuppliers = [];
        $referenceKeys = [];
        $hasLinkedSuppliers = $supplierRows->contains(fn (array $supplier): bool => ! empty($supplier['account_id']));
        if ($hasLinkedSuppliers || $transactionRows->isNotEmpty()) {
            $parents = $accountRows->filter(fn (array $account): bool => (string) ($account['acc_no'] ?? '') === '2101'
            );
            $payablesParent = $parents->count() === 1 ? $parents->first() : null;
            $hasConflictingParentMarker = $accountRows->contains(fn (array $account): bool => (bool) ($account['is_supplier_payables_parent'] ?? false)
                && (! $payablesParent || (int) $account['id'] !== (int) $payablesParent['id'])
            );
            if (! $payablesParent
                || (string) ($payablesParent['name'] ?? '') !== 'الموردون (الدائنون)'
                || (string) ($payablesParent['type'] ?? '') !== 'خصوم'
                || ! (bool) ($payablesParent['is_active'] ?? false)
                || ! empty($payablesParent['parent_account_id'])
                || $hasConflictingParentMarker) {
                throw ValidationException::withMessages([
                    'file' => 'تتطلب استعادة محاسبة الموردين حساب 2101 النشط «الموردون (الدائنون)» كحساب أب وحيد.',
                ]);
            }
            $payablesParentId = (int) $payablesParent['id'];
        } else {
            $payablesParentId = null;
        }

        foreach ($accountRows as $account) {
            if ((int) ($account['tenant_id'] ?? 0) !== $tenantId) {
                throw ValidationException::withMessages(['file' => 'تحتوي النسخة على حساب لا يتبع الشركة الحالية.']);
            }
            if (! empty($account['parent_account_id'])) {
                $parent = $accountRows->get((int) $account['parent_account_id']);
                if (! $parent || (int) ($parent['tenant_id'] ?? 0) !== $tenantId) {
                    throw ValidationException::withMessages(['file' => 'تحتوي النسخة على ارتباط حساب أب خارج الشركة الحالية.']);
                }
            }
        }

        foreach ($supplierRows as $supplier) {
            if ((int) ($supplier['tenant_id'] ?? 0) !== $tenantId) {
                throw ValidationException::withMessages(['file' => 'تحتوي النسخة على مورد لا يتبع الشركة الحالية.']);
            }
            $accountId = (int) ($supplier['account_id'] ?? 0);
            if ($accountId === 0) {
                continue;
            }
            $account = $accountRows->get($accountId);
            if (! $account
                || (int) ($account['tenant_id'] ?? 0) !== $tenantId
                || ($account['type'] ?? null) !== 'خصوم'
                || ! (bool) ($account['is_supplier_account'] ?? false)
                || isset($linkedAccountIds[$accountId])) {
                throw ValidationException::withMessages(['file' => 'رابط حساب المورد في النسخة غير صالح أو مكرر.']);
            }
            $parent = $accountRows->get((int) ($account['parent_account_id'] ?? 0));
            if (! $parent || (int) $parent['id'] !== $payablesParentId) {
                throw ValidationException::withMessages(['file' => 'حساب المورد في النسخة لا يتبع حساب ذمم الموردين.']);
            }
            $linkedAccountIds[$accountId] = (int) $supplier['id'];
        }

        $currentSuppliers = TenantDatabase::table('suppliers')->get(['id', ...(Schema::hasColumn('suppliers', 'account_id') ? ['account_id'] : [])]);
        foreach ($currentSuppliers as $currentSupplier) {
            $snapshotSupplier = $supplierRows->get((int) $currentSupplier->id);
            if (! $snapshotSupplier && ! empty($currentSupplier->account_id)) {
                throw ValidationException::withMessages([
                    'file' => 'لا يمكن استعادة النسخة لأنها لا تحتوي موردًا مرتبطًا بحساب مالي حالي.',
                ]);
            }
            if ($snapshotSupplier && ! empty($currentSupplier->account_id)
                && (int) $currentSupplier->account_id !== (int) ($snapshotSupplier['account_id'] ?? 0)) {
                throw ValidationException::withMessages([
                    'file' => 'لا يمكن تغيير ربط حساب مورد قائم باستعادة نسخة قديمة.',
                ]);
            }
        }

        $currentTransactions = TenantDatabase::table('supplier_transactions')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
        $supplierTransactionColumns = Schema::getColumnListing('supplier_transactions');
        foreach ($currentTransactions as $currentTransaction) {
            $backupTransaction = $transactionRows->get((int) $currentTransaction->id);
            if (! $backupTransaction
                || ! $this->backupRowMatchesDatabaseRow(
                    $backupTransaction,
                    $currentTransaction,
                    $supplierTransactionColumns,
                )) {
                throw ValidationException::withMessages([
                    'file' => 'لا يمكن استعادة نسخة تحذف أو تغيّر حركة مورد مالية موجودة.',
                ]);
            }
        }

        $egpId = (int) DB::table('currencies')->where('code', 'EGP')->value('id');
        $activeRegions = collect($tables['regions'])
            ->filter(fn (array $region): bool => (int) ($region['tenant_id'] ?? 0) === $tenantId
                && (bool) ($region['is_active'] ?? false))
            ->pluck('name')
            ->all();
        foreach ($transactionRows as $transaction) {
            $supplier = $supplierRows->get((int) $transaction['supplier_id']);
            $entry = $entryRows->get((int) $transaction['journal_entry_id']);
            $lines = $linesByEntry->get((int) $transaction['journal_entry_id'], collect());
            if (! $supplier
                || ! $entry
                || (int) ($transaction['tenant_id'] ?? 0) !== $tenantId
                || (int) ($transaction['currency_id'] ?? 0) !== $egpId
                || (int) ($entry['tenant_id'] ?? 0) !== $tenantId
                || ($entry['status'] ?? null) !== 'posted'
                || ! in_array((string) ($entry['region'] ?? ''), $activeRegions, true)
                || $lines->count() !== 2
                || $lines->pluck('account_id')->unique()->count() !== 2) {
                throw ValidationException::withMessages(['file' => 'تحتوي النسخة على حركة مورد أو قيد غير مكتمل.']);
            }
            $supplierAccountId = (int) ($supplier['account_id'] ?? 0);
            $supplierAccount = $accountRows->get($supplierAccountId);
            if (! $supplierAccount || ! (bool) ($supplierAccount['is_active'] ?? false)) {
                throw ValidationException::withMessages(['file' => 'حساب المورد في النسخة غير نشط أو غير موجود.']);
            }
            $supplierLine = $lines->first(fn (array $line): bool => (int) $line['account_id'] === $supplierAccountId);
            $counterpartLine = $lines->first(fn (array $line): bool => (int) $line['account_id'] === (int) $transaction['counterpart_account_id']);
            $debit = round($lines->sum(fn (array $line): float => (float) $line['debit']), 2);
            $credit = round($lines->sum(fn (array $line): float => (float) $line['credit']), 2);
            $invalidLine = $lines->contains(fn (array $line): bool => (float) $line['debit'] < 0
                || (float) $line['credit'] < 0
                || ((float) $line['debit'] > 0 && (float) $line['credit'] > 0)
                || ((float) $line['debit'] === 0.0 && (float) $line['credit'] === 0.0)
            );
            $supplierSideIsValid = match ($transaction['transaction_type']) {
                'liability', 'opening' => (float) ($supplierLine['debit'] ?? 0) === 0.0 && (float) ($supplierLine['credit'] ?? 0) > 0,
                'payment' => (float) ($supplierLine['debit'] ?? 0) > 0 && (float) ($supplierLine['credit'] ?? 0) === 0.0,
                'adjustment', 'reversal' => $supplierLine !== null,
                default => false,
            };
            if (! $supplierLine || ! $counterpartLine || $invalidLine || ! $supplierSideIsValid
                || $debit <= 0 || abs($debit - $credit) > 0.004) {
                throw ValidationException::withMessages(['file' => 'قيد مورد في النسخة غير متوازن أو لا يطابق حساب المورد.']);
            }
            if ($transaction['transaction_type'] === 'opening') {
                if ((int) ($transaction['opening_supplier_id'] ?? 0) !== (int) $supplier['id']
                    || isset($openingSuppliers[(int) $supplier['id']])) {
                    throw ValidationException::withMessages([
                        'file' => 'الرصيد الافتتاحي في النسخة مكرر أو لا يطابق المورد.',
                    ]);
                }
                $openingSuppliers[(int) $supplier['id']] = true;
            } elseif (! empty($transaction['opening_supplier_id'])) {
                throw ValidationException::withMessages([
                    'file' => 'تم ربط حركة غير افتتاحية برصيد افتتاحي غير صالح.',
                ]);
            }
            $reference = $transaction['reference_number'] ?? null;
            if ($reference !== null) {
                $referenceKey = implode('|', [
                    (int) $supplier['id'],
                    (string) $transaction['transaction_type'],
                    (string) $reference,
                ]);
                if (isset($referenceKeys[$referenceKey])) {
                    throw ValidationException::withMessages([
                        'file' => 'تحتوي النسخة على رقم مرجع مكرر لحركة مورد.',
                    ]);
                }
                $referenceKeys[$referenceKey] = true;
            }
            foreach ($lines as $line) {
                if (! $accountRows->has((int) $line['account_id'])
                    || (int) ($line['tenant_id'] ?? 0) !== $tenantId) {
                    throw ValidationException::withMessages(['file' => 'قيد مورد في النسخة يشير إلى حساب غير موجود.']);
                }
            }
            $counterpartAccount = $accountRows->get((int) $transaction['counterpart_account_id']);
            $eligibilityType = (string) $transaction['transaction_type'];
            if ($eligibilityType === 'reversal') {
                $original = $transactionRows->get((int) ($transaction['reversal_of_id'] ?? 0));
                $eligibilityType = (string) ($original['transaction_type'] ?? '');
                if ($eligibilityType === 'adjustment') {
                    $originalSupplierAccountId = (int) ($supplierRows->get((int) ($original['supplier_id'] ?? 0))['account_id'] ?? 0);
                    $originalSupplierLine = $linesByEntry
                        ->get((int) ($original['journal_entry_id'] ?? 0), collect())
                        ->first(fn (array $line): bool => (int) $line['account_id'] === $originalSupplierAccountId);
                    $eligibilityType = (float) ($originalSupplierLine['debit'] ?? 0) > 0
                        ? 'adjustment_decrease'
                        : 'adjustment_increase';
                }
            } elseif ($eligibilityType === 'adjustment') {
                $eligibilityType = (float) ($supplierLine['debit'] ?? 0) > 0
                    ? 'adjustment_decrease'
                    : 'adjustment_increase';
            }
            if (! $counterpartAccount
                || ! $this->backupCounterpartIsEligible($counterpartAccount, $eligibilityType)) {
                throw ValidationException::withMessages([
                    'file' => 'الحساب المقابل لحركة المورد في النسخة غير نشط أو غير مؤهل لنوع الحركة.',
                ]);
            }
            $requestKey = (string) ($transaction['request_key'] ?? '');
            $entryId = (int) $transaction['journal_entry_id'];
            if ($requestKey === '' || isset($requestKeys[$requestKey]) || isset($journalEntryIds[$entryId])) {
                throw ValidationException::withMessages([
                    'file' => 'تحتوي النسخة على مفتاح طلب أو قيد مكرر لحركة مورد.',
                ]);
            }
            $requestKeys[$requestKey] = true;
            $journalEntryIds[$entryId] = true;
            $postingRowsBySupplier[(int) $supplier['id']][] = [
                'entry_id' => $entryId,
                'type' => (string) $transaction['transaction_type'],
                'debit_cents' => $this->backupAmountToCents($supplierLine['debit']),
                'credit_cents' => $this->backupAmountToCents($supplierLine['credit']),
            ];

            if (! empty($transaction['reversal_of_id'])) {
                $original = $transactionRows->get((int) $transaction['reversal_of_id']);
                $originalLines = $original
                    ? $linesByEntry->get((int) $original['journal_entry_id'], collect())
                        ->map(fn (array $line): array => [
                            (int) $line['account_id'],
                            number_format((float) $line['credit'], 2, '.', ''),
                            number_format((float) $line['debit'], 2, '.', ''),
                        ])
                        ->sortBy(fn (array $line): string => implode('|', $line))
                        ->values()->all()
                    : [];
                $reversalLines = $lines->map(fn (array $line): array => [
                    (int) $line['account_id'],
                    number_format((float) $line['debit'], 2, '.', ''),
                    number_format((float) $line['credit'], 2, '.', ''),
                ])->sortBy(fn (array $line): string => implode('|', $line))->values()->all();
                if (! $original
                    || (int) $original['supplier_id'] !== (int) $transaction['supplier_id']
                    || $transaction['transaction_type'] !== 'reversal'
                || isset($reversedTransactionIds[(int) $transaction['reversal_of_id']])
                    || $originalLines !== $reversalLines) {
                    throw ValidationException::withMessages(['file' => 'مرجع عكس قيد المورد في النسخة غير صالح.']);
                }
                $reversedTransactionIds[(int) $transaction['reversal_of_id']] = true;
            } elseif ($transaction['transaction_type'] === 'reversal') {
                throw ValidationException::withMessages(['file' => 'قيد العكس في النسخة لا يحتوي مرجع الحركة الأصلية.']);
            }

            $this->assertBackupOperationCostTransaction(
                $transaction,
                $supplier,
                $entry,
                $counterpartAccount,
                $lines,
                $entryRows,
                $linesByEntry,
                $accountRows,
                $format,
                $tenantId,
                $operationAssignmentIds,
            );
        }
        foreach ($postingRowsBySupplier as $supplierTransactions) {
            usort($supplierTransactions, fn (array $left, array $right): int => $left['entry_id'] <=> $right['entry_id']);
            $payableCents = 0;
            $hasPriorActivity = false;
            foreach ($supplierTransactions as $supplierTransaction) {
                $type = $supplierTransaction['type'];
                if ($type === 'opening' && $hasPriorActivity) {
                    throw ValidationException::withMessages([
                        'file' => 'يجب أن يسبق الرصيد الافتتاحي جميع الحركات المالية للمورد.',
                    ]);
                }
                if (in_array($type, ['payment', 'adjustment'], true)
                    && $supplierTransaction['debit_cents'] > $payableCents) {
                    throw ValidationException::withMessages([
                        'file' => 'تحتوي النسخة على سداد أو تخفيض يتجاوز الرصيد المستحق المتاح.',
                    ]);
                }
                $payableCents += $supplierTransaction['credit_cents'] - $supplierTransaction['debit_cents'];
                $hasPriorActivity = true;
            }
        }

        $currentEntryIds = $currentTransactions->pluck('journal_entry_id')->map(fn ($id): int => (int) $id)->unique()->values();
        if ($currentEntryIds->isNotEmpty()) {
            $backupEntryIds = $currentEntryIds->all();
            $currentEntries = TenantDatabase::table('journal_entries')
                ->whereIn('id', $backupEntryIds)
                ->get()
                ->keyBy('id');
            $currentLines = TenantDatabase::table('journal_lines')
                ->whereIn('entry_id', $backupEntryIds)
                ->get()
                ->groupBy('entry_id');
            $journalEntryColumns = Schema::getColumnListing('journal_entries');
            $journalLineColumns = Schema::getColumnListing('journal_lines');
            foreach ($currentEntryIds as $entryId) {
                $liveEntry = $currentEntries->get($entryId);
                $backupEntry = $entryRows->get($entryId);
                $liveLines = $currentLines->get($entryId, collect())->keyBy('id');
                $backupLines = $linesByEntry->get($entryId, collect())->keyBy('id');
                if (! $liveEntry || ! $backupEntry
                    || ! $this->backupRowMatchesDatabaseRow($backupEntry, $liveEntry, $journalEntryColumns)
                    || $liveLines->keys()->sort()->values()->all() !== $backupLines->keys()->sort()->values()->all()) {
                    throw ValidationException::withMessages([
                        'file' => 'لا يمكن استعادة نسخة تغيّر القيد أو أسطره المرتبطة بحركة مورد حالية.',
                    ]);
                }
                foreach ($liveLines as $lineId => $liveLine) {
                    $backupLine = $backupLines->get($lineId);
                    if (! $backupLine
                        || ! $this->backupRowMatchesDatabaseRow($backupLine, $liveLine, $journalLineColumns)) {
                        throw ValidationException::withMessages([
                            'file' => 'لا يمكن استعادة نسخة تغيّر القيد أو أسطره المرتبطة بحركة مورد حالية.',
                        ]);
                    }
                }
            }
        }
    }

    private function backupRowMatchesDatabaseRow(array $backupRow, object $liveRow, array $columns): bool
    {
        foreach ($columns as $column) {
            $backupValue = $backupRow[$column] ?? null;
            $liveValue = $liveRow->{$column} ?? null;
            if ($backupValue === null || $liveValue === null) {
                if ($backupValue !== $liveValue) {
                    return false;
                }

                continue;
            }
            if (is_numeric($backupValue) && is_numeric($liveValue)) {
                if ((float) $backupValue !== (float) $liveValue) {
                    return false;
                }

                continue;
            }
            if ((string) $backupValue !== (string) $liveValue) {
                return false;
            }
        }

        return true;
    }

    private function operationCostTransactionColumns(): array
    {
        return [
            'source_operation_id',
            'source_assignment_id',
            'operation_journal_entry_id',
            'operation_reference',
            'supplier_name_snapshot',
            'resource_type',
            'resource_id',
            'resource_name_snapshot',
            'resource_code_snapshot',
            'resource_ownership_snapshot',
            'cost_mode',
            'participant_count',
            'unit_cost',
            'total_cost',
            'expense_account_id',
        ];
    }

    private function operationCostBackupSchemaReady(): bool
    {
        if (! Schema::hasTable('supplier_transactions')
            || ! Schema::hasTable('operations')
            || ! Schema::hasTable('operation_assignments')
            || ! Schema::hasTable('boats')
            || ! Schema::hasTable('vehicles')) {
            return false;
        }

        foreach ($this->operationCostTransactionColumns() as $column) {
            if (! Schema::hasColumn('supplier_transactions', $column)) {
                return false;
            }
        }

        return Schema::hasColumn('operations', 'accounting_entry_id');
    }

    private function snapshotContainsOperationCostData(array $transactions): bool
    {
        $columns = $this->operationCostTransactionColumns();

        return collect($transactions)->contains(function (array $transaction) use ($columns): bool {
            foreach ($columns as $column) {
                if (array_key_exists($column, $transaction) && $transaction[$column] !== null && $transaction[$column] !== '') {
                    return true;
                }
            }

            return false;
        });
    }

    private function backupCounterpartIsEligible(array $account, string $transactionType): bool
    {
        if (! (bool) ($account['is_active'] ?? false)
            || (bool) ($account['is_supplier_account'] ?? false)
            || (bool) ($account['is_supplier_payables_parent'] ?? false)) {
            return false;
        }

        $accountNumber = (string) ($account['acc_no'] ?? '');
        if ($accountNumber === '1201'
            || str_starts_with($accountNumber, 'COM-')
            || str_starts_with($accountNumber, 'EMP-')) {
            return false;
        }

        return match ($transactionType) {
            'liability' => in_array($account['type'] ?? null, ['أصول', 'مصروفات'], true),
            'opening' => ($account['type'] ?? null) === 'حقوق ملكية',
            'payment' => ($account['type'] ?? null) === 'أصول' && (bool) ($account['is_cashbox'] ?? false),
            'adjustment_increase' => in_array($account['type'] ?? null, ['أصول', 'مصروفات'], true),
            'adjustment_decrease' => in_array($account['type'] ?? null, ['أصول', 'مصروفات', 'إيرادات'], true),
            default => false,
        };
    }

    private function assertBackupOperationCostTransaction(
        array $transaction,
        array $supplier,
        array $supplierEntry,
        array $counterpartAccount,
        $supplierLines,
        $entryRows,
        $linesByEntry,
        $accountRows,
        string $format,
        int $tenantId,
        array &$operationAssignmentIds,
    ): void {
        $columns = $this->operationCostTransactionColumns();
        $hasOperationData = false;
        foreach ($columns as $column) {
            $hasOperationData = $hasOperationData
                || (array_key_exists($column, $transaction)
                    && $transaction[$column] !== null
                    && $transaction[$column] !== '');
        }
        if (! $hasOperationData) {
            return;
        }
        if (! in_array($format, [self::BACKUP_FORMAT_V2, self::BACKUP_FORMAT_V3], true)
            || ! $this->operationCostBackupSchemaReady()) {
            throw ValidationException::withMessages([
                'file' => 'لا يمكن استعادة تكلفة عملية دون نسخة محاسبية متوافقة ومخطط البيانات الكامل.',
            ]);
        }
        foreach (array_diff($columns, ['resource_code_snapshot']) as $column) {
            if (! array_key_exists($column, $transaction) || $transaction[$column] === null || $transaction[$column] === '') {
                throw ValidationException::withMessages([
                    'file' => 'تحتوي النسخة على لقطة تكلفة عملية ناقصة.',
                ]);
            }
        }

        $operationId = filter_var($transaction['source_operation_id'], FILTER_VALIDATE_INT);
        $assignmentId = filter_var($transaction['source_assignment_id'], FILTER_VALIDATE_INT);
        $operationEntryId = filter_var($transaction['operation_journal_entry_id'], FILTER_VALIDATE_INT);
        $resourceId = filter_var($transaction['resource_id'], FILTER_VALIDATE_INT);
        $participantCount = filter_var($transaction['participant_count'], FILTER_VALIDATE_INT);
        $unitCents = $this->backupAmountToCents($transaction['unit_cost']);
        $totalCents = $this->backupAmountToCents($transaction['total_cost']);
        $costMode = (string) $transaction['cost_mode'];
        $resourceType = (string) $transaction['resource_type'];
        $expenseAccountId = (int) $transaction['expense_account_id'];
        $supplierLine = $supplierLines->first(
            fn (array $line): bool => (int) $line['account_id'] === (int) ($supplier['account_id'] ?? 0)
        );
        $counterpartLine = $supplierLines->first(
            fn (array $line): bool => (int) $line['account_id'] === $expenseAccountId
        );
        $lineAmountCents = $counterpartLine
            ? $this->backupAmountToCents($counterpartLine['debit'] ?? 0)
                + $this->backupAmountToCents($counterpartLine['credit'] ?? 0)
            : 0;
        $expectedTotalCents = $costMode === 'fixed'
            ? $unitCents
            : ($costMode === 'per_participant' && $participantCount !== false
                ? $unitCents * $participantCount
                : -1);

        if ($transaction['transaction_type'] !== 'liability'
            || ! empty($transaction['reversal_of_id'])
            || $operationId === false || $operationId < 1
            || $assignmentId === false || $assignmentId < 1
            || $operationEntryId === false || $operationEntryId < 1
            || $resourceId === false || $resourceId < 1
            || $participantCount === false || $participantCount < 0
            || $unitCents <= 0 || $totalCents <= 0
            || $expectedTotalCents !== $totalCents
            || $lineAmountCents !== $totalCents
            || ! $supplierLine
            || (int) ($transaction['counterpart_account_id'] ?? 0) !== $expenseAccountId
            || (int) ($counterpartAccount['id'] ?? 0) !== $expenseAccountId
            || ($counterpartAccount['type'] ?? null) !== 'مصروفات'
            || (bool) ($counterpartAccount['is_cashbox'] ?? false)
            || ! in_array($resourceType, ['boat', 'vehicle'], true)
            || (string) $transaction['resource_ownership_snapshot'] !== 'external'
            || trim((string) $transaction['supplier_name_snapshot']) === ''
            || trim((string) $transaction['resource_name_snapshot']) === ''
            || (string) $transaction['operation_reference'] !== 'OPS-'.$operationId
            || ($costMode === 'per_participant' && $participantCount < 1)
            || ! in_array($costMode, ['fixed', 'per_participant'], true)) {
            throw ValidationException::withMessages([
                'file' => 'قيم أو حسابات لقطة تكلفة العملية في النسخة غير متوافقة.',
            ]);
        }
        if (isset($operationAssignmentIds[$assignmentId])) {
            throw ValidationException::withMessages([
                'file' => 'تحتوي النسخة على أكثر من حركة تكلفة للتكليف نفسه.',
            ]);
        }
        $operationAssignmentIds[$assignmentId] = true;

        $operation = DB::table('operations')
            ->where('tenant_id', $tenantId)
            ->where('id', $operationId)
            ->first(['id', 'tenant_id', 'accounting_entry_id']);
        $assignment = DB::table('operation_assignments')
            ->where('tenant_id', $tenantId)
            ->where('id', $assignmentId)
            ->first(['id', 'tenant_id', 'operation_id', 'type', 'resource_id']);
        $resourceTable = $resourceType === 'boat' ? 'boats' : 'vehicles';
        $resource = DB::table($resourceTable)
            ->where('tenant_id', $tenantId)
            ->where('id', $resourceId)
            ->first(['id', 'tenant_id']);
        $operationEntry = DB::table('journal_entries')
            ->where('tenant_id', $tenantId)
            ->where('id', $operationEntryId)
            ->first(['id', 'tenant_id', 'movement_no', 'entry_date', 'description', 'region', 'status', 'entry_type']);
        $snapshotOperationEntry = $entryRows->get($operationEntryId);
        $snapshotOperationLines = $linesByEntry->get($operationEntryId, collect());
        $operationDebit = round($snapshotOperationLines->sum(fn (array $line): float => (float) $line['debit']), 2);
        $operationCredit = round($snapshotOperationLines->sum(fn (array $line): float => (float) $line['credit']), 2);
        $invalidOperationLine = $snapshotOperationLines->contains(fn (array $line): bool => (int) ($line['tenant_id'] ?? 0) !== $tenantId
            || ! $accountRows->has((int) $line['account_id'])
            || (float) $line['debit'] < 0
            || (float) $line['credit'] < 0
            || ((float) $line['debit'] > 0 && (float) $line['credit'] > 0)
            || ((float) $line['debit'] === 0.0 && (float) $line['credit'] === 0.0)
        );
        $currentOperationLines = DB::table('journal_lines')
            ->where('tenant_id', $tenantId)
            ->where('entry_id', $operationEntryId)
            ->get(['account_id', 'debit', 'credit'])
            ->map(fn ($line): array => [
                (int) $line->account_id,
                number_format((float) $line->debit, 2, '.', ''),
                number_format((float) $line->credit, 2, '.', ''),
            ])
            ->sortBy(fn (array $line): string => implode('|', $line))
            ->values()
            ->all();
        $backupOperationLines = $snapshotOperationLines
            ->map(fn (array $line): array => [
                (int) $line['account_id'],
                number_format((float) $line['debit'], 2, '.', ''),
                number_format((float) $line['credit'], 2, '.', ''),
            ])
            ->sortBy(fn (array $line): string => implode('|', $line))
            ->values()
            ->all();
        if (! $operation || ! $assignment || ! $resource || ! $operationEntry
            || (int) $operation->accounting_entry_id !== $operationEntryId
            || (int) $assignment->operation_id !== $operationId
            || (string) $assignment->type !== $resourceType
            || (int) $assignment->resource_id !== $resourceId
            || $operationEntry->movement_no !== 'OPS-'.$operationId
            || $operationEntry->status !== 'posted'
            || ! $snapshotOperationEntry
            || (int) ($snapshotOperationEntry['tenant_id'] ?? 0) !== $tenantId
            || ($snapshotOperationEntry['movement_no'] ?? null) !== $operationEntry->movement_no
            || ($snapshotOperationEntry['entry_date'] ?? null) !== $operationEntry->entry_date
            || ($snapshotOperationEntry['description'] ?? null) !== $operationEntry->description
            || ($snapshotOperationEntry['region'] ?? null) !== $operationEntry->region
            || ($snapshotOperationEntry['status'] ?? null) !== 'posted'
            || ($snapshotOperationEntry['entry_type'] ?? null) !== $operationEntry->entry_type
            || $snapshotOperationLines->count() < 2
            || $invalidOperationLine
            || $operationDebit <= 0
            || abs($operationDebit - $operationCredit) > 0.004
            || $backupOperationLines !== $currentOperationLines
            || $supplierEntry['status'] !== 'posted') {
            throw ValidationException::withMessages([
                'file' => 'مرجع العملية أو المورد أو المورد الخارجي في النسخة لا يطابق سجلات الشركة الحالية.',
            ]);
        }
    }

    private function backupAmountToCents(mixed $value): int
    {
        if (! is_numeric($value) || ! is_finite((float) $value)) {
            return -1;
        }

        return (int) round((float) $value * 100);
    }

    private function decodeBackupSnapshot(string $contents): array
    {
        try {
            $snapshot = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw ValidationException::withMessages(['file' => 'ملف النسخة غير صالح أو تالف']);
        }
        $format = $snapshot['format'] ?? null;
        if (! in_array($format, [self::BACKUP_FORMAT_V1, self::BACKUP_FORMAT_V2, self::BACKUP_FORMAT_V3], true)
            || ! is_array($snapshot['tables'] ?? null)) {
            throw ValidationException::withMessages(['file' => 'تنسيق النسخة غير مدعوم']);
        }
        if ($format === self::BACKUP_FORMAT_V2 && ! $this->operationCostBackupSchemaReady()) {
            throw ValidationException::withMessages([
                'file' => 'يتطلب استرداد نسخة تكاليف العمليات تطبيق مخطط محاسبة تكاليف الموردين أولًا.',
            ]);
        }
        if ($format === self::BACKUP_FORMAT_V3
            && (! Schema::hasTable('inventory_items') || ! Schema::hasTable('inventory_movements'))) {
            throw ValidationException::withMessages([
                'file' => 'يتطلب استرداد نسخة المخزون تطبيق مخطط المخزون أولًا.',
            ]);
        }
        if (in_array($format, [self::BACKUP_FORMAT_V2, self::BACKUP_FORMAT_V3], true)
            && ! is_array($snapshot['operation_links'] ?? null)) {
            throw ValidationException::withMessages([
                'file' => 'النسخة لا تحتوي روابط قيود العمليات المطلوبة للاستعادة الآمنة.',
            ]);
        }
        if ($format === self::BACKUP_FORMAT_V1) {
            $snapshot['operation_links'] = Schema::hasTable('operations')
                && Schema::hasColumn('operations', 'accounting_entry_id')
                ? TenantDatabase::table('operations')
                    ->whereNotNull('accounting_entry_id')
                    ->get(['id', 'tenant_id', 'accounting_entry_id'])
                    ->map(fn ($operation): array => [
                        'id' => (int) $operation->id,
                        'tenant_id' => (int) $operation->tenant_id,
                        'accounting_entry_id' => (int) $operation->accounting_entry_id,
                    ])
                    ->all()
                : [];
        }
        foreach ($snapshot['operation_links'] as $operationLink) {
            if (! is_array($operationLink)
                || ! isset($operationLink['id'], $operationLink['accounting_entry_id'])
                || (int) ($operationLink['tenant_id'] ?? 0) !== TenantContext::id()) {
                throw ValidationException::withMessages([
                    'file' => 'تحتوي النسخة على رابط عملية غير صالح أو تابع لشركة أخرى.',
                ]);
            }
        }
        $hasSupplierSnapshot = array_key_exists('suppliers', $snapshot['tables'])
            && array_key_exists('supplier_transactions', $snapshot['tables']);
        if (array_key_exists('suppliers', $snapshot['tables']) !== array_key_exists('supplier_transactions', $snapshot['tables'])) {
            throw ValidationException::withMessages(['file' => 'نسخة الموردين المالية غير مكتملة.']);
        }
        $snapshot['_supplier_data_included'] = $hasSupplierSnapshot;
        $hasInventoryTables = array_key_exists('inventory_items', $snapshot['tables'])
            && array_key_exists('inventory_movements', $snapshot['tables']);
        if (array_key_exists('inventory_items', $snapshot['tables'])
            !== array_key_exists('inventory_movements', $snapshot['tables'])) {
            throw ValidationException::withMessages(['file' => 'نسخة المخزون غير مكتملة.']);
        }
        if ($format === self::BACKUP_FORMAT_V3 && ! $hasInventoryTables) {
            throw ValidationException::withMessages(['file' => 'نسخة المخزون لا تحتوي بيانات الأصناف والحركات.']);
        }
        if ($format !== self::BACKUP_FORMAT_V3
            && (! empty($snapshot['tables']['inventory_items'])
                || ! empty($snapshot['tables']['inventory_movements']))) {
            throw ValidationException::withMessages([
                'file' => 'تنسيق النسخة لا يدعم استعادة بيانات المخزون.',
            ]);
        }
        $hasInventorySnapshot = $format === self::BACKUP_FORMAT_V3 && $hasInventoryTables;
        $snapshot['_inventory_data_included'] = $hasInventorySnapshot;
        $snapshot['_format'] = $format;
        foreach (self::BACKUP_TABLES as $table) {
            if (in_array($table, [
                'employee_custody_deposits',
                'company_collection_deposits',
                'suppliers',
                'supplier_transactions',
                'inventory_items',
                'inventory_movements',
            ], true)
                && ! array_key_exists($table, $snapshot['tables'])) {
                $snapshot['tables'][$table] = [];
            }
            if (! is_array($snapshot['tables'][$table] ?? null)) {
                throw ValidationException::withMessages(['file' => "النسخة لا تحتوي جدول {$table}"]);
            }
            foreach ($snapshot['tables'][$table] as $row) {
                if (! is_array($row)) {
                    throw ValidationException::withMessages(['file' => 'بيانات النسخة غير صالحة']);
                }
                if (isset($row['tenant_id']) && ! in_array($row['tenant_id'], [TenantContext::id(), (string) TenantContext::id()], true)) {
                    throw ValidationException::withMessages(['file' => 'لا يمكن استعادة نسخة تخص شركة أخرى']);
                }
            }
        }
        if (! $hasInventorySnapshot
            && ((Schema::hasTable('inventory_movements')
                    && TenantDatabase::table('inventory_movements')->exists())
                || (Schema::hasTable('inventory_items')
                    && TenantDatabase::table('inventory_items')->exists()))) {
            throw ValidationException::withMessages([
                'file' => 'لا يمكن استعادة نسخة أقدم من المخزون بعد وجود أصناف أو حركات مخزون.',
            ]);
        }
        if (! $hasSupplierSnapshot
            && ((Schema::hasTable('supplier_transactions')
                    && TenantDatabase::table('supplier_transactions')->exists())
                || (Schema::hasColumn('suppliers', 'account_id')
                    && TenantDatabase::table('suppliers')->whereNotNull('account_id')->exists()))) {
            throw ValidationException::withMessages([
                'file' => 'لا يمكن استعادة نسخة أقدم من محاسبة الموردين بعد وجود حسابات أو حركات موردين.',
            ]);
        }
        if ($format === self::BACKUP_FORMAT_V1
            && $this->snapshotContainsOperationCostData($snapshot['tables']['supplier_transactions'] ?? [])) {
            throw ValidationException::withMessages([
                'file' => 'صيغة النسخة القديمة لا تحفظ بيانات تكلفة العمليات كاملة؛ لا يمكن استعادة هذه البيانات بأمان.',
            ]);
        }

        return $snapshot;
    }

    private function validateSnapshotForRestore(array $snapshot): void
    {
        $format = $snapshot['_format'] ?? null;
        $hasOperationLinksSchema = Schema::hasTable('operations')
            && Schema::hasColumn('operations', 'accounting_entry_id');
        if ($format === self::BACKUP_FORMAT_V2
            || ($format === self::BACKUP_FORMAT_V3 && $hasOperationLinksSchema)
            || ! empty($snapshot['operation_links'])) {
            $this->assertOperationLinksCompatible($snapshot);
        }
        if ((bool) ($snapshot['_supplier_data_included'] ?? false)) {
            $this->assertSupplierBackupCompatible(
                $snapshot['tables'],
                (string) ($snapshot['_format'] ?? self::BACKUP_FORMAT_V1),
            );
        }
        if ((bool) ($snapshot['_inventory_data_included'] ?? false)) {
            $this->assertInventoryBackupCompatible($snapshot['tables']);
        }
    }

    private function assertInventoryBackupCompatible(array $tables): void
    {
        if (! Schema::hasTable('inventory_items') || ! Schema::hasTable('inventory_movements')) {
            throw ValidationException::withMessages([
                'file' => 'لا يمكن استعادة بيانات المخزون قبل توفر جداول الأصناف والحركات.',
            ]);
        }

        $snapshotItems = collect($tables['inventory_items'])->keyBy(fn (array $row): int => (int) $row['id']);
        $snapshotMovements = collect($tables['inventory_movements'])
            ->keyBy(fn (array $row): int => (int) $row['id']);
        if ($snapshotItems->count() !== count($tables['inventory_items'])
            || $snapshotMovements->count() !== count($tables['inventory_movements'])) {
            throw ValidationException::withMessages([
                'file' => 'تحتوي نسخة المخزون على معرفات أصناف أو حركات مكررة.',
            ]);
        }

        $currentItems = TenantDatabase::table('inventory_items')->get()->keyBy('id');
        $currentMovements = TenantDatabase::table('inventory_movements')->get()->keyBy('id');
        if ($currentItems->count() !== $snapshotItems->count()
            || $currentMovements->count() !== $snapshotMovements->count()) {
            throw ValidationException::withMessages([
                'file' => 'تختلف بيانات المخزون الحالية عن النسخة؛ لن يتم استبدال أصناف أو حركات مخزون.',
            ]);
        }

        $itemColumns = Schema::getColumnListing('inventory_items');
        foreach ($currentItems as $itemId => $currentItem) {
            $snapshotItem = $snapshotItems->get((int) $itemId);
            if (! $snapshotItem
                || ! $this->backupRowMatchesDatabaseRow($snapshotItem, $currentItem, $itemColumns)) {
                throw ValidationException::withMessages([
                    'file' => 'تغيّرت بيانات صنف مخزون بعد إنشاء النسخة؛ لن يتم استبدالها.',
                ]);
            }
        }

        $movementColumns = Schema::getColumnListing('inventory_movements');
        $entryRows = collect($tables['journal_entries'])->keyBy(fn (array $row): int => (int) $row['id']);
        $lineRows = collect($tables['journal_lines'])->groupBy(fn (array $row): int => (int) $row['entry_id']);
        $accountRows = collect($tables['accounts'])->keyBy(fn (array $row): int => (int) $row['id']);
        $checkedAccounts = [];
        foreach ($currentMovements as $movementId => $currentMovement) {
            $snapshotMovement = $snapshotMovements->get((int) $movementId);
            if (! $snapshotMovement
                || ! $this->backupRowMatchesDatabaseRow($snapshotMovement, $currentMovement, $movementColumns)
                || (int) ($snapshotMovement['tenant_id'] ?? 0) !== TenantContext::id()
                || ! $snapshotItems->has((int) $snapshotMovement['inventory_item_id'])) {
                throw ValidationException::withMessages([
                    'file' => 'تحتوي نسخة المخزون على حركة مفقودة أو غير مطابقة للشركة الحالية.',
                ]);
            }

            $entryId = (int) $snapshotMovement['journal_entry_id'];
            $snapshotEntry = $entryRows->get($entryId);
            $currentEntry = TenantDatabase::table('journal_entries')->where('id', $entryId)->first();
            if (! $snapshotEntry || ! $currentEntry
                || ! $this->backupRowMatchesDatabaseRow(
                    $snapshotEntry,
                    $currentEntry,
                    Schema::getColumnListing('journal_entries'),
                )) {
                throw ValidationException::withMessages([
                    'file' => 'تغيّر قيد مرتبط بحركة مخزون بعد إنشاء النسخة.',
                ]);
            }

            $snapshotLines = $lineRows->get($entryId, collect())->keyBy('id');
            $currentLines = TenantDatabase::table('journal_lines')->where('entry_id', $entryId)->get()->keyBy('id');
            if ($currentLines->keys()->sort()->values()->all() !== $snapshotLines->keys()->sort()->values()->all()) {
                throw ValidationException::withMessages([
                    'file' => 'تغيّرت سطور قيد مرتبط بحركة مخزون بعد إنشاء النسخة.',
                ]);
            }
            foreach ($currentLines as $lineId => $currentLine) {
                $snapshotLine = $snapshotLines->get($lineId);
                if (! $snapshotLine
                    || ! $this->backupRowMatchesDatabaseRow(
                        $snapshotLine,
                        $currentLine,
                        Schema::getColumnListing('journal_lines'),
                    )) {
                    throw ValidationException::withMessages([
                        'file' => 'تغيّرت سطور قيد مرتبط بحركة مخزون بعد إنشاء النسخة.',
                    ]);
                }

                $accountId = (int) $currentLine->account_id;
                if (isset($checkedAccounts[$accountId])) {
                    continue;
                }
                $snapshotAccount = $accountRows->get($accountId);
                $currentAccount = TenantDatabase::table('accounts')->where('id', $accountId)->first();
                if (! $snapshotAccount || ! $currentAccount
                    || ! $this->backupRowMatchesDatabaseRow(
                        $snapshotAccount,
                        $currentAccount,
                        Schema::getColumnListing('accounts'),
                    )) {
                    throw ValidationException::withMessages([
                        'file' => 'تغيّر حساب مرتبط بحركة مخزون بعد إنشاء النسخة.',
                    ]);
                }
                $checkedAccounts[$accountId] = true;
            }
        }
    }

    private function assertOperationLinksCompatible(array $snapshot): void
    {
        if (! Schema::hasTable('operations')
            || ! Schema::hasColumn('operations', 'accounting_entry_id')
            || ! Schema::hasTable('journal_entries')
            || ! Schema::hasTable('journal_lines')) {
            throw ValidationException::withMessages([
                'file' => 'لا يمكن استعادة روابط العمليات قبل توفر مخطط القيود المحاسبية.',
            ]);
        }

        $tenantId = TenantContext::id();
        $linkRows = collect($snapshot['operation_links'] ?? []);
        $linksByOperation = $linkRows->keyBy(fn (array $link): int => (int) $link['id']);
        $entryIds = $linkRows->pluck('accounting_entry_id')->map(fn ($id): int => (int) $id);
        if ($linksByOperation->count() !== $linkRows->count()
            || $entryIds->count() !== $entryIds->unique()->count()) {
            throw ValidationException::withMessages([
                'file' => 'تحتوي نسخة v2 على روابط عمليات أو قيود مكررة.',
            ]);
        }

        $currentOperations = TenantDatabase::table('operations')
            ->whereNotNull('accounting_entry_id')
            ->get(['id', 'tenant_id', 'accounting_entry_id'])
            ->keyBy('id');
        if ($currentOperations->count() !== $linksByOperation->count()) {
            throw ValidationException::withMessages([
                'file' => 'تختلف روابط قيود العمليات الحالية عن النسخة؛ لن يتم استبدالها.',
            ]);
        }

        $backupEntries = collect($snapshot['tables']['journal_entries'])
            ->keyBy(fn (array $entry): int => (int) $entry['id']);
        $backupLines = collect($snapshot['tables']['journal_lines'])
            ->groupBy(fn (array $line): int => (int) $line['entry_id']);
        foreach ($linksByOperation as $operationId => $link) {
            $entryId = (int) $link['accounting_entry_id'];
            $operation = $currentOperations->get((int) $operationId);
            $liveEntry = TenantDatabase::table('journal_entries')
                ->where('id', $entryId)
                ->first();
            $backupEntry = $backupEntries->get($entryId);
            $operationLines = $backupLines->get($entryId, collect());
            $debit = round($operationLines->sum(fn (array $line): float => (float) $line['debit']), 2);
            $credit = round($operationLines->sum(fn (array $line): float => (float) $line['credit']), 2);
            $invalidLine = $operationLines->contains(fn (array $line): bool => (int) ($line['tenant_id'] ?? 0) !== $tenantId
                || (float) $line['debit'] < 0
                || (float) $line['credit'] < 0
                || ((float) $line['debit'] > 0 && (float) $line['credit'] > 0)
                || ((float) $line['debit'] === 0.0 && (float) $line['credit'] === 0.0)
            );
            $liveLines = TenantDatabase::table('journal_lines')
                ->where('entry_id', $entryId)
                ->get()
                ->keyBy('id');
            $restoredLines = $operationLines->keyBy('id');
            $sameLineIds = $liveLines->keys()->sort()->values()->all()
                === $restoredLines->keys()->sort()->values()->all();
            $sameLines = $sameLineIds;
            if ($sameLines) {
                $journalLineColumns = Schema::getColumnListing('journal_lines');
                foreach ($liveLines as $lineId => $liveLine) {
                    $backupLine = $restoredLines->get($lineId);
                    if (! $backupLine
                        || ! $this->backupRowMatchesDatabaseRow($backupLine, $liveLine, $journalLineColumns)) {
                        $sameLines = false;
                        break;
                    }
                }
            }

            if (! $operation || ! $liveEntry || ! $backupEntry
                || (int) $operation->tenant_id !== $tenantId
                || (int) $operation->accounting_entry_id !== $entryId
                || (int) ($link['tenant_id'] ?? 0) !== $tenantId
                || (int) ($backupEntry['tenant_id'] ?? 0) !== $tenantId
                || $liveEntry->movement_no !== 'OPS-'.$operationId
                || $liveEntry->status !== 'posted'
                || ! $this->backupRowMatchesDatabaseRow(
                    $backupEntry,
                    $liveEntry,
                    Schema::getColumnListing('journal_entries'),
                )
                || $operationLines->count() < 2
                || $invalidLine
                || $debit <= 0
                || abs($debit - $credit) > 0.004
                || ! $sameLines) {
                throw ValidationException::withMessages([
                    'file' => 'رابط قيد عملية في النسخة غير صالح أو يغيّر سجلًا محاسبيًا قائمًا.',
                ]);
            }
        }
    }

    private function restoreSnapshot(array $snapshot): void
    {
        $supplierDataIncluded = (bool) ($snapshot['_supplier_data_included'] ?? false);
        $inventoryDataIncluded = (bool) ($snapshot['_inventory_data_included'] ?? false);

        DB::transaction(function () use ($snapshot, $supplierDataIncluded, $inventoryDataIncluded) {
            $tenantId = TenantContext::id();
            abort_if(! TenantContext::isInitialized() || $tenantId === null, 403, 'تعذر تحديد الشركة الحالية');
            $tenant = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();
            abort_if(! $tenant, 403, 'الشركة الحالية غير موجودة.');

            $this->validateSnapshotForRestore($snapshot);
            if ($supplierDataIncluded && Schema::hasTable('supplier_transactions')) {
                TenantDatabase::table('supplier_transactions')->delete();
            }
            if ($inventoryDataIncluded) {
                TenantDatabase::table('inventory_movements')->delete();
                TenantDatabase::table('inventory_items')->delete();
            }
            if (Schema::hasColumn('operations', 'accounting_entry_id')) {
                TenantDatabase::table('operations')
                    ->whereNotNull('accounting_entry_id')
                    ->update(['accounting_entry_id' => null]);
            }
            foreach ([
                'company_collection_deposits',
                'employee_custody_deposits',
                'journal_lines',
                'journal_entries',
                'regions',
                'settings',
                'audit_log',
                'users',
            ] as $table) {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                TenantDatabase::table($table)->delete();
            }
            if (Schema::hasTable('suppliers') && Schema::hasColumn('suppliers', 'account_id')) {
                TenantDatabase::table('suppliers')->update(['account_id' => null]);
            }
            if (Schema::hasColumn('accounts', 'parent_account_id')) {
                TenantDatabase::table('accounts')->update(['parent_account_id' => null]);
            }
            TenantDatabase::table('accounts')->delete();

            $accountRows = $snapshot['tables']['accounts'];
            if (Schema::hasColumn('accounts', 'parent_account_id')) {
                $accountRows = array_map(function (array $row): array {
                    $row['parent_account_id'] = null;

                    return $row;
                }, $accountRows);
            }
            foreach (array_chunk($accountRows, 500) as $chunk) {
                if ($chunk) {
                    TenantDatabase::table('accounts')->insert($chunk);
                }
            }
            if (Schema::hasColumn('accounts', 'parent_account_id')) {
                foreach ($snapshot['tables']['accounts'] as $accountRow) {
                    if (! empty($accountRow['parent_account_id'])) {
                        TenantDatabase::table('accounts')
                            ->where('id', $accountRow['id'])
                            ->update(['parent_account_id' => $accountRow['parent_account_id']]);
                    }
                }
            }
            if ($inventoryDataIncluded) {
                foreach (array_chunk($snapshot['tables']['inventory_items'], 500) as $chunk) {
                    if ($chunk) {
                        TenantDatabase::table('inventory_items')->insert($chunk);
                    }
                }
            }
            foreach (['users', 'regions', 'settings', 'audit_log'] as $table) {
                foreach (array_chunk($snapshot['tables'][$table], 500) as $chunk) {
                    if ($chunk) {
                        TenantDatabase::table($table)->insert($chunk);
                    }
                }
            }
            if ($supplierDataIncluded && Schema::hasTable('suppliers')) {
                foreach ($snapshot['tables']['suppliers'] as $row) {
                    $id = $row['id'];
                    $existing = TenantDatabase::table('suppliers')->where('id', $id)->exists();
                    $values = collect($row)->except(['id', 'tenant_id'])->all();
                    if (! Schema::hasColumn('suppliers', 'account_id')) {
                        unset($values['account_id']);
                    }
                    if ($existing) {
                        TenantDatabase::table('suppliers')->where('id', $id)->update($values);
                    } else {
                        TenantDatabase::table('suppliers')->insert($row);
                    }
                }
            }
            foreach (['journal_entries', 'journal_lines', 'employee_custody_deposits', 'company_collection_deposits'] as $table) {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                foreach (array_chunk($snapshot['tables'][$table], 500) as $chunk) {
                    if ($chunk) {
                        TenantDatabase::table($table)->insert($chunk);
                    }
                }
            }
            if ($inventoryDataIncluded) {
                foreach (array_chunk($snapshot['tables']['inventory_movements'], 500) as $chunk) {
                    if ($chunk) {
                        TenantDatabase::table('inventory_movements')->insert($chunk);
                    }
                }
            }
            if (! empty($snapshot['operation_links'])) {
                foreach ($snapshot['operation_links'] as $operationLink) {
                    TenantDatabase::table('operations')
                        ->where('id', (int) $operationLink['id'])
                        ->update(['accounting_entry_id' => (int) $operationLink['accounting_entry_id']]);
                }
            }
            if ($supplierDataIncluded) {
                foreach (array_chunk(
                    collect($snapshot['tables']['supplier_transactions'])->sortBy('id')->values()->all(),
                    500,
                ) as $chunk) {
                    if ($chunk && Schema::hasTable('supplier_transactions')) {
                        TenantDatabase::table('supplier_transactions')->insert($chunk);
                    }
                }
            }
        });
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_name' => ['nullable', 'string', 'max:255'],
            'period_from' => ['nullable', 'date_format:Y-m-d'],
            'period_to' => ['nullable', 'date_format:Y-m-d'],
            'signatures' => ['nullable', 'array'],
            'signatures.*.title' => ['required_with:signatures', 'string', 'max:255'],
            'signatures.*.name' => ['required_with:signatures', 'string', 'max:255'],
        ]);
        $settings = [
            'company_name' => trim($data['company_name'] ?? '') ?: 'اسم الشركة',
            'signatures' => json_encode($data['signatures'] ?? [], JSON_UNESCAPED_UNICODE),
        ];
        foreach (['period_from', 'period_to'] as $key) {
            if (! empty($data[$key])) {
                $settings[$key] = $data[$key];
            }
        }
        foreach ($settings as $key => $value) {
            TenantDatabase::table('settings')->updateOrInsert(['key' => $key], ['value' => $value]);
        }
        $this->audit(Auth::user()->name, 'تعديل الإعدادات', $settings['company_name']);

        return response()->json(['ok' => true]);
    }

    private function viewData(array $extra = []): array
    {
        $settings = TenantDatabase::table('settings')->pluck('value', 'key');

        return array_merge([
            'regions' => TenantDatabase::table('regions')->where('is_active', true)->orderBy('id')->pluck('name'),
            'companyName' => $settings->get('company_name', 'النظام المحاسبي المتكامل'),
            'periodFrom' => $settings->get('period_from', now()->startOfYear()->toDateString()),
            'periodTo' => $settings->get('period_to', now()->endOfYear()->toDateString()),
            'signatures' => json_decode($settings->get('signatures', '[]'), true) ?: [],
            'today' => now()->toDateString(),
            'user' => Auth::user(),
            'roleName' => [
                'admin' => 'مدير النظام',
                'accountant' => 'محاسب',
                'viewer' => 'مشاهدة فقط',
                'account_user' => 'موظف حسابات',
            ][Auth::user()->role] ?? '',
        ], $extra);
    }

    private function setting(string $key, string $default = ''): string
    {
        return (string) (TenantDatabase::table('settings')->where('key', $key)->value('value') ?? $default);
    }

    private function audit(string $user, string $action, string $details = ''): void
    {
        TenantDatabase::table('audit_log')->insert(['user' => $user, 'action' => $action, 'details' => $details, 'at' => now()]);
    }

    private function isEmployeeCustodyEntry(int $entryId): bool
    {
        return TenantDatabase::table('employee_custody_deposits')
            ->where('journal_entry_id', $entryId)
            ->exists();
    }

    private function isCompanyCollectionEntry(int $entryId): bool
    {
        return Schema::hasTable('company_collection_deposits')
            && Schema::hasColumn('company_collection_deposits', 'journal_entry_id')
            && TenantDatabase::table('company_collection_deposits')
                ->where('journal_entry_id', $entryId)
                ->exists();
    }

    private function isSupplierAccountingAccount(int $accountId): bool
    {
        if (Schema::hasColumn('accounts', 'is_supplier_account')
            && Schema::hasColumn('accounts', 'is_supplier_payables_parent')
            && TenantDatabase::table('accounts')
                ->where('id', $accountId)
                ->where(function ($query): void {
                    $query->where('is_supplier_account', true)
                        ->orWhere('is_supplier_payables_parent', true);
                })
                ->exists()) {
            return true;
        }

        return Schema::hasColumn('suppliers', 'account_id')
            && TenantDatabase::table('suppliers')->where('account_id', $accountId)->exists();
    }

    private function hasSupplierAccountingHistory(): bool
    {
        return (Schema::hasTable('supplier_transactions')
                && TenantDatabase::table('supplier_transactions')->exists())
            || (Schema::hasColumn('suppliers', 'account_id')
                && TenantDatabase::table('suppliers')->whereNotNull('account_id')->exists())
            || (Schema::hasColumn('accounts', 'is_supplier_payables_parent')
                && TenantDatabase::table('accounts')->where('is_supplier_payables_parent', true)->exists());
    }

    private function isSupplierTransactionEntry(int $entryId): bool
    {
        return Schema::hasTable('supplier_transactions')
            && TenantDatabase::table('supplier_transactions')
                ->where('journal_entry_id', $entryId)
                ->exists();
    }

    private function isInventoryEntry(int $entryId): bool
    {
        return Schema::hasTable('inventory_movements')
            && TenantDatabase::table('inventory_movements')
                ->where('journal_entry_id', $entryId)
                ->exists();
    }

    private function isInventoryControlAccountEntry(int $entryId): bool
    {
        return Schema::hasTable('inventory_items')
            && TenantDatabase::table('journal_lines as jl')
                ->join('accounts as a', 'a.id', '=', 'jl.account_id')
                ->where('jl.entry_id', $entryId)
                ->where('a.acc_no', '1301')
                ->exists();
    }

    private function isInventoryAccountingAccount(int $accountId): bool
    {
        if (! Schema::hasTable('inventory_movements')) {
            return false;
        }

        return TenantDatabase::table('inventory_movements')
            ->where('counter_account_id', $accountId)
            ->exists()
            || TenantDatabase::table('inventory_movements as im')
                ->join('journal_lines as jl', function ($join): void {
                    $join->on('jl.entry_id', '=', 'im.journal_entry_id')
                        ->on('jl.tenant_id', '=', 'im.tenant_id');
                })
                ->where('jl.account_id', $accountId)
                ->exists();
    }

    private function validateCashboxDesignation(string $accountNumber, string $type, bool $isCashbox): void
    {
        if (! $isCashbox) {
            return;
        }

        if ($type !== 'أصول'
            || $accountNumber === '1201'
            || str_starts_with($accountNumber, 'COM-')
            || str_starts_with($accountNumber, 'EMP-')) {
            throw ValidationException::withMessages([
                'is_cashbox' => 'يمكن تصنيف حساب أصل نقدي أو بنكي فقط، باستثناء حسابات الذمم والعهد.',
            ]);
        }
    }

    private function validateAccountParent(?object $parent, ?int $accountId, string $type): void
    {
        if (! $parent) {
            return;
        }

        if ((string) $parent->type !== $type) {
            throw ValidationException::withMessages([
                'parent_account_id' => 'يجب أن يكون الحساب الفرعي من نفس نوع الحساب الأب.',
            ]);
        }

        $visited = [];
        $current = $parent;
        while ($current) {
            $currentId = (int) $current->id;
            if ($currentId === $accountId || isset($visited[$currentId])) {
                throw ValidationException::withMessages([
                    'parent_account_id' => 'لا يمكن ربط الحساب بنفسه أو بأحد فروعه.',
                ]);
            }
            $visited[$currentId] = true;
            $parentId = (int) ($current->parent_account_id ?? 0);
            $current = $parentId > 0
                ? TenantDatabase::table('accounts')->find($parentId)
                : null;
        }
    }

    private function passwordMatches(string $plain, ?string $hash): bool
    {
        if (! $hash || ! in_array(password_get_info($hash)['algoName'], ['bcrypt', 'argon2i', 'argon2id'], true)) {
            return false;
        }

        return Hash::check($plain, $hash);
    }
}
