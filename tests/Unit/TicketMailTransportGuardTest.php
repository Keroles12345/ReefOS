<?php

namespace Tests\Unit;

use App\Support\TicketMailTransportGuard;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use Tests\TestCase;

class TicketMailTransportGuardTest extends TestCase
{
    public function test_rejects_non_delivery_and_unknown_transports(): void
    {
        foreach (['log', 'array', 'null', 'custom-logger'] as $transport) {
            Config::set('mail.default', 'candidate');
            Config::set('mail.mailers.candidate', ['transport' => $transport]);

            $rejected = false;

            try {
                (new TicketMailTransportGuard)->assertDeliveryCapable();
            } catch (RuntimeException) {
                $rejected = true;
            }

            $this->assertTrue($rejected, "The {$transport} transport must not be used for ticket links.");
        }
    }

    public function test_rejects_nested_composite_with_log_transport(): void
    {
        Config::set('mail.default', 'primary');
        Config::set('mail.mailers.primary', [
            'transport' => 'roundrobin',
            'mailers' => ['smtp', 'fallback'],
        ]);
        Config::set('mail.mailers.smtp', ['transport' => 'smtp']);
        Config::set('mail.mailers.fallback', [
            'transport' => 'failover',
            'mailers' => ['postmark', 'log'],
        ]);
        Config::set('mail.mailers.postmark', ['transport' => 'postmark']);
        Config::set('mail.mailers.log', ['transport' => 'log']);

        $this->expectException(RuntimeException::class);

        (new TicketMailTransportGuard)->assertDeliveryCapable();
    }

    public function test_allows_composite_with_delivery_capable_transports(): void
    {
        Config::set('mail.default', 'primary');
        Config::set('mail.mailers.primary', [
            'transport' => 'failover',
            'mailers' => ['smtp', 'postmark'],
        ]);
        Config::set('mail.mailers.smtp', [
            'transport' => 'smtp',
            'scheme' => 'smtp',
            'require_tls' => true,
        ]);
        Config::set('mail.mailers.postmark', ['transport' => 'postmark']);

        $this->assertNull((new TicketMailTransportGuard)->assertDeliveryCapable());
    }

    public function test_rejects_smtp_without_enforced_tls(): void
    {
        Config::set('mail.default', 'smtp');
        Config::set('mail.mailers.smtp', [
            'transport' => 'smtp',
            'scheme' => 'smtp',
            'port' => 587,
            'require_tls' => false,
        ]);

        $this->expectException(RuntimeException::class);

        (new TicketMailTransportGuard)->assertDeliveryCapable();
    }

    public function test_allows_smtp_when_tls_is_enforced(): void
    {
        foreach ([
            ['scheme' => 'smtp', 'port' => 587, 'require_tls' => true],
            ['scheme' => 'smtps', 'port' => 465, 'require_tls' => false],
            ['scheme' => null, 'port' => 465, 'require_tls' => false],
        ] as $smtpConfig) {
            Config::set('mail.default', 'smtp');
            Config::set('mail.mailers.smtp', ['transport' => 'smtp'] + $smtpConfig);

            $this->assertNull((new TicketMailTransportGuard)->assertDeliveryCapable());
        }
    }
}
