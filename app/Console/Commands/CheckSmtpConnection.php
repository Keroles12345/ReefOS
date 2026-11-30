<?php

namespace App\Console\Commands;

use App\Support\TicketMailTransportGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;

class CheckSmtpConnection extends Command
{
    protected $signature = 'mail:check-smtp {--config-only : Validate settings without connecting}';

    protected $description = 'Check SMTP connectivity and TLS without sending email';

    public function handle(TicketMailTransportGuard $transportGuard): int
    {
        $smtp = config('mail.mailers.smtp');
        $credentialsConfigured = filled($smtp['username'] ?? null) && filled($smtp['password'] ?? null);
        $fromConfigured = filled(config('mail.from.address'));
        $tlsConfigured = ($smtp['scheme'] ?? null) === 'smtps'
            || filter_var($smtp['require_tls'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $this->line(sprintf(
            'Mailer: %s; SMTP: %s:%s; TLS required: %s; credentials configured: %s; sender configured: %s; queue: %s.',
            config('mail.default'),
            $smtp['host'] ?? 'unset',
            $smtp['port'] ?? 'unset',
            $tlsConfigured ? 'yes' : 'no',
            $credentialsConfigured ? 'yes' : 'no',
            $fromConfigured ? 'yes' : 'no',
            config('queue.default'),
        ));

        try {
            $transportGuard->assertDeliveryCapable();
        } catch (RuntimeException) {
            $this->error('The configured mailer is not a secure delivery transport.');

            return self::FAILURE;
        }

        if ($this->option('config-only')) {
            $this->info('No SMTP connection attempted; no email was sent.');

            return self::SUCCESS;
        }

        if (! $credentialsConfigured || ! $fromConfigured) {
            $this->error('Set SMTP credentials and a valid sender address securely before connecting. No connection was made.');

            return self::FAILURE;
        }

        $transport = Mail::mailer('smtp')->getSymfonyTransport();

        if (! $transport instanceof SmtpTransport) {
            $this->error('The configured SMTP mailer does not use an SMTP transport.');

            return self::FAILURE;
        }

        try {
            $transport->start();
            $transport->stop();
        } catch (TransportExceptionInterface $exception) {
            Log::warning('SMTP connectivity check failed.', [
                'exception' => get_class($exception),
            ]);
            $this->error('SMTP connection or authentication failed; error details were withheld.');

            return self::FAILURE;
        }

        $this->info('SMTP connection and TLS negotiation succeeded. No email was sent.');

        return self::SUCCESS;
    }
}
