
    <!-- Header -->


    <style>
        @page {
            size: A4 portrait;
            margin: 3mm;
        }

        * {
            box-sizing: border-box;
        }

        body {
            font-family: DejaVu Sans, sans-serif;
            margin: 0;
            padding: 0;
            background: #eef1f4;
            color: #17324a;
        }

        .wrapper {
            width: 100%;
            max-width: 204mm;
            margin: auto;
        }

        .ticket-copy {
            page-break-inside: avoid;
            margin-bottom: 2mm;
        }

        .ticket-card {
            display: table;
            width: 100%;
            height: 76mm;
            max-height: 76mm;
            table-layout: fixed;
            background: #ffffff;
            border-radius: 10px;
            box-shadow: 0 3px 10px rgba(0, 0, 0, 0.08);
            border: 1px solid #e2e8f0;
            overflow: hidden;
            margin-bottom: 0;
            page-break-inside: avoid;
        }

        .ticket-row {
            display: table-row;
        }

        /* DomPDF doesn't support linear-gradient(), so use a solid color.
           Pass $backgroundImage (base64 data URI) to layer a real photo on top. */
        .photo-panel {
            display: table-cell;
            width: 23%;
            vertical-align: bottom;
            position: relative;
            background-color: #0f5f89;
            @if(!empty($backgroundImage))
            background-image: url("{{ $backgroundImage }}");
            background-size: cover;
            background-position: center;
            @endif
            padding: 7mm 4mm 4mm;
            height: 76mm;
        }

        .brand-logo { position: absolute; top: 3mm; left: 3mm; right: 3mm; padding: 2mm; border-radius: 4px; background: #ffffff; color: #17324a; }
        .brand-logo img { display: block; width: 34mm; max-width: 100%; height: 10mm; object-fit: contain; object-position: left center; margin-bottom: 1mm; }
        .brand-logo .brand-name { font-size: 9px; font-weight: bold; letter-spacing: 0.2px; }
        .brand-logo .brand-tagline { font-size: 6px; letter-spacing: 0.5px; text-transform: uppercase; opacity: 0.85; margin-top: 1mm; }

        .info-panel {
            display: table-cell;
            width: 42%;
            vertical-align: top;
            padding: 4mm 4mm 3mm;
            border-right: 2px dashed #cbd5e0;
        }

        .eyebrow { font-size: 9px; font-weight: bold; letter-spacing: 1px; color: #0b6e99; text-transform: uppercase; margin-bottom: 3px; }
        .trip-title { font-size: 13px; font-weight: bold; color: #0f2e4a; margin: 0 0 2px; line-height: 1.15; }
        .trip-subtitle { font-size: 7px; color: #7c8a9a; margin-bottom: 4px; }

        .detail-rows { display: table; width: 100%; }
        .detail-row { display: table-row; }
        .detail-icon-cell { display: table-cell; width: 16px; padding: 2px 0; vertical-align: top; }
        .detail-text-cell { display: table-cell; padding: 2px 0 2px 4px; vertical-align: top; }
        .detail-label { display: block; font-size: 6px; color: #8a94a3; text-transform: uppercase; letter-spacing: 0.3px; }
        .detail-value { font-size: 8px; font-weight: bold; color: #17324a; }

        .enjoy-banner { margin-top: 3px; background: #eef6fb; border-radius: 8px; padding: 3px 6px; font-size: 7px; font-weight: bold; color: #0b6e99; text-align: center; }
        .enjoy-banner img { vertical-align: middle; margin-right: 4px; }

        .meta-panel { display: table-cell; width: 20%; vertical-align: top; padding: 4mm 2mm 3mm; }
        .meta-block { margin-bottom: 4px; }
        .meta-label { font-size: 6px; color: #8a94a3; text-transform: uppercase; letter-spacing: 0.3px; margin-bottom: 1px; }
        .meta-value { font-size: 8px; font-weight: bold; color: #0b6e99; word-wrap: break-word; }

        .qr-panel { display: table-cell; width: 15%; vertical-align: middle; text-align: center; background: #eaf3fa; padding: 4px; position: relative; }
        .qr-eyebrow { font-size: 8px; font-weight: bold; letter-spacing: 0.3px; color: #0b6e99; text-transform: uppercase; margin-bottom: 4px; }
        .qr-frame { display: inline-block; background: #ffffff; padding: 4px; border-radius: 6px; }
        .qr-frame img { display: block; width: 86px; height: 86px; }
        .qr-code-text { margin-top: 3px; font-size: 7px; font-weight: bold; color: #17324a; letter-spacing: 0.2px; word-break: break-all; }

        .notch { position: absolute; width: 14px; height: 14px; background: #eef1f4; border-radius: 50%; z-index: 2; }
        .notch-top { top: -7px; left: -7px; }
        .notch-bottom { bottom: -7px; left: -7px; }

        .footer-note { text-align: center; font-size: 5px; line-height: 1.05; color: #8a94a3; margin-top: 0; }
    </style>


<body>

<div class="wrapper">

    @foreach($ticketCards as $ticketCard)
    @php
        $ticket = $ticketCard['ticket'];
        $qrCode = $ticketCard['qrCode'];
        $companyName = $ticketCard['companyName'];
        $companyLogo = $ticketCard['companyLogo'];
        $operation = $ticket->operation;
        $ticketSerial = $operation->booking_id ?? '—';
        $pickupLocation = trim((string) ($operation->custom_hotel_name
            ?: ($operation->tripHotel?->hotel?->name ?? '')));
        $hasTransfer = ! (bool) ($operation->without_transfer ?? false) && $pickupLocation !== '';
        $pickupTimeValue = $operation->time_pickup
            ?: ($operation->tripHotel?->pickup_time ?: $operation->trip_time);
        $pickupTime = $pickupTimeValue
            ? \Carbon\Carbon::parse($pickupTimeValue)->format('h:i A')
            : '';
        $currencyLabel = $operation->currency?->code ?: ($operation->currency?->symbol ?? '');
        $tripDate = $operation->trip_date
            ? \Carbon\Carbon::parse($operation->trip_date)->format('d M Y')
            : '';
        $tripTime = $operation->trip_time
            ? \Carbon\Carbon::parse($operation->trip_time)->format('h:i A')
            : '';

        $guestsParts = [];
        $guestsParts[] = $operation->adults . ' Adult' . ($operation->adults > 1 ? 's' : '');
        if ($operation->children > 0) {
            $guestsParts[] = $operation->children . ' Child' . ($operation->children > 1 ? 'ren' : '');
        }
        if ($operation->infants > 0) {
            $guestsParts[] = $operation->infants . ' Infant' . ($operation->infants > 1 ? 's' : '');
        }
        $guestsText = implode(', ', $guestsParts);
    @endphp
    <div class="ticket-copy" @if($loop->iteration % 3 === 0 && ! $loop->last) style="page-break-after: always;" @endif>
    <div class="ticket-card">
        <div class="ticket-row">

            {{-- Left: destination photo + brand --}}
            <div class="photo-panel">
                <div class="brand-logo">
                    @if(!empty($companyLogo))
                        <img src="{{ $companyLogo }}" alt="{{ $companyName }}">
                    @else
                        <div class="palm-icon"></div>
                    @endif
                    <div class="brand-name">{{ $companyName ?? 'ReefOS' }}</div>
                    <div class="brand-tagline">Explore the World</div>
                </div>
            </div>

            {{-- Middle: trip details --}}
            <div class="info-panel">
                <div class="eyebrow">Tour Ticket</div>
                <div class="trip-title">{{ $ticket->operation->trip_name ?? 'Hurghada Speed Trip' }}</div>
                <div class="trip-subtitle">Discover the beauty of the Red Sea</div>

                <div class="detail-rows">
                    <div class="detail-row">
                        <div class="detail-icon-cell">
                            <img src="data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNCAyNCIgd2lkdGg9IjE4IiBoZWlnaHQ9IjE4IiBmaWxsPSJub25lIiBzdHJva2U9IiMwYjZlOTkiIHN0cm9rZS13aWR0aD0iMiIgc3Ryb2tlLWxpbmVjYXA9InJvdW5kIiBzdHJva2UtbGluZWpvaW49InJvdW5kIj48cmVjdCB4PSIzIiB5PSI0IiB3aWR0aD0iMTgiIGhlaWdodD0iMTgiIHJ4PSIyIi8+PGxpbmUgeDE9IjE2IiB5MT0iMiIgeDI9IjE2IiB5Mj0iNiIvPjxsaW5lIHgxPSI4IiB5MT0iMiIgeDI9IjgiIHkyPSI2Ii8+PGxpbmUgeDE9IjMiIHkxPSIxMCIgeDI9IjIxIiB5Mj0iMTAiLz48L3N2Zz4=" width="16" height="16" alt="">
                        </div>
                        <div class="detail-text-cell">
                            <span class="detail-label">Date</span>
                            <span class="detail-value">{{ $tripDate }}</span>
                        </div>
                    </div>
                    <div class="detail-row">
                        <div class="detail-icon-cell">
                            <img src="data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNCAyNCIgd2lkdGg9IjE4IiBoZWlnaHQ9IjE4IiBmaWxsPSJub25lIiBzdHJva2U9IiMwYjZlOTkiIHN0cm9rZS13aWR0aD0iMiIgc3Ryb2tlLWxpbmVjYXA9InJvdW5kIiBzdHJva2UtbGluZWpvaW49InJvdW5kIj48Y2lyY2xlIGN4PSIxMiIgY3k9IjEyIiByPSI5Ii8+PHBvbHlsaW5lIHBvaW50cz0iMTIgNyAxMiAxMiAxNS41IDE0Ii8+PC9zdmc+" width="16" height="16" alt="">
                        </div>
                        <div class="detail-text-cell">
                            <span class="detail-label">Time</span>
                            <span class="detail-value">{{ $tripTime }}</span>
                        </div>
                    </div>
                    <div class="detail-row">
                        <div class="detail-icon-cell">
                            <img src="data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNCAyNCIgd2lkdGg9IjE4IiBoZWlnaHQ9IjE4IiBmaWxsPSJub25lIiBzdHJva2U9IiMwYjZlOTkiIHN0cm9rZS13aWR0aD0iMiIgc3Ryb2tlLWxpbmVjYXA9InJvdW5kIiBzdHJva2UtbGluZWpvaW49InJvdW5kIj48cGF0aCBkPSJNMjEgMTBjMCA2LTkgMTItOSAxMnMtOS02LTktMTJhOSA5IDAgMCAxIDE4IDB6Ii8+PGNpcmNsZSBjeD0iMTIiIGN5PSIxMCIgcj0iMyIvPjwvc3ZnPg==" width="16" height="16" alt="">
                        </div>
                        <div class="detail-text-cell">
                            <span class="detail-label">Location</span>
                            <span class="detail-value">{{ $ticket->operation->location ?? 'Hurghada Marina' }}</span>
                        </div>
                    </div>
                    <div class="detail-row">
                        <div class="detail-icon-cell">
                            <img src="data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNCAyNCIgd2lkdGg9IjE4IiBoZWlnaHQ9IjE4IiBmaWxsPSJub25lIiBzdHJva2U9IiMwYjZlOTkiIHN0cm9rZS13aWR0aD0iMiIgc3Ryb2tlLWxpbmVjYXA9InJvdW5kIiBzdHJva2UtbGluZWpvaW49InJvdW5kIj48cGF0aCBkPSJNMTcgMjF2LTJhNCA0IDAgMCAwLTQtNEg1YTQgNCAwIDAgMC00IDR2MiIvPjxjaXJjbGUgY3g9IjkiIGN5PSI3IiByPSI0Ii8+PHBhdGggZD0iTTIzIDIxdi0yYTQgNCAwIDAgMC0zLTMuODciLz48cGF0aCBkPSJNMTYgMy4xM2E0IDQgMCAwIDEgMCA3Ljc1Ii8+PC9zdmc+" width="16" height="16" alt="">
                        </div>
                        <div class="detail-text-cell">
                            <span class="detail-label">Guests</span>
                            <span class="detail-value">{{ $guestsText }}</span>
                        </div>
                    </div>
                </div>

                <div class="enjoy-banner">
                    <img src="data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNCAyNCIgd2lkdGg9IjE2IiBoZWlnaHQ9IjE2IiBmaWxsPSJub25lIiBzdHJva2U9IiMwYjZlOTkiIHN0cm9rZS13aWR0aD0iMiIgc3Ryb2tlLWxpbmVjYXA9InJvdW5kIiBzdHJva2UtbGluZWpvaW49InJvdW5kIj48cGF0aCBkPSJNMiAyMGEyLjQgMi40IDAgMCAwIDIgMSAyLjQgMi40IDAgMCAwIDItMSAyLjQgMi40IDAgMCAxIDItMSAyLjQgMi40IDAgMCAxIDIgMSAyLjQgMi40IDAgMCAwIDIgMSAyLjQgMi40IDAgMCAwIDItMSAyLjQgMi40IDAgMCAxIDItMSAyLjQgMi40IDAgMCAxIDIgMSAyLjQgMi40IDAgMCAwIDIgMSAyLjQgMi40IDAgMCAwIDItMSIvPjxwYXRoIGQ9Ik00IDE4bC0xLTRoMThsLTIgNCIvPjxwYXRoIGQ9Ik01IDE0bDEtOGg2djgiLz48cGF0aCBkPSJNMTIgNmg1bDMgOCIvPjwvc3ZnPg==" width="14" height="14" alt="">
                    Enjoy your trip!
                </div>
            </div>

            {{-- Booking meta --}}
            <div class="meta-panel">
                <div class="meta-block">
                    <div class="meta-label">Booking No.</div>
                    <div class="meta-value">{{ $ticketSerial }}</div>
                </div>
                <div class="meta-block">
                    <div class="meta-label">Company</div>
                    <div class="meta-value">{{ $companyName ?? 'Sun Travel' }}</div>
                </div>
                <div class="meta-block">
                    <div class="meta-label">Trip</div>
                    <div class="meta-value">{{ $ticket->operation->trip_name ?? 'Hurghada Speed Trip' }}</div>
                </div>
                <div class="meta-block">
                    <div class="meta-label">Paid</div>
                    <div class="meta-value">{{ number_format((float) $operation->amount_paid, 2, '.', ',') }} {{ $currencyLabel }}</div>
                </div>
                <div class="meta-block">
                    <div class="meta-label">Remaining</div>
                    <div class="meta-value">{{ number_format((float) $operation->amount_remaining, 2, '.', ',') }} {{ $currencyLabel }}</div>
                </div>
            </div>

            {{-- Right: QR code --}}
            <div class="qr-panel">
                <div class="notch notch-top"></div>

                <div class="qr-eyebrow">Scan to Verify</div>
                <div class="qr-frame">
                    <img src="data:image/svg+xml;base64,{{ $qrCode }}" alt="Ticket verification QR code">
                </div>
                <div class="qr-code-text">{{ $ticketSerial }}</div>

                <div class="notch notch-bottom"></div>
            </div>

        </div>
    </div>

    <div class="footer-note">
        <strong>Transfer:</strong> {{ $hasTransfer ? 'Yes' : 'No' }}
        @if($hasTransfer)
            &nbsp;|&nbsp; <strong>Pickup:</strong> {{ $pickupLocation }}
            &nbsp;|&nbsp; <strong>Pickup time:</strong> {{ $pickupTime ?: '—' }}
        @endif
    </div>
    <div class="footer-note">Please keep this ticket and show it when requested.</div>
    </div>
    @endforeach

</div>


