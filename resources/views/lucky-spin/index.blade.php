@php
    use App\Services\Settings\LuckySpinSettings;
    $preview = !isset($progress);
    $demo = $preview || $virtual;
    $prizes ??= array_map(LuckySpinSettings::display(...), LuckySpinSettings::defaults()['prizes']);
@endphp
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#40000b">
    <title>{{ __('lucky_spin.title') }} · {{ __('lucky_spin.gala') }}</title>
    @vite('resources/js/lucky-spin.js')
</head>
<body>
<main class="gala {{ $preview ? '' : 'live' }}">
    <nav aria-label="{{ __('lucky_spin.title') }}">
        <a class="control" href="{{ route('dashboard') }}" aria-label="{{ __('lucky_spin.home') }}">
            <svg viewBox="0 0 24 24"><path d="M20 12H4m7-7-7 7 7 7"/></svg>
        </a>
        <button class="control" id="sound" aria-label="{{ __('lucky_spin.sound') }}" aria-pressed="false">
            <svg viewBox="0 0 24 24">
                <path d="M3 9v6h4l5 4V5L7 9H3Z"/>
                <path class="muted" d="m16 10 5 5m0-5-5 5"/>
                <path class="audible" d="M16 9q3 3 0 6m3-9q5 6 0 12"/>
            </svg>
        </button>
        <button class="control" data-open="history" aria-label="{{ __('lucky_spin.history') }}">
            <svg viewBox="0 0 24 24"><path d="M3 5v5h5M3 10a9 9 0 1 1 1 7m8-10v5l3 2"/></svg>
            <span>{{ __('lucky_spin.history') }}</span>
        </button>
    </nav>
    <header>
        <p class="gala-line">{{ __('lucky_spin.gala') }}</p>
        <h1>{{ __('lucky_spin.title') }}</h1>
    </header>

    <div class="wheel">
        <div class="rim" aria-hidden="true">
            @for ($i = 0; $i < 36; $i++)
                <i style="--i: {{ $i }}"></i>
            @endfor
        </div>
        <div class="rotor" aria-hidden="true">
            <svg class="sectors" viewBox="0 0 1000 1000">
                <defs>
                    <radialGradient id="cream" gradientUnits="userSpaceOnUse" cx="500" cy="500" r="500">
                        <stop stop-color="#ba702e"/><stop offset=".34" stop-color="#ffd180"/>
                        <stop offset=".75" stop-color="#ffefc6"/><stop offset=".95" stop-color="#ffdd93"/>
                        <stop offset="1" stop-color="#d39642"/>
                    </radialGradient>
                    <radialGradient id="ruby" gradientUnits="userSpaceOnUse" cx="500" cy="500" r="500">
                        <stop stop-color="#520017"/><stop offset=".35" stop-color="#99041f"/>
                        <stop offset=".8" stop-color="#d71533"/><stop offset="1" stop-color="#81021b"/>
                    </radialGradient>
                    <path id="slice" d="M500 500 370.59 17.04A500 500 0 0 1 629.41 17.04Z"/>
                </defs>
                @foreach ($prizes as $i => $prize)
                    <g transform="rotate({{ $i * 30 }} 500 500)">
                        <use href="#slice" fill="url(#{{ $i % 2 ? 'ruby' : 'cream' }})" stroke="#ecae46" stroke-width="4"/>
                        <path d="M375 30 500 500 380 48" fill="#fff3a0"/>
                        <circle cx="376" cy="36" r="10" fill="#ffeab1" stroke="#9f4d12" stroke-width="3"/>
                    </g>
                @endforeach
            </svg>
            @foreach ($prizes as $i => [$art, $label])
                <div class="slot" style="--angle: {{ $i * 30 }}deg">
                    <div class="face">
                        <span class="art {{ $art }}"></span>
                        <b>{{ $label }}</b>
                    </div>
                </div>
            @endforeach
        </div>
        <svg class="pointer" viewBox="0 0 90 115" aria-hidden="true">
            <defs>
                <linearGradient id="metal">
                    <stop stop-color="#aa5116"/><stop offset=".22" stop-color="#ffdf84"/>
                    <stop offset=".46" stop-color="#fffaad"/><stop offset=".53" stop-color="#ffc243"/>
                    <stop offset=".8" stop-color="#b25c17"/><stop offset="1" stop-color="#fff5b3"/>
                </linearGradient>
            </defs>
            <path d="M45 110 5 34 45 3 85 34Z" fill="url(#metal)" stroke="#ffe3a1" stroke-width="3"/>
            <path d="M45 86 16 36 45 13 74 36Z" fill="#840619"/>
            <path d="M45 76 24 37 45 21 66 37Z" fill="#e00922"/>
            <path d="M24 37 45 21 66 37 45 32Z" fill="#ffb584"/>
            <path d="M45 32 66 37 45 76Z" fill="#a00019"/>
            <path d="M45 32 24 37 45 76Z" fill="#ff4740"/>
        </svg>
        <button class="spin" id="spin" data-busy="{{ __('lucky_spin.spinning') }}" aria-describedby="preview"
                @unless($preview) data-url="{{ route('lucky-spin.draw') }}" data-retry="{{ __('lucky_spin.retry') }}" @endunless
                @disabled(!$demo && !$progress['remaining'])>
            <span>{{ __('lucky_spin.spin') }}</span>
        </button>
    </div>
    <footer>
        <p id="status" role="status"></p>
        @unless($preview)
            <div class="balance">{{ __('lucky_spin.remaining') }} <b id="remaining">{{ $virtual ? random_int(1, 10) : $progress['remaining'] }}</b></div>
            @unless($virtual)
                <p class="progress">{{ __('lucky_spin.total') }} <b>{{ number_format($progress['total']) }} ₫</b> ·
                    {{ __('lucky_spin.next') }} <b>{{ number_format($progress['next']) }} ₫</b></p>
                <a class="recharge" href="{{ route('recharge.index') }}">{{ __('lucky_spin.recharge') }} &rarr;</a>
            @endunless
        @endunless
        <button class="gallery-button" data-open="gallery">
            <svg viewBox="0 0 24 24"><path d="M3 8h18v4H3zm2 4v9h14v-9M12 8v13m0-13C2 8 5 0 9 4c2 2 3 4 3 4Zm0 0c10 0 7-8 3-4-2 2-3 4-3 4Z"/></svg>
            {{ __('lucky_spin.gallery') }}
            <svg viewBox="0 0 24 24"><path d="m9 6 6 6-6 6"/></svg>
        </button>
        <p id="preview">{{ $demo ? __('lucky_spin.preview') : __('lucky_spin.rule', ['amount' => number_format($threshold)]) }}</p>
        @unless($preview)<p class="ends">{{ __('lucky_spin.ends') }} {{ substr($endsAt, 0, 16) }} · UTC+7</p>@endunless
    </footer>
