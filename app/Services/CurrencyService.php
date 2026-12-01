<?php

namespace App\Services;

use App\Models\Currencies;
use App\Support\TenantContext;
use App\Support\TenantDatabase;

class CurrencyService
{
    protected ?Currencies $selectedCurrency = null;

    // Get the default currency
  public function default(){
    return Currencies::where('is_default',true)
            ->where('is_active', true)
    ->firstOrFail();
  }
    // Set the selected currency
    public function set(int $currencyId): void
{
    $this->selectedCurrency=Currencies::where('id',$currencyId)
      ->where('is_active', true)    
    ->firstOrFail();
    session([
'currency_id'=>$currencyId
    ]);
}

    // Get the selected currency
    public function selected(): Currencies
    {
        // If currency is already loaded
        if ($this->selectedCurrency) {
            return $this->selectedCurrency;
        }

        // Get currency from session
        $currencyId = session('currency_id');

        if ($currencyId) {
            $this->selectedCurrency = Currencies::where('id', $currencyId)
                ->where('is_active', true)
                ->first();
        }

        // If no currency selected, use default
        if (!$this->selectedCurrency) {
            $this->selectedCurrency = $this->default();
        }

        return $this->selectedCurrency;
    }

    // Convert from default currency to selected currency
    public function convert(float $amount): float
    {
        return $amount / $this->rate();
    }

    // Get selected currency exchange rate
    public function rate(): float
    {
        $currency = $this->selected();
        $tenantId = TenantContext::id();
        if ($tenantId !== null) {
            $override = TenantDatabase::table('tenant_currency_rates')
                ->where('currency_id', $currency->id)
                ->value('exchange_rate');
            if ($override !== null) {
                return (float) $override;
            }
        }

        return (float) $currency->exchange_rate;
    }

    public function allForTenant()
    {
        $tenantId = TenantContext::id();
        $overrides = $tenantId === null
            ? collect()
            : collect(TenantDatabase::table('tenant_currency_rates')->pluck('exchange_rate', 'currency_id'));

        return Currencies::query()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(function (Currencies $currency) use ($overrides) {
                if ($overrides->has($currency->id)) {
                    $currency->exchange_rate = (float) $overrides->get($currency->id);
                }

                return $currency;
            });
    }

    // Get selected currency code
    public function code(): string
    {
        return $this->selected()->code;
    }

    // Get selected currency symbol
    public function symbol(): ?string
    {
        return $this->selected()->symbol;
    }
}
