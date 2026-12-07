<?php

namespace Tests\Feature;

use App\Services\SplitCurrencyPaymentAccountingService;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SplitCurrencyPaymentAccountingTest extends TestCase
{
    public function test_mixed_currency_tender_converts_through_egp_using_stored_booking_ratio(): void
    {
        $service = new SplitCurrencyPaymentAccountingService;

        // 100 tender units × 50 EGP = 5,000 EGP. The stored booking total
        // ratio is 45 EGP per booking-currency unit.
        $this->assertSame(111.11, $service->bookingAmountFor(100, 50, 45000, 1000));
    }

    public function test_invalid_or_missing_booking_conversion_fails_closed(): void
    {
        $service = new SplitCurrencyPaymentAccountingService;

        $this->expectException(ValidationException::class);
        $service->bookingAmountFor(10, 0, 1000, 100);
    }

    public function test_mixed_tenders_reduce_the_same_booking_balance_across_currencies(): void
    {
        $service = new SplitCurrencyPaymentAccountingService;

        $eurAmount = $service->bookingAmountFor(5, 60, 1000, 1000);
        $egpAmount = $service->bookingAmountFor(700, 1, 1000, 1000);

        $this->assertSame(300.0, $eurAmount);
        $this->assertSame(700.0, $egpAmount);
        $this->assertSame(1000.0, round($eurAmount + $egpAmount, 2));
    }

    public function test_receipt_allocation_preserves_full_tender_when_booking_is_not_overpaid(): void
    {
        $allocation = (new SplitCurrencyPaymentAccountingService)->receiptAllocation(
            tenderAmount: 100,
            rate: 50,
            bookingTotalEgp: 45000,
            bookingTotalNative: 1000,
            remainingBookingAmount: 1000,
        );

        $this->assertSame(5000.0, $allocation['base_amount']);
        $this->assertSame(111.11, $allocation['booking_amount']);
        $this->assertSame(5000.0, $allocation['applied_base_amount']);
        $this->assertSame(0.0, $allocation['unapplied_base_amount']);
        $this->assertSame(0.00111111, $allocation['booking_amount_rounding_residual']);
    }

    public function test_receipt_allocation_caps_booking_and_tracks_excess_as_advance(): void
    {
        $allocation = (new SplitCurrencyPaymentAccountingService)->receiptAllocation(
            tenderAmount: 100,
            rate: 50,
            bookingTotalEgp: 45000,
            bookingTotalNative: 1000,
            remainingBookingAmount: 50,
        );

        $this->assertSame(5000.0, $allocation['base_amount']);
        $this->assertSame(50.0, $allocation['booking_amount']);
        $this->assertSame(2250.0, $allocation['applied_base_amount']);
        $this->assertSame(2750.0, $allocation['unapplied_base_amount']);
    }

    public function test_receipt_posting_fails_closed_before_additive_schema_is_installed(): void
    {
        try {
            (new SplitCurrencyPaymentAccountingService)->assertReady();
            $this->fail('The split-currency flow must not run before its additive schema is installed.');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
        }
    }
}
