<section class="wc-quota">
    <div class="wc-quota-heading">
        <h2>{{ __('withdrawal_cards.today') }}</h2>
        @if (($quota['sales_open'] || $quota['has_cards']) && ! request()->routeIs('withdrawal-cards.index'))
            <a href="{{ route('withdrawal-cards.index') }}">{{ $quota['sales_open'] ? __('withdrawal_cards.title') : __('withdrawal_cards.my_cards') }} <span aria-hidden="true">→</span></a>
        @endif
    </div>
    <dl>
        @foreach (['remaining' => 'remaining', 'used' => 'used', 'daily_limit' => 'limit'] as $field => $label)
            <div>
                <dt>{{ __('withdrawal_cards.'.$label) }}</dt>
                <dd>{{ number_format($quota[$field], $quota[$field] == (int) $quota[$field] ? 0 : 2) }} <small>VND</small></dd>
            </div>
        @endforeach
    </dl>
    <progress aria-label="{{ __('withdrawal_cards.used') }}" max="{{ $quota['daily_limit'] }}" value="{{ min($quota['used'], $quota['daily_limit']) }}"></progress>
    <p>{{ __('withdrawal_cards.reset') }}</p>
    <div class="wc-support">
        <p>{{ __('withdrawal_cards.assistance') }}</p>
        <a href="{{ $quota['support_url'] }}">{{ __('withdrawal_cards.contact') }} <span aria-hidden="true">→</span></a>
    </div>
</section>
