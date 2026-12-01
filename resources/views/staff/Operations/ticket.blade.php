

    <style>
        body {
            margin: 0;
            padding: 24px;
            background: #f1f5f9;
            color: #0f172a;
            font-family: Arial, sans-serif;
        }

        .ticket {
            width: min(100%, 620px);
            margin: 0 auto;
            padding: 28px;
            box-sizing: border-box;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 14px;
            box-shadow: 0 12px 30px rgba(15, 23, 42, 0.10);
        }

        .header {
            text-align: center;
            border-bottom: 3px solid #0891b2;
            padding-bottom: 18px;
            margin-bottom: 18px;
        }

        .header h1 {
            margin: 0 0 8px;
            color: #075985;
            font-size: 24px;
        }

        .ticket-code {
            font-weight: bold;
            color: #334155;
        }

  .status {
    margin-bottom: 18px;
    padding: 10px 14px;
    border-radius: 8px;
    font-weight: bold;
    text-align: center;
}

.status.active {
    background: #dcfce7;
    color: #166534;
}

.status.inactive {
    background: #fee2e2;
    color: #991b1b;
}
        .row {
            display: flex;
            justify-content: space-between;
            gap: 16px;
            padding: 11px 0;
            border-bottom: 1px solid #e2e8f0;
        }

        .label {
            font-weight: bold;
            color: #475569;
        }

        .qr {
            margin-top: 26px;
            text-align: center;
        }

        .qr img {
            display: block;
            width: 200px;
            height: 200px;
            margin: 0 auto 10px;
        }

        .qr p {
            margin: 0;
            color: #64748b;
            font-size: 13px;
        }
    </style>


    <main class="ticket">
        @php
            $operation = $ticket->operation;
            $ticketSerial = $operation->booking_id ?? '—';
            $pickupLocation = trim((string) ($operation->custom_hotel_name
                ?: ($operation->tripHotel?->hotel?->name ?? '')));
            $pickupTimeValue = $operation->time_pickup
                ?: ($operation->tripHotel?->pickup_time ?: $operation->trip_time);
            $pickupTime = $pickupTimeValue
                ? \Carbon\Carbon::parse($pickupTimeValue)->format('h:i A')
                : '—';
            $currencyLabel = $operation->currency?->code ?: ($operation->currency?->symbol ?? '');
        @endphp
        <header class="header">
            <h1>HURGHADA SPEED TRIP</h1>
            <div class="ticket-code">Booking: {{ $ticketSerial }}</div>
        </header>
<div class="status {{ strtolower($ticket->status) === 'active' ? 'active' : 'inactive' }}">
    Ticket status: {{ ucfirst($ticket->status) }}
</div>

        <div class="row">
            <span class="label">Operation ID</span>
            <span>{{ $operation->id }}</span>
        </div>
        <div class="row">
            <span class="label">Trip date</span>
            <span>{{ $operation->trip_date }}</span>
        </div>
        <div class="row">
            <span class="label">Trip time</span>
            <span>{{ $operation->trip_time }}</span>
        </div>
        <div class="row">
            <span class="label">Adults</span>
            <span>{{ $operation->adults }}</span>
        </div>
        <div class="row">
            <span class="label">Children</span>
            <span>{{ $operation->children }}</span>
        </div>
        <div class="row">
            <span class="label">Infants</span>
            <span>{{ $operation->infants }}</span>
        </div>
        <div class="row">
            <span class="label">Total</span>
            <span>{{ number_format((float) $operation->amount_total, 2, '.', ',') }} {{ $currencyLabel }}</span>
        </div>
        <div class="row">
            <span class="label">Paid</span>
            <span>{{ number_format((float) $operation->amount_paid, 2, '.', ',') }} {{ $currencyLabel }}</span>
        </div>
        <div class="row">
            <span class="label">Remaining</span>
            <span>{{ number_format((float) $operation->amount_remaining, 2, '.', ',') }} {{ $currencyLabel }}</span>
        </div>
        <div class="row">
            <span class="label">Transfer</span>
            <span>{{ $pickupLocation !== '' ? 'Yes' : 'No' }}</span>
        </div>
        @if($pickupLocation !== '')
            <div class="row">
                <span class="label">Pickup location</span>
                <span>{{ $pickupLocation }}</span>
            </div>
            <div class="row">
                <span class="label">Pickup time</span>
                <span>{{ $pickupTime }}</span>
            </div>
        @endif

        <div class="qr">
            <img src="data:image/svg+xml;base64,{{ $qrCode }}" alt="Ticket verification QR code">
            <p>Scan this QR code to verify the ticket.</p>
        </div>
    </main>