</main>
@foreach (['gallery', 'history', 'result'] as $panel)
    <dialog id="{{ $panel }}" aria-labelledby="{{ $panel }}-title">
        <form method="dialog">
            <button class="close" aria-label="{{ __('lucky_spin.close') }}"><svg viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
        </form>
        <h2 id="{{ $panel }}-title">{{ __('lucky_spin.'.($panel === 'result' && !$demo ? 'your_result' : $panel)) }}</h2>
        @if ($panel === 'gallery')
            <ul>
                @foreach ($prizes as [$art, $label, $name])
                    <li><span class="art {{ $art }}" aria-hidden="true"></span><strong>{{ $name }}</strong></li>
                @endforeach
            </ul>
        @elseif ($panel === 'history')
            <p class="empty" @if(isset($history) && $history->isNotEmpty()) hidden @endif>{{ __('lucky_spin.empty') }}</p>
            <ol>
                @foreach ($history ?? [] as $entry)
                    <li><span class="art {{ $entry['prize'][0] }}"></span><strong>{{ $entry['prize'][2] }}</strong><time>{{ $entry['time'] }}</time></li>
                @endforeach
            </ol>
        @else
            <div class="reveal"></div>
            <button class="gallery-button" id="again">{{ __('lucky_spin.again') }}</button>
        @endif
        @if ($demo)
            <p class="notice">{{ __('lucky_spin.preview') }}</p>
        @elseif ($panel === 'result')
            <p class="notice" data-cash="{{ __('lucky_spin.cash_paid') }}" data-physical="{{ __('lucky_spin.contact') }}" data-coupon="{{ __('lucky_spin.coupon_paid') }}"></p>
        @endif
    </dialog>
@endforeach
</body>
</html>
