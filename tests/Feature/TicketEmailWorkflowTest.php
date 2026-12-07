<?php

namespace Tests\Feature;

use App\Models\Ticket;
use App\Models\User;
use App\Models\operations;
use App\Notifications\CustomerTicketNotification;
use Barryvdh\DomPDF\Facade\Pdf;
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

    public function test_single_ticket_pdf_contains_one_compact_ticket_with_a_company_logo(): void
    {
        $operation = new operations;
        $operation->booking_id = 'HST-2026-000001';
        $operation->trip_name = 'Red Sea Tour';
        $operation->adults = 2;
        $operation->children = 0;
        $operation->infants = 0;
        $operation->without_transfer = true;
        $operation->amount_paid = 0;
        $operation->amount_remaining = 100;
        $operation->setRelation('currency', null);
        $operation->setRelation('tripHotel', null);

        $ticket = new Ticket;
        $ticket->ticket_code = 'HST-2026-000001';
        $ticket->setRelation('operation', $operation);

        $viewData = ['ticketCards' => [$this->ticketCard($ticket, 'ReefOS Travel')]];
        $html = view('staff.Operations.ticket-pdf', $viewData)->render();
        $pdf = Pdf::loadView('staff.Operations.ticket-pdf', $viewData)
            ->setPaper('A4', 'portrait')
            ->output();

        $this->assertSame(1, substr_count($html, 'class="ticket-card"'));
        $this->assertSame(1, substr_count($html, 'alt="ReefOS Travel"'));
        $this->assertStringContainsString('width: 86px; height: 86px;', $html);
        $this->assertStringContainsString('margin: 3mm;', $html);
        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page\b/', $pdf));
    }

    public function test_bulk_ticket_pdf_contains_each_selected_ticket_once_and_fits_three_per_page(): void
    {
        $ticketCards = [];
        for ($index = 1; $index <= 4; $index++) {
            $operation = new operations;
            $operation->booking_id = 'BOOK-'.str_pad((string) $index, 4, '0', STR_PAD_LEFT);
            $operation->trip_name = 'Red Sea Tour';
            $operation->adults = 1;
            $operation->children = 0;
            $operation->infants = 0;
            $operation->without_transfer = true;
            $operation->amount_paid = 0;
            $operation->amount_remaining = 100;
            $operation->setRelation('currency', null);
            $operation->setRelation('tripHotel', null);

            $ticket = new Ticket;
            $ticket->ticket_code = 'TICKET-'.$index;
            $ticket->setRelation('operation', $operation);
            $ticketCards[] = $this->ticketCard($ticket, 'ReefOS Travel');
        }

        $viewData = ['ticketCards' => $ticketCards];
        $html = view('staff.Operations.ticket-pdf', $viewData)->render();
        $pdf = Pdf::loadView('staff.Operations.ticket-pdf', $viewData)
            ->setPaper('A4', 'portrait')
            ->output();

        $this->assertSame(4, substr_count($html, 'class="ticket-card"'));
        $this->assertStringContainsString('width: 86px; height: 86px;', $html);
        foreach (range(1, 4) as $index) {
            $this->assertSame(2, substr_count($html, 'BOOK-'.str_pad((string) $index, 4, '0', STR_PAD_LEFT)));
        }
        $this->assertSame(2, preg_match_all('/\/Type\s*\/Page\b/', $pdf));
    }

    private function ticketCard(Ticket $ticket, string $companyName): array
    {
        return [
            'ticket' => $ticket,
            'qrCode' => base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>'),
            'companyName' => $companyName,
            'companyLogo' => 'data:image/png;base64,'.base64_encode(file_get_contents(public_path('images/reefos-logo.png'))),
        ];
    }
}
