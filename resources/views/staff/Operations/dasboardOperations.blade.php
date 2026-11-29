@extends('staff.main')

@section('body')
    @push('styles')
    <style>
        .trip-picker-page {
            width: 100%;
            max-width: 1320px;
            margin: 0 auto;
            padding: 1.5rem 0;
            color: #172b3a;
        }

        .trip-picker-page *,
        .trip-picker-page *::before,
        .trip-picker-page *::after {
            box-sizing: border-box;
        }

        .trip-picker-alert-dismiss {
            opacity: 0;
            transform: translateY(-10px);
            transition: opacity .3s ease, transform .3s ease;
        }

        .trip-picker-hero {
            overflow: hidden;
            margin-bottom: 2rem;
            border: 1px solid #1e3448;
            border-radius: 24px;
            background: linear-gradient(135deg, #07182b, #10243a 60%, #064b4d);
            color: #fff;
            box-shadow: 0 18px 42px rgba(13, 30, 48, .13);
        }

        .trip-picker-accent {
            height: 6px;
            background: linear-gradient(90deg, #24c7d9, #20b89a, #e1b45c);
        }

        .trip-picker-hero-content {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 24px;
            padding: clamp(20px, 3vw, 34px);
        }

        .trip-picker-brand {
            display: flex;
            min-width: 0;
            align-items: center;
            gap: 20px;
        }

        .trip-picker-logo {
            display: grid;
            width: 168px;
            height: 68px;
            flex: 0 0 168px;
            place-items: center;
            padding: 8px;
            border-radius: 14px;
            background: #fff;
            box-shadow: 0 8px 24px rgba(0, 0, 0, .16);
        }

        .trip-picker-logo img {
            display: block;
            width: 100%;
            height: 100%;
            object-fit: contain;
        }

        .trip-picker-eyebrow {
            margin: 0 0 5px;
            color: #79e1e2;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: .2em;
            text-transform: uppercase;
        }

        .trip-picker-title {
            margin: 0;
            color: #fff;
            font-size: clamp(24px, 3vw, 34px);
            font-weight: 800;
            letter-spacing: -.025em;
            line-height: 1.2;
        }

        .trip-picker-subtitle {
            max-width: 620px;
            margin: 9px 0 0;
            color: #c3d0de;
            font-size: 14px;
            line-height: 1.6;
        }

        .trip-picker-count {
            display: flex;
            flex: 0 0 auto;
            align-items: center;
            gap: 12px;
            padding: 12px 16px;
            border: 1px solid rgba(255, 255, 255, .16);
            border-radius: 16px;
            background: rgba(255, 255, 255, .08);
            backdrop-filter: blur(8px);
        }

        .trip-picker-count-icon {
            display: grid;
            width: 42px;
            height: 42px;
            place-items: center;
            border-radius: 12px;
            background: rgba(36, 199, 217, .14);
            color: #93ebec;
        }

        .trip-picker-count-icon svg {
            width: 21px;
            height: 21px;
        }

        .trip-picker-count-label {
            display: block;
            color: #bdcbd9;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: .1em;
            text-transform: uppercase;
        }

        .trip-picker-count-value {
            display: block;
            margin-top: 2px;
            color: #fff;
            font-size: 21px;
            font-weight: 800;
            font-variant-numeric: tabular-nums;
        }

        .trip-card-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 250px), 1fr));
            align-items: stretch;
            gap: 22px;
        }

        .trip-card {
            display: flex;
            min-width: 0;
            flex-direction: column;
            overflow: hidden;
            border: 1px solid #e1e8ed;
            border-radius: 18px;
            background: #fff;
            box-shadow: 0 3px 12px rgba(16, 36, 54, .045);
            transition: transform .22s ease, border-color .22s ease, box-shadow .22s ease;
        }

        .trip-card:hover {
            transform: translateY(-4px);
            border-color: #79d6d2;
            box-shadow: 0 16px 32px rgba(16, 36, 54, .12);
        }

        .trip-card-cover {
            position: relative;
            height: 176px;
            overflow: hidden;
            background: linear-gradient(135deg, #145d91, #0d9eb1 58%, #178c7d);
        }

        .trip-card-image-layer {
            position: absolute;
            inset: 0;
        }

        .trip-card-image {
            display: block;
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .trip-card-image-shade {
            position: absolute;
            inset: 0;
            background: linear-gradient(135deg, rgba(4, 17, 34, .78), rgba(11, 34, 49, .42) 58%, rgba(3, 63, 61, .68));
        }

        .trip-card-cover-content {
            position: relative;
            z-index: 1;
            display: flex;
            height: 100%;
            align-items: flex-start;
            justify-content: space-between;
            padding: 16px;
        }

        .trip-card-icon {
            display: grid;
            width: 44px;
            height: 44px;
            place-items: center;
            border: 1px solid rgba(255, 255, 255, .26);
            border-radius: 13px;
            background: rgba(255, 255, 255, .15);
            color: #fff;
        }

        .trip-card-icon svg {
            width: 22px;
            height: 22px;
        }

        .trip-card-status {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 7px 11px;
            border: 1px solid rgba(255, 255, 255, .2);
            border-radius: 999px;
            background: rgba(4, 20, 34, .58);
            color: #fff;
            font-size: 11px;
            font-weight: 800;
            backdrop-filter: blur(7px);
        }

        .trip-card-status-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #76e3a8;
        }

        .trip-card-body {
            display: flex;
            flex: 1;
            flex-direction: column;
            padding: 20px;
        }

        .trip-card-title {
            margin: 0 0 8px;
            color: #142638;
            font-size: 18px;
            font-weight: 800;
            line-height: 1.4;
        }

        .trip-card-description {
            display: -webkit-box;
            min-height: 4.5em;
            overflow: hidden;
            margin: 0 0 18px;
            color: #667789;
            font-size: 13px;
            line-height: 1.6;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 3;
        }

        .trip-card-departure {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-top: auto;
            margin-bottom: 18px;
            padding-top: 15px;
            border-top: 1px solid #edf1f4;
        }

        .trip-card-time-icon {
            display: grid;
            width: 40px;
            height: 40px;
            flex: 0 0 40px;
            place-items: center;
            border: 1px solid #d5f1ef;
            border-radius: 12px;
            background: #effbfa;
            color: #087c78;
        }

        .trip-card-time-icon svg {
            width: 20px;
            height: 20px;
        }

        .trip-card-time-label {
            margin: 0;
            color: #8998a7;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .1em;
            text-transform: uppercase;
        }

        .trip-card-time-value {
            margin: 3px 0 0;
            color: #25394c;
            font-size: 14px;
            font-weight: 800;
        }

        .trip-select-link {
            display: inline-flex;
            min-height: 46px;
            align-items: center;
            justify-content: center;
            gap: 9px;
            padding: 11px 16px;
            border-radius: 12px;
            background: linear-gradient(100deg, #087d77, #08a8b7);
            box-shadow: 0 7px 16px rgba(8, 125, 119, .2);
            color: #fff;
            font-size: 13px;
            font-weight: 800;
            text-align: center;
            text-decoration: none;
            transition: box-shadow .2s ease, filter .2s ease, transform .2s ease;
        }

        .trip-select-link:hover {
            transform: translateY(-1px);
            filter: brightness(1.06);
            box-shadow: 0 10px 20px rgba(8, 125, 119, .28);
        }

        .trip-select-link:focus-visible {
            outline: 3px solid rgba(17, 167, 174, .38);
            outline-offset: 3px;
        }

        .trip-select-link svg {
            width: 17px;
            height: 17px;
            transition: transform .2s ease;
        }

        .trip-select-link:hover svg {
            transform: translateX(3px);
        }

        [dir="rtl"] .trip-select-link svg {
            transform: rotate(180deg);
        }

        [dir="rtl"] .trip-select-link:hover svg {
            transform: rotate(180deg) translateX(3px);
        }

        .trip-picker-empty {
            padding: 56px 24px;
            border: 1px solid #e1e8ed;
            border-radius: 24px;
            background: #fff;
            box-shadow: 0 3px 12px rgba(16, 36, 54, .045);
            text-align: center;
        }

        .trip-picker-empty-icon {
            display: grid;
            width: 64px;
            height: 64px;
            place-items: center;
            margin: 0 auto 18px;
            border: 1px solid #d5f1ef;
            border-radius: 18px;
            background: linear-gradient(135deg, #effbfa, #dff4ef);
            color: #087c78;
        }

        .trip-picker-empty-icon svg {
            width: 30px;
            height: 30px;
        }

        .trip-picker-empty-title {
            margin: 0;
            color: #142638;
            font-size: 20px;
            font-weight: 800;
        }

        .trip-picker-empty-text {
            margin: 8px 0 0;
            color: #667789;
            font-size: 14px;
            line-height: 1.6;
        }

        @media (max-width: 700px) {
            .trip-picker-page {
                padding: 20px 14px;
            }

            .trip-picker-hero-content {
                align-items: flex-start;
                flex-direction: column;
                gap: 18px;
            }

            .trip-picker-logo {
                width: 126px;
                height: 54px;
                flex-basis: 126px;
            }

            .trip-picker-count {
                align-self: stretch;
            }
        }

        @media (max-width: 480px) {
            .trip-picker-brand {
                align-items: flex-start;
                flex-direction: column;
                gap: 14px;
            }

            .trip-picker-logo {
                width: 138px;
                height: 56px;
                flex-basis: auto;
            }

            .trip-picker-hero-content {
                padding: 20px;
            }

            .trip-card-cover {
                height: 160px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .trip-card,
            .trip-select-link,
            .trip-select-link svg {
                transition: none;
            }
        }
    </style>
    @endpush
    <!-- Header -->
    <!-- Main -->
    <main class="trip-picker-page">
{{-- Error Message --}}


<script>
    function closeAlert(id) {
        const alert = document.getElementById(id);

        if (!alert) return;

        alert.classList.add('trip-picker-alert-dismiss');

        setTimeout(() => {
            alert.remove();
        }, 300);
    }


    // Hide alerts automatically after 5 seconds
    document.addEventListener('DOMContentLoaded', function () {

        const alerts = [
            'error-alert',
            'success-alert'
        ];

        alerts.forEach(function (id) {

            const alert = document.getElementById(id);

            if (alert) {

                setTimeout(function () {
                    closeAlert(id);
                }, 5000);

            }

        });

    });
</script>

        <div class="trip-picker-hero">
            <div class="trip-picker-accent"></div>
            <div class="trip-picker-hero-content">
                <div class="trip-picker-brand">
                    <div class="trip-picker-logo">
                        <img src="{{ asset('images/reefos-logo.png') }}" alt="ReefOS">
                    </div>
                    <div>
                        <p class="trip-picker-eyebrow">ReefOS · Operations</p>
                        <h2 class="trip-picker-title">Choose your trip</h2>
                        <p class="trip-picker-subtitle">Select the trip you want to work with and start a new booking.</p>
                    </div>
                </div>
                <div class="trip-picker-count">
                    <span class="trip-picker-count-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 17.5 5.2 11h13.6l2.2 6.5M5 17.5h14M7.5 11l1.2-5h6.6l1.2 5M7 17.5a1.5 1.5 0 1 0 3 0m4 0a1.5 1.5 0 1 0 3 0"/>
                        </svg>
                    </span>
                    <span class="trip-picker-count-copy">
                        <span class="trip-picker-count-label">Available trips</span>
                        <span class="trip-picker-count-value">{{ number_format($trips->count()) }}</span>
                    </span>
                </div>
            </div>
        </div>


        @if($trips->count())

            <div class="trip-card-grid">

                @foreach ($trips as $item)
                    @php($coverImage = $item->images->first(fn ($image) => filled($image->path)))

                    <article class="trip-card">

                        <!-- Card Top -->
                        <div class="trip-card-cover">
                            @if ($coverImage)
                                <div class="trip-card-image-layer">
                                    <img
                                        src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($coverImage->path) }}"
                                        alt="{{ $item->name }}"
                                        class="trip-card-image"
                                        loading="lazy"
                                        onerror="this.parentElement.remove()"
                                    >
                                    <div class="trip-card-image-shade"></div>
                                </div>
                            @endif

                            <div class="trip-card-cover-content">

                                <div class="trip-card-icon">

                                    <svg xmlns="http://www.w3.org/2000/svg"
                                         fill="none"
                                         viewBox="0 0 24 24"
                                         stroke="currentColor">

                                        <path stroke-linecap="round"
                                              stroke-linejoin="round"
                                              stroke-width="2"
                                              d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                                    </svg>

                                </div>

                                <span class="trip-card-status">
                                    <span class="trip-card-status-dot"></span>
                                    Active
                                </span>

                            </div>

                        </div>


                        <!-- Card Body -->
                        <div class="trip-card-body">

                            <h3 class="trip-card-title">
                                {{ $item->name }}
                            </h3>

                            <p class="trip-card-description">
                                {{ $item->description ?: 'No description available' }}
                            </p>


                            <!-- Trip Time -->
                            <div class="trip-card-departure">

                                <div class="trip-card-time-icon">

                                    <svg xmlns="http://www.w3.org/2000/svg"
                                         fill="none"
                                         viewBox="0 0 24 24"
                                         stroke="currentColor">

                                        <path stroke-linecap="round"
                                              stroke-linejoin="round"
                                              stroke-width="2"
                                              d="M12 8v4l3 2m6-2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                    </svg>

                                </div>

                                <div>
                                    <p class="trip-card-time-label">Departure</p>
                                    <p class="trip-card-time-value">
                                        {{ $item->time_trip ? substr((string) $item->time_trip, 0, 5) : 'Not set' }}
                                    </p>
                                </div>

                            </div>


                            <!-- Select Button -->
                            <a href="{{ route('create.operations',$item->name) }}"
                               aria-label="Select trip: {{ $item->name }}"
                               class="trip-select-link">
                                Select Trip
                                <svg xmlns="http://www.w3.org/2000/svg"
                                     fill="none"
                                     viewBox="0 0 24 24"
                                     stroke="currentColor">

                                    <path stroke-linecap="round"
                                          stroke-linejoin="round"
                                          stroke-width="2"
                                          d="M9 5l7 7-7 7"/>

                                </svg>

                            </a>

                        </div>
                        </article>

                @endforeach

            </div>

        @else

            <!-- Empty State -->
            <div class="trip-picker-empty">

                <div class="trip-picker-empty-icon">

                    <svg xmlns="http://www.w3.org/2000/svg"
                         fill="none"
                         viewBox="0 0 24 24"
                         stroke="currentColor">

                        <path stroke-linecap="round"
                              stroke-linejoin="round"
                              stroke-width="2"
                              d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l4.414 4.414A2 2 0 0120 8.414V19a2 2 0 01-2 2z"/>

                    </svg>

                </div>

                <h3 class="trip-picker-empty-title">
                    No trips available
                </h3>

                <p class="trip-picker-empty-text">
                    There are currently no trips available for operations.
                </p>

            </div>

        @endif

    </main>
@endsection
