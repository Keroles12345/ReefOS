@php
  $statusLabels = [
    'pending' => __('قيد الانتظار'),
    'confirmed' => __('مؤكد'),
    'paid' => __('مدفوع'),
    'refunded' => __('مسترد'),
    'cancelled' => __('ملغى'),
    'canceled' => __('ملغى'),
    'cancel' => __('ملغى'),
    'complete' => __('مكتمل'),
    'completed' => __('مكتمل'),
    'failed' => __('فشل'),
    'unknown' => __('غير معروف'),
  ];
  $statusLabel = static function ($value) use ($statusLabels): string {
    $status = trim((string) $value);
    return $status === '' ? '—' : ($statusLabels[strtolower($status)] ?? $status);
  };
@endphp
@forelse($bookings as $booking)
  @php
    $bookingCurrencyCode = data_get($booking, 'currency_code') ?: __('عملة غير محددة');
    $bookingCurrency = data_get($booking, 'currency_symbol') ?: $bookingCurrencyCode;
  @endphp
  <tr>
    <td>{{ data_get($booking, 'booking_id', '—') }}</td>
    <td>{{ data_get($booking, 'customer_name') ?: '—' }}</td>
    <td>{{ data_get($booking, 'trip_name') ?: '—' }}</td>
    <td>{{ data_get($booking, 'trip_date') ?: '—' }}</td>
    <td><div class="passenger-counts"><span>{{ __('البالغون') }}: {{ number_format((int) data_get($booking, 'adults', 0)) }}</span><span>{{ __('الأطفال') }}: {{ number_format((int) data_get($booking, 'children', 0)) }}</span><span>{{ __('الرضع') }}: {{ number_format((int) data_get($booking, 'infants', 0)) }}</span></div></td>
    <td>{{ $bookingCurrencyCode }}</td>
    <td class="amount">{{ number_format((float) data_get($booking, 'amount_total', 0), 2) }} {{ $bookingCurrency }}</td>
    <td class="amount">{{ number_format((float) data_get($booking, 'amount_paid', 0), 2) }} {{ $bookingCurrency }}</td>
    <td class="amount">{{ number_format((float) data_get($booking, 'amount_remaining', 0), 2) }} {{ $bookingCurrency }}</td>
    <td>{{ $statusLabel(data_get($booking, 'booking_status')) }}</td>
    <td>{{ $statusLabel(data_get($booking, 'status_payment')) }}</td>
    <td>{{ $statusLabel(data_get($booking, 'operation_status')) }}</td>
  </tr>
@empty
  <tr><td class="empty-state" colspan="12">{{ __('لا توجد حجوزات لهذه الشركة.') }}</td></tr>
@endforelse
