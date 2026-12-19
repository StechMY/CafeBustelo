<div class="overflow-x-auto">
    <table class="w-full text-sm">
        <thead><tr>
            <th>{{ __('lucky_spin.source') }}</th>
            <th>{{ __('lucky_spin.paid') }}</th>
            <th>VND</th>
            <th>{{ __('lucky_spin.earned') }}</th>
            <th>{{ __('lucky_spin.backfill') }}</th>
        </tr></thead>
        <tbody class="text-center">
            @php
                $sum = 0;
            @endphp
            @foreach ($rows as $row)
                @php
                    $before = intdiv($sum, $threshold * 100);
                    $sum += (int) round($row->amount * 100);
                    $issued = intdiv($sum, $threshold * 100) - $before;
                @endphp
                <tr>
                    <td class="py-2">{{ __('lucky_spin.'.$row->source) }} #{{ $row->id }}</td>
                    <td>{{ \Illuminate\Support\Carbon::parse($row->paid_at)->timezone(\App\Services\Settings\LuckySpinSettings::TIMEZONE)->toDateTimeString() }}</td>
                    <td>{{ number_format($row->amount, 2) }}</td>
                    <td>+{{ $issued }}</td>
                    <td>{{ $row->paid_at < ($settings['first_enabled_at'] ?? '') ? $issued : 0 }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
