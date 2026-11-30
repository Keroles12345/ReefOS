<?php

namespace Tests\Feature;

use App\Models\Ticket;
use App\Models\User;
use App\Notifications\CustomerTicketNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class TicketEmailWorkflowTest extends TestCase
{
    public function test_customer_notification_contains_the_public_token_ticket_link_and_sends_synchronously(): void
    {
        $notification = new CustomerTicketNotification('HST-2026-000001', 'private-ticket-token');
        $mail = $notification->toMail((object) []);

        $this->assertNotInstanceOf(ShouldQueue::class, $notification);
        $this->assertSame(route('operation.ticket', 'private-ticket-token'), $mail->actionUrl);
        $this->assertSame(__('عرض التذكرة'), $mail->actionText);
    }

    public function test_ticket_download_page_waits_for_a_manual_click_without_auto_download_or_redirect(): void
    {
        $staff = new User;
        $staff->name = 'Ticket Staff';
        $staff->email = 'ticket-staff@example.test';
        Auth::shouldUse('staff');
        $this->actingAs($staff, 'staff');

        $ticket = new Ticket;
        $ticket->ticket_code = 'HST-2026-000001';

        $html = view('staff.Operations.ticket-download', [
            'ticket' => $ticket,
            'pdfUrl' => '/ticket/1/pdf',
        ])->render();

        $this->assertMatchesRegularExpression('/id="ticket-countdown"[^>]*>5<\/span>/', $html);
        $this->assertStringContainsString('href="/ticket/1/pdf"', $html);
        $this->assertStringContainsString("secondsRemaining = 5", $html);
        $this->assertStringNotContainsString('downloadTicket();', $html);
        $this->assertStringNotContainsString('window.location.assign', $html);
        $this->assertStringNotContainsString('link.click()', $html);
    }
}
