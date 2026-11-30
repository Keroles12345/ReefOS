<?php

namespace Tests\Feature;

use App\Support\TicketMailTransportGuard;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Tests\TestCase;

class MailSmtpConfigurationTest extends TestCase
{
    public function test_mail_encryption_tls_maps_to_required_starttls(): void
    {
        $smtp = config('mail.mailers.smtp');

        $this->assertNull($smtp['scheme']);
        $this->assertTrue($smtp['require_tls']);
    }

    public function test_tls_configuration_is_accepted_by_the_delivery_guard(): void
    {
        Config::set('mail.default', 'smtp');
        Config::set('mail.mailers.smtp', [
            'transport' => 'smtp',
            'scheme' => null,
            'require_tls' => true,
            'host' => 'smtp.gmail.com',
            'port' => 587,
            'username' => '',
            'password' => '',
        ]);

        $this->assertNull((new TicketMailTransportGuard)->assertDeliveryCapable());
    }

    public function test_smtp_connection_command_opens_and_closes_without_sending_mail(): void
    {
        Config::set('mail.default', 'smtp');
        Config::set('mail.mailers.smtp', [
            'transport' => 'smtp',
            'scheme' => 'smtp',
            'require_tls' => true,
            'host' => 'smtp.gmail.com',
            'port' => 587,
            'username' => 'test-user',
            'password' => 'test-password',
        ]);
        Config::set('mail.from.address', 'test-sender');

        $transport = Mockery::mock(SmtpTransport::class);
        $transport->shouldReceive('start')->once();
        $transport->shouldReceive('stop')->once();

        $mailer = Mockery::mock();
        $mailer->shouldReceive('getSymfonyTransport')->once()->andReturn($transport);

        Mail::shouldReceive('mailer')->once()->with('smtp')->andReturn($mailer);

        $this->artisan('mail:check-smtp')
            ->expectsOutput('SMTP connection and TLS negotiation succeeded. No email was sent.')
            ->assertExitCode(0);
    }

    public function test_connection_is_not_attempted_when_credentials_or_sender_are_missing(): void
    {
        Config::set('mail.default', 'smtp');
        Config::set('mail.mailers.smtp', [
            'transport' => 'smtp',
            'scheme' => 'smtp',
            'require_tls' => true,
            'host' => 'smtp.gmail.com',
            'port' => 587,
        ]);
        Config::set('mail.from.address', '');

        Mail::shouldReceive('mailer')->never();

        $this->artisan('mail:check-smtp')
            ->expectsOutput('Set SMTP credentials and a valid sender address securely before connecting. No connection was made.')
            ->assertExitCode(1);
    }

    public function test_connection_command_rejects_non_delivery_mailers_without_sending(): void
    {
        Config::set('mail.default', 'array');
        Config::set('mail.mailers.array', ['transport' => 'array']);

        $this->artisan('mail:check-smtp')
            ->expectsOutput('The configured mailer is not a secure delivery transport.')
            ->assertExitCode(1);
    }

    public function test_configuration_only_mode_reports_no_secrets_and_does_not_connect(): void
    {
        Config::set('mail.default', 'smtp');
        Config::set('mail.mailers.smtp', [
            'transport' => 'smtp',
            'scheme' => 'smtp',
            'require_tls' => true,
            'host' => 'smtp.gmail.com',
            'port' => 587,
            'username' => 'private-user',
            'password' => 'private-password',
        ]);
        Config::set('mail.from.address', 'private-sender');
        Config::set('queue.default', 'database');

        Mail::shouldReceive('mailer')->never();

        $this->artisan('mail:check-smtp', ['--config-only' => true])
            ->expectsOutput('Mailer: smtp; SMTP: smtp.gmail.com:587; TLS required: yes; credentials configured: yes; sender configured: yes; queue: database.')
            ->expectsOutput('No SMTP connection attempted; no email was sent.')
            ->doesntExpectOutput('private-user')
            ->doesntExpectOutput('private-password')
            ->doesntExpectOutput('private-sender')
            ->assertExitCode(0);
    }
}
