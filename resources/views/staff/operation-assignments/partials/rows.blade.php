@php
    $seenOperationIds = $previousOperationId ? [(int) $previousOperationId] : [];
@endphp
@foreach($assignments as $assignment)
    @php
        $isFirstAssignment = !in_array((int) $assignment->operation_id, $seenOperationIds, true);
        $isExternalOperation = in_array((int) $assignment->operation_id, $externalOperationIds, true);
    @endphp
    @php
        $operationAmount = (float) $assignment->totalamount;
        $operationBaseAmount = (float) $assignment->amount_total;
        $paidRatio = $operationBaseAmount > 0
            ? min(max((float) $assignment->amount_paid / $operationBaseAmount, 0), 1)
            : 0;
        $paidAmount = round($operationAmount * $paidRatio, 2);
        $remainingAmount = round($operationAmount - $paidAmount, 2);
    @endphp
    @if($isFirstAssignment)
        @php
            $seenOperationIds[] = (int) $assignment->operation_id;
        @endphp
    @endif
    <tr class="hover:bg-slate-50/70">
        <td class="px-5 py-4">
            @if($isFirstAssignment && !$assignment->accounting_entry_id && $assignment->operation_status === 'complete' && (float) $assignment->totalamount > 0)
                <input class="operation-checkbox rounded border-slate-300 text-teal-700 focus:ring-teal-600" type="checkbox" form="accounting-form" name="operation_ids[]" value="{{ $assignment->operation_id }}" aria-label="تحديد العملية {{ $assignment->booking_id }}">
            @elseif(!$isFirstAssignment)
                <span class="text-xs text-slate-400">—</span>
            @endif
        </td>
        <td class="px-5 py-4">
            <div class="min-w-[230px] max-w-sm">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-md bg-slate-100 px-2 py-1 text-xs font-bold tabular-nums text-slate-700">#{{ $assignment->booking_id }}</span>
                    @if($assignment->operation?->trip?->name)
                        <span class="rounded-full bg-cyan-50 px-2.5 py-1 text-[11px] font-bold text-cyan-800 ring-1 ring-cyan-100">{{ $assignment->operation->trip->name }}</span>
                    @endif
                </div>
                <div class="mt-2.5 space-y-1.5 text-xs text-slate-600">
                    <p class="flex gap-1.5"><span class="shrink-0 font-semibold text-slate-500">Guest:</span><span class="font-semibold text-slate-800">{{ $assignment->operation?->customer?->name ?? 'Customer not recorded' }}</span></p>
                    <p class="flex gap-1.5"><span class="shrink-0 font-semibold text-slate-500">Hotel:</span><span>{{ $assignment->operation?->custom_hotel_name ?: ($assignment->operation?->tripHotel?->hotel?->name ?? 'Hotel not recorded') }}</span></p>
                    <p class="text-slate-500">{{ \Illuminate\Support\Carbon::parse($assignment->trip_date)->format('M j, Y') }} · @if($assignment->operation?->without_transfer){{ __('No transfer') }}@else{{ __('Pickup') }} {{ $assignment->time_pickup ?: ($assignment->trip_time ?: '—') }}@endif</p>
                    <p class="font-medium text-slate-700">{{ (int) ($assignment->operation?->adults ?? 0) }} adults · {{ (int) ($assignment->operation?->children ?? 0) }} children · {{ (int) ($assignment->operation?->infants ?? 0) }} infants</p>
                </div>
            </div>
        </td>
        <td class="px-5 py-4"><span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $assignment->type === 'boat' ? 'bg-cyan-50 text-cyan-800' : 'bg-violet-50 text-violet-700' }}">{{ ucfirst($assignment->type) }}</span><span class="ms-2 font-medium text-slate-800">{{ $resourceNames[$assignment->type . ':' . $assignment->resource_id] ?? 'Resource #' . $assignment->resource_id }}</span>
            @if($isExternalOperation)<span class="mt-2 block w-fit rounded-full bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-800">مركب خارجي</span>@endif
        </td>
        <td class="px-5 py-4 text-slate-700">{{ $driverNames[$assignment->type][$assignment->driver_id] ?? 'Not assigned' }}</td>
        <td class="whitespace-nowrap px-5 py-4 text-slate-600">{{ $assignment->assign_date->format('M j, Y') }}</td>
        <td class="whitespace-nowrap px-5 py-4 text-right">
            <span class="block font-semibold text-slate-800">{{ number_format($operationAmount, 2) }} <span class="text-xs font-normal text-slate-500">EGP</span></span>
            <span class="mt-1 block text-xs text-emerald-700">مدفوع: {{ number_format($paidAmount, 2) }}</span>
            <span class="block text-xs text-amber-700">متبقي: {{ number_format($remainingAmount, 2) }}</span>
        </td>
        <td class="px-5 py-4">
            @if($assignment->accounting_entry_id)
                <span class="rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700">مرحّلة</span>
                <span class="mt-1 block text-xs text-slate-500">قيد #{{ $assignment->accounting_entry_id }}</span>
            @elseif(!$isFirstAssignment)
                <span class="text-xs text-slate-500">عملية واحدة — مورد متعدد</span>
            @elseif((float) $assignment->totalamount <= 0)
                <span class="text-xs text-rose-700">لا يوجد مبلغ للترحيل</span>
            @elseif($assignment->operation_status !== 'complete')
                <span class="text-xs text-slate-500">العملية غير مكتملة</span>
            @else
                <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-600">بانتظار المراجعة</span>
                @if($remainingAmount > 0)
                    <label class="mt-2 block text-[11px] font-semibold text-slate-600">
                        تحصيل عند التأكيد والترحيل
                        <input
                            type="number"
                            name="collected_amounts[{{ $assignment->operation_id }}]"
                            form="accounting-form"
                            value="0"
                            min="0"
                            max="{{ $remainingAmount }}"
                            step="0.01"
                            inputmode="decimal"
                            class="mt-1 block w-28 rounded-lg border-slate-300 text-sm text-slate-800 focus:border-teal-600 focus:ring-teal-600"
                        >
                    </label>
                @endif
            @endif
        </td>
        <td class="whitespace-nowrap px-5 py-4">
            @if($assignment->accounting_entry_id)
                <span class="text-xs text-slate-500">مقفلة بعد الترحيل</span>
            @else
                <div class="flex justify-end gap-2">
                    @systemPermission('operation_assignments', 'update')
                    <a href="{{ route('operation-assignments.edit', $assignment) }}" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:border-teal-500 hover:text-teal-700">Edit</a>
                    @endsystemPermission
                    @systemPermission('operation_assignments', 'delete')
                    <form method="POST" action="{{ route('operation-assignments.destroy', $assignment) }}" onsubmit="return confirm('Delete this assignment? This cannot be undone.')">@csrf @method('DELETE')<button class="rounded-lg border border-rose-200 px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-50">Delete</button></form>
                    @endsystemPermission
                </div>
            @endif
        </td>
    </tr>
@endforeach
