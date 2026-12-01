@extends('staff.main')

@section('title', 'تحميل التذكرة')

@section('body')
    <section dir="rtl" class="mx-auto flex min-h-[75vh] max-w-5xl items-center justify-center px-2 py-8 sm:px-6">
        <div class="w-full overflow-hidden rounded-[2rem] border border-slate-200 bg-white shadow-[0_24px_80px_-28px_rgba(15,23,42,0.28)]">
            <div class="relative overflow-hidden bg-gradient-to-l from-slate-950 via-cyan-950 to-teal-800 px-6 py-8 text-white sm:px-12 sm:py-10">
                <div class="absolute -left-12 -top-24 h-64 w-64 rounded-full bg-white/5"></div>
                <div class="absolute -bottom-32 right-1/3 h-64 w-64 rounded-full bg-teal-300/10 blur-2xl"></div>
                <div class="relative flex items-center gap-4">
                    <div class="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl border border-white/15 bg-white/10 shadow-lg backdrop-blur">
                        <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5M5 14v4.5A1.5 1.5 0 0 0 6.5 20h11a1.5 1.5 0 0 0 1.5-1.5V14"/>
                        </svg>
                    </div>
                    <div>
                        <p class="mb-1 text-sm font-semibold text-teal-100">اكتمل الحجز بنجاح</p>
                        <h1 class="text-2xl font-extrabold tracking-tight sm:text-3xl">تذكرتك جاهزة للتحميل</h1>
                    </div>
                </div>
            </div>

            <div class="grid gap-8 p-6 sm:p-10 md:grid-cols-[1fr_280px] md:items-center">
                <div>
                    @if(session('ticket_email_warning'))
                        <div class="mb-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm font-semibold text-amber-900" role="alert">
                            {{ __(session('ticket_email_warning')) }}
                        </div>
                    @endif

                    <div role="status" aria-live="polite">
                        <div class="mb-5 inline-flex items-center gap-2 rounded-full bg-cyan-50 px-3 py-1.5 text-sm font-bold text-cyan-800">
                            <span class="h-2.5 w-2.5 rounded-full bg-cyan-600" aria-hidden="true"></span>
                            {{ __('تذكرتك جاهزة') }}
                        </div>
                        <h2 class="text-xl font-extrabold text-slate-900 sm:text-2xl">{{ __('تذكرتك جاهزة') }}</h2>
                        <p class="mt-3 leading-7 text-slate-500">
                            لن يبدأ التنزيل تلقائيًا. {{ __('يمكن تنزيل التذكرة بعد') }}
                            <span id="ticket-countdown" class="font-extrabold text-slate-800">5</span>
                            {{ __('ثوانٍ') }}.
                        </p>
                    </div>

                    <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                        <a id="ticket-download-button" href="{{ $pdfUrl }}" download="{{ $ticket->operation?->booking_id ?: $ticket->ticket_code }}.pdf" class="inline-flex items-center justify-center gap-2 rounded-xl bg-cyan-700 px-5 py-3 font-bold text-white shadow-lg shadow-cyan-900/10 transition hover:-translate-y-0.5 hover:bg-cyan-800 focus:outline-none focus:ring-4 focus:ring-cyan-200">
                            {{ __('تنزيل التذكرة PDF') }}
                        </a>
                        <a href="{{ route('operatoins.dashboard') }}" class="inline-flex items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-5 py-3 font-bold text-slate-700 transition hover:border-slate-300 hover:bg-slate-50 focus:outline-none focus:ring-4 focus:ring-slate-100">
                            العودة إلى لوحة العمليات
                            <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                <path fill-rule="evenodd" d="M12.78 15.53a.75.75 0 0 1-1.06 0l-5-5a.75.75 0 0 1 0-1.06l5-5a.75.75 0 1 1 1.06 1.06L8.31 10l4.47 4.47a.75.75 0 0 1 0 1.06Z" clip-rule="evenodd"/>
                            </svg>
                        </a>
                    </div>
                </div>

                <aside class="rounded-2xl border border-slate-200 bg-slate-50 p-5 sm:p-6">
                    <div class="mb-5 flex items-center justify-between">
                        <span class="text-sm font-bold text-slate-600">ملخص التذكرة</span>
                        <span class="rounded-lg bg-white px-2.5 py-1 text-xs font-extrabold text-cyan-800 shadow-sm">PDF</span>
                    </div>
                    <div class="rounded-xl border border-dashed border-slate-300 bg-white p-4">
                        <p class="text-xs font-semibold text-slate-400">رقم الحجز</p>
                        <p class="mt-2 break-all font-mono text-lg font-extrabold tracking-wide text-slate-900">{{ $ticket->operation?->booking_id ?? '—' }}</p>
                    </div>
                    <div class="mt-4 flex items-center gap-3 text-sm text-slate-500">
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-white text-cyan-700 shadow-sm">
                            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M7 3.75h7l5 5v11.5H7a2 2 0 0 1-2-2v-12a2 2 0 0 1 2-2.5Z"/><path stroke-linecap="round" stroke-linejoin="round" d="M14 3.75v5h5M8.5 14h7m-7 3.5h7"/>
                            </svg>
                        </span>
                        <span>نسخة PDF جاهزة للحفظ والطباعة</span>
                    </div>
                </aside>
            </div>
        </div>
    </section>

    <script>
        (() => {
            const countdown = document.getElementById('ticket-countdown');
            const downloadButton = document.getElementById('ticket-download-button');
            if (!countdown || !downloadButton) return;

            downloadButton.setAttribute('aria-disabled', 'true');
            downloadButton.setAttribute('tabindex', '-1');
            downloadButton.classList.add('pointer-events-none', 'opacity-50');
            downloadButton.addEventListener('click', event => {
                if (downloadButton.getAttribute('aria-disabled') === 'true') {
                    event.preventDefault();
                }
            });

            let secondsRemaining = 5;
            const timer = window.setInterval(() => {
                secondsRemaining -= 1;
                countdown.textContent = String(secondsRemaining);
                if (secondsRemaining <= 0) {
                    window.clearInterval(timer);
                    countdown.textContent = '0';
                    downloadButton.removeAttribute('aria-disabled');
                    downloadButton.removeAttribute('tabindex');
                    downloadButton.classList.remove('pointer-events-none', 'opacity-50');
                }
            }, 1000);
        })();
    </script>
@endsection
