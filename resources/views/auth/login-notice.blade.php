@php
    $languages = \App\Models\Setting::LOGIN_NOTICE_LANGUAGES;
    $initial = isset($languages[app()->getLocale()]) ? app()->getLocale() : 'en';
@endphp
<link rel="stylesheet" href="{{ asset('css/login-notice.css') }}">
<aside class="login-notice" x-data="{ language: '{{ $initial }}', expanded: false }" x-init="$el.classList.add('notice-ready')">
    <div @class(['notice-paper', 'memorial' => $notice['memorial'] ?? false])>
        @if ($notice['memorial'] ?? false)
            <svg class="notice-ribbon" aria-hidden="true" viewBox="0 0 60 88" fill="none">
                <defs>
                    <linearGradient id="satin" x1="0" y1="0" x2="1" y2=".2">
                        <stop stop-color="#151719"/><stop offset=".48" stop-color="#45494c"/><stop offset="1" stop-color="#101214"/>
                    </linearGradient>
                </defs>
                <path fill="#17191c" d="M12 19C16 7 21 2 30 2s14 5 18 17C35 12 25 12 12 19Z"/>
                <path fill="url(#satin)" d="M19 6C4 30 44 56 57 70L43 85C26 59 2 36 12 18Q15 10 19 6Z"/>
                <path fill="#0b0c0d" d="M19 47 32 32 41 45 28 60Z" opacity=".55"/>
                <path fill="url(#satin)" d="M41 6C56 30 16 56 3 70L17 85C34 59 58 36 48 18Q45 10 41 6Z"/>
            </svg>
        @endif
        <select class="notice-language" x-model="language" @change="expanded = false" aria-label="{{ __('login_notice.language') }}">
            @foreach ($languages as $locale => $label)
                <option value="{{ $locale }}" @selected($initial === $locale)>{{ $label }}</option>
            @endforeach
        </select>
        @foreach ($languages as $locale => $label)
            @php([$lead, $rest] = array_pad(explode("\n", $notice['bodies'][$locale], 2), 2, ''))
            <article lang="{{ str_replace('_', '-', $locale) }}" x-show="language === '{{ $locale }}'"
                     @if ($initial !== $locale) style="display: none" @endif>
                <h2>{{ $notice['titles'][$locale] }}</h2>
                <p>{{ $lead }}</p>
                @if (filled($rest))
                    <p class="notice-rest" id="notice-{{ $locale }}" :class="{ 'is-open': expanded }">{{ trim($rest) }}</p>
                    <button type="button" class="notice-read" @click="expanded = !expanded"
                            :aria-expanded="expanded.toString()" aria-controls="notice-{{ $locale }}">
                        <span x-show="!expanded">{{ __('login_notice.more', [], $locale) }}</span>
                        <span x-show="expanded" style="display: none">{{ __('login_notice.less', [], $locale) }}</span>
                    </button>
                @endif
                <a href="{{ route('contact.index') }}">{{ __('login_notice.support', [], $locale) }}</a>
            </article>
        @endforeach
    </div>
</aside>
