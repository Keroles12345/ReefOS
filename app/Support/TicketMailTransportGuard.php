<?php

namespace App\Support;

use RuntimeException;

class TicketMailTransportGuard
{
    private const DELIVERY_TRANSPORTS = [
        'mailgun',
        'postmark',
        'resend',
        'sendmail',
        'ses',
        'ses-v2',
        'smtp',
    ];

    private const COMPOSITE_TRANSPORTS = ['failover', 'roundrobin'];

    public function assertDeliveryCapable(): void
    {
        $defaultMailer = config('mail.default');

        if (! is_string($defaultMailer) || $this->usesNonDeliveryTransport($defaultMailer)) {
            throw new RuntimeException('A delivery-capable mail transport is not configured.');
        }
    }

    private function usesNonDeliveryTransport(string $mailerName, array $visited = []): bool
    {
        if (in_array($mailerName, $visited, true)) {
            return true;
        }

        $visited[] = $mailerName;
        $mailer = config("mail.mailers.{$mailerName}");

        if (! is_array($mailer)) {
            return true;
        }

        $transport = $mailer['transport'] ?? null;

        if (! is_string($transport)) {
            return true;
        }

        if (! in_array($transport, self::COMPOSITE_TRANSPORTS, true)) {
            return ! in_array($transport, self::DELIVERY_TRANSPORTS, true)
                || ($transport === 'smtp' && ! $this->usesSecureSmtp($mailer));
        }

        $nestedMailers = $mailer['mailers'] ?? null;

        if (! is_array($nestedMailers) || $nestedMailers === []) {
            return true;
        }

        foreach ($nestedMailers as $nestedMailer) {
            if (
                ! is_string($nestedMailer)
                || $this->usesNonDeliveryTransport($nestedMailer, $visited)
            ) {
                return true;
            }
        }

        return false;
    }

    private function usesSecureSmtp(array $mailer): bool
    {
        $scheme = $mailer['scheme'] ?? null;

        if ($scheme === null || $scheme === '') {
            $scheme = (int) ($mailer['port'] ?? 0) === 465 ? 'smtps' : 'smtp';
        }

        return $scheme === 'smtps'
            || ($scheme === 'smtp' && filter_var($mailer['require_tls'] ?? false, FILTER_VALIDATE_BOOLEAN));
    }
}
