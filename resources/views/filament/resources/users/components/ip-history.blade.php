<div class="space-y-4">
    <dl>
        <dt class="font-semibold">{{ __('filament.registered_ip') }}</dt>
        <dd>{{ $user->registered_ip ?: '—' }}</dd>
        <dt class="mt-2 font-semibold">{{ __('filament.last_login_ip') }}</dt>
        <dd>{{ $user->last_login_ip ?: '—' }}</dd>
    </dl>
    <div class="overflow-auto" style="max-height: 55vh">
        <table class="w-full text-start text-sm">
            <thead>
                <tr>
                    <th class="text-start">{{ __('filament.ip_address') }}</th>
                    <th class="text-start">{{ __('filament.ip_login_count') }}</th>
                    <th class="text-start">{{ __('filament.last_login_at') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($addresses as $address)
                    <tr>
                        <td class="py-1 pe-3">{{ $address->ip_address }}</td>
                        <td>{{ $address->login_count }}</td>
                        <td>{{ $address->last_seen }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3">{{ __('filament.no_records_found') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
