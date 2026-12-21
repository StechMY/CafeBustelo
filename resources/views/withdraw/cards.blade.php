@extends('layouts.app')

@section('title', __('withdrawal_cards.title'))

@section('content')
    <section class="wc-page" x-data="{ selected: {{ (int) session('selectedCard', $cards->first()['id'] ?? 0) }} }">
        <a class="wc-back" href="{{ route('withdraw.index') }}"><span aria-hidden="true">←</span> {{ __('withdraw.withdraw_center') }}</a>
        <header>
            <h1>{{ $quota['sales_open'] ? __('withdrawal_cards.title') : __('withdrawal_cards.my_cards') }}</h1>
            @if ($quota['sales_open'])
                <div>{{ __('wallet.recharge_wallet') }} <strong>{{ number_format($balance, 2) }} VND</strong></div>
            @endif
        </header>

        @if ($cards->isNotEmpty())
            <div class="wc-shelf">
                <div class="wc-switch" role="group" aria-label="{{ __('withdrawal_cards.title') }}">
                    @foreach ($cards as $card)
                        <button type="button" class="wc-{{ $card['code'] }}" @click="selected = {{ $card['id'] }}"
                            :aria-pressed="selected === {{ $card['id'] }}" aria-controls="card-{{ $card['id'] }}" aria-label="{{ $card['name'] }}">
                            <i aria-hidden="true"></i>
                            <span>{{ $card['name'] }}</span>
                            <span class="wc-short">{{ __('withdrawal_cards.short.'.$card['code']) }}</span>
                        </button>
                    @endforeach
                </div>

                @foreach ($cards as $card)
                    @php
                        $total = $quota['card_limit'] + $card['daily_limit'];
                        $validity = $card['duration_days'] ? $card['duration_days'].' '.__('svip.days') : __('svip.lifetime');
                        $expiry = $card['expires_at'] ? \Illuminate\Support\Carbon::parse($card['expires_at'])->format('d/m/Y H:i') : null;
                    @endphp
                    <article id="card-{{ $card['id'] }}" x-show="selected === {{ $card['id'] }}" x-cloak class="wc-offer">
                        <img src="{{ $card['image'] }}" alt="{{ $card['name'] }}" width="1080" height="763">
                        <div class="wc-info">
                            <div class="wc-name">
                                <h2>{{ $card['name'] }}</h2>
                                @if ($card['purchased_at'])
                                    <span>{{ __('withdrawal_cards.'.($card['expired'] ? 'expired' : 'owned')) }}</span>
                                @endif
                            </div>
                            <p>{{ __('withdrawal_cards.limit') }}</p>
                            <strong>{{ number_format($card['daily_limit']) }} <small>VND</small></strong>
                            <dl>
                                <div>
                                    <dt>{{ __('withdrawal_cards.price') }}</dt>
                                    <dd>{{ number_format($card['price']) }} VND</dd>
                                </div>
                                <div>
                                    <dt>{{ $expiry ? __('svip.expires_at') : __('withdrawal_cards.validity') }}</dt>
                                    <dd>{{ $expiry ? $expiry.' (UTC+7)' : $validity }}</dd>
                                </div>
                                @if ($card['purchased_at'])
                                    <div>
                                        <dt>{{ __('withdrawal_cards.purchased') }}</dt>
                                        <dd>{{ \Illuminate\Support\Carbon::parse($card['purchased_at'])->format('d/m/Y H:i') }} (UTC+7)</dd>
                                    </div>
                                @else
                                    <div>
                                        <dt>{{ __('withdrawal_cards.after') }}</dt>
                                        <dd>{{ number_format($total) }} VND</dd>
                                    </div>
                                @endif
                            </dl>
                            @unless ($card['purchased_at'])
                                <button class="wc-buy" type="button" @disabled($balance < $card['price'])
                                    @click="document.getElementById('buy-{{ $card['id'] }}').showModal()">
                                    {{ $balance < $card['price'] ? __('withdrawal_cards.insufficient') : __('withdrawal_cards.buy', ['card' => $card['name']]) }}
                                </button>
                                <dialog id="buy-{{ $card['id'] }}" aria-labelledby="confirm-{{ $card['id'] }}">
                                    <form method="POST" action="{{ route('withdrawal-cards.purchase', $card['id']) }}">
                                        @csrf
                                        @foreach (['price', 'daily_limit', 'duration_days'] as $field)
                                            <input type="hidden" name="{{ $field }}" value="{{ $card[$field] }}">
                                        @endforeach
                                        <h2 id="confirm-{{ $card['id'] }}">{{ __('withdrawal_cards.buy', ['card' => $card['name']]) }}</h2>
                                        <p>{{ __('withdrawal_cards.payment', ['price' => number_format($card['price'])]) }}</p>
                                        <dl>
                                            <div><dt>{{ __('withdrawal_cards.validity') }}</dt><dd>{{ $validity }}</dd></div>
                                            <div><dt>{{ __('withdraw.min_withdraw_amount') }}</dt><dd>{{ number_format($card_minimum) }} VND</dd></div>
                                            <div><dt>{{ __('withdrawal_cards.after') }}</dt><dd>{{ number_format($total) }} VND</dd></div>
                                        </dl>
                                        <p>{{ __('withdrawal_cards.terms') }}</p>
                                        <p>{{ __('withdrawal_cards.assistance') }}</p>
                                        <div class="wc-confirm">
                                            <button type="button" autofocus @click="$el.closest('dialog').close()">{{ __('withdrawal_cards.cancel') }}</button>
                                            <button type="submit" class="wc-buy" name="confirm" value="1">{{ __('withdrawal_cards.confirm') }}</button>
                                        </div>
                                    </form>
                                </dialog>
                            @endunless
                        </div>
                    </article>
                @endforeach
            </div>
            <p class="wc-terms">{{ $quota['sales_open'] ? __('withdrawal_cards.terms') : __('withdrawal_cards.sales_closed') }}</p>
        @else
            <p class="wc-terms">{{ __('withdrawal_cards.empty') }}</p>
        @endif

        @include('withdraw.quota')
    </section>
@endsection
