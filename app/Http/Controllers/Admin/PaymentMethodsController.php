<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SplitCurrencyPaymentAccountingService;
use App\Support\SystemPermissions;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PaymentMethodsController extends Controller
{
    public function index(SplitCurrencyPaymentAccountingService $payments)
    {
        $payments->assertReady();

        $currencies = DB::table('currencies')
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'name', 'code'])
            ->map(fn ($currency): array => [
                'id' => (int) $currency->id,
                'name' => (string) $currency->name,
                'code' => (string) $currency->code,
            ]);
        $egpId = (int) DB::table('currencies')->where('code', 'EGP')->value('id');
        $activeCurrencyIds = $currencies->pluck('id')->all();
        $accounts = DB::table('accounts')
            ->where('tenant_id', TenantContext::id())
            ->where('is_active', true)
            ->where(function ($query) use ($egpId, $activeCurrencyIds): void {
                $query->where(function ($assets) use ($activeCurrencyIds): void {
                    $assets->where('type', 'أصول')
                        ->where('is_cashbox', true)
                        ->whereIn('currency_id', $activeCurrencyIds);
                });
                if ($egpId > 0) {
                    $query->orWhere(function ($legacyEgpAssets) use ($egpId): void {
                        $legacyEgpAssets->where('type', 'أصول')
                            ->where('is_cashbox', true)
                            ->whereNull('currency_id')
                            ->whereExists(function ($currencies) use ($egpId): void {
                                $currencies->selectRaw('1')
                                    ->from('currencies')
                                    ->where('currencies.id', $egpId)
                                    ->where('currencies.is_active', true);
                            });
                    });
                    $query->orWhere(function ($baseAccounts) use ($egpId): void {
                        $baseAccounts->whereIn('type', ['خصوم', 'إيرادات', 'مصروفات'])
                            ->where(function ($currency) use ($egpId): void {
                                $currency->where('currency_id', $egpId)
                                    ->orWhereNull('currency_id');
                            });
                    });
                }
            })
            ->orderBy('acc_no')
            ->get(['id', 'acc_no', 'name', 'type', 'currency_id'])
            ->map(fn ($account): array => [
                'id' => (int) $account->id,
                'acc_no' => (string) $account->acc_no,
                'name' => (string) $account->name,
                'type' => (string) $account->type,
                'currency_id' => $account->currency_id === null ? null : (int) $account->currency_id,
            ]);
        $paymentAccounts = DB::table('accounts')
            ->where('tenant_id', TenantContext::id())
            ->where('is_active', true)
            ->where('type', 'أصول')
            ->where('is_cashbox', true)
            ->where(function ($query) use ($egpId, $activeCurrencyIds): void {
                $query->whereIn('currency_id', $activeCurrencyIds);
                if ($egpId > 0) {
                    $query->orWhere(function ($legacyEgpAssets) use ($egpId): void {
                        $legacyEgpAssets->whereNull('currency_id')
                            ->whereExists(function ($currencies) use ($egpId): void {
                                $currencies->selectRaw('1')
                                    ->from('currencies')
                                    ->where('currencies.id', $egpId)
                                    ->where('currencies.is_active', true);
                            });
                    });
                }
            })
            ->orderBy('acc_no')
            ->get(['id', 'acc_no', 'name', 'currency_id'])
            ->map(fn ($account): array => [
                'id' => (int) $account->id,
                'acc_no' => (string) $account->acc_no,
                'name' => (string) $account->name,
                'currency_id' => $account->currency_id === null ? null : (int) $account->currency_id,
            ]);
        $paymentAccountsByCurrency = $currencies->mapWithKeys(
            fn (array $currency): array => [
                $currency['id'] => $paymentAccounts->filter(
                    fn (array $account): bool => $account['currency_id'] === $currency['id']
                        || ($currency['code'] === 'EGP' && $account['currency_id'] === null)
                )->values(),
            ],
        );
        $storedSettings = DB::table('payment_account_settings')
            ->where('tenant_id', TenantContext::id())
            ->first();

        return view('admin.pages.payment-methods', [
            'user' => auth()->user(),
            'roleName' => 'مدير النظام',
            'canUpdatePaymentMethods' => SystemPermissions::allows(
                auth()->user(),
                'payment_methods',
                'update',
            ),
            'paymentMethods' => [
                ['value' => 'cash', 'label' => __('نقدًا')],
                ['value' => 'visa', 'label' => __('بطاقة بنكية')],
                ['value' => 'ewallet', 'label' => __('محفظة إلكترونية')],
            ],
            'currencies' => $currencies,
            'accounts' => $accounts,
            'paymentAccountsByCurrency' => $paymentAccountsByCurrency,
            'mappings' => DB::table('payment_method_accounts')
                ->where('tenant_id', TenantContext::id())
                ->orderBy('payment_method')
                ->orderBy('currency_id')
                ->get(),
            'settings' => [
                'customer_advance_account_id' => $storedSettings?->customer_advances_account_id,
                'sales_return_account_id' => $storedSettings?->sales_returns_account_id,
                'fx_gain_account_id' => $storedSettings?->fx_gain_account_id,
                'fx_loss_account_id' => $storedSettings?->fx_loss_account_id,
            ],
        ]);
    }

    public function update(Request $request, SplitCurrencyPaymentAccountingService $payments)
    {
        $payments->assertReady();
        $data = $request->validate([
            'mappings' => ['sometimes', 'array', 'max:150'],
            'mappings.*.payment_method' => ['required', 'string', Rule::in(['cash', 'visa', 'ewallet'])],
            'mappings.*.currency_id' => ['required', 'integer', Rule::exists('currencies', 'id')->where('is_active', true)],
            'mappings.*.account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('tenant_id', TenantContext::id())],
            'customer_advance_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('tenant_id', TenantContext::id())],
            'sales_return_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('tenant_id', TenantContext::id())],
            'fx_gain_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('tenant_id', TenantContext::id())],
            'fx_loss_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('tenant_id', TenantContext::id())],
        ]);
        $payments->saveMappings($data['mappings'] ?? [], [
            'customer_advances_account_id' => $data['customer_advance_account_id'],
            'sales_returns_account_id' => $data['sales_return_account_id'],
            'fx_gain_account_id' => $data['fx_gain_account_id'],
            'fx_loss_account_id' => $data['fx_loss_account_id'],
        ]);

        return redirect()
            ->route('accounting.payment-methods')
            ->with('status', __('تم حفظ إعدادات طرق الدفع بنجاح.'));
    }
}
