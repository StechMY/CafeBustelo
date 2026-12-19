<?php

namespace App\Services\Settings;

use App\Models\Product;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LuckySpinSettings
{
    public const TIMEZONE = 'Asia/Ho_Chi_Minh';

    public const ART = ['trip', 'ticket', 'phone', 'cash', 'bike', 'gold', 'tv', 'star', 'gift'];

    public static function defaults(): array
    {
        $prizes = [];
        foreach ([
            ['trip', 'physical', 0, 10],
            ['ticket', 'coupon', 15, 5],
            ['phone', 'physical', 0, 20],
            ['cash', 'cash', 5000000, 5],
            ['bike', 'physical', 0, 20],
            ['ticket', 'coupon', 10, 0],
            ['gold', 'physical', 0, 20],
            ['cash', 'cash', 1000000, 0],
            ['tv', 'physical', 0, 20],
            ['ticket', 'coupon', 5, 0],
            ['star', 'none', 0, 0],
            ['cash', 'cash', 100000, 0],
        ] as [$art, $type, $value, $percent]) {
            $prizes[] = compact('art', 'type', 'value', 'percent') + ['name' => null, 'label' => null, 'stock' => null];
        }

        return [
            'enabled' => false, 'starts_at' => '2026-12-19 15:00:00', 'ends_at' => '2026-12-23 23:59:00',
            'threshold' => 20000000, 'prizes' => $prizes,
        ];
    }

    public static function read(bool $lock = false): array
    {
        $json = Setting::where('key', 'lucky_spin')->when($lock, fn ($q) => $q->lockForUpdate())->value('value');

        return json_decode($json ?: '{}', true, flags: JSON_THROW_ON_ERROR) ?: self::defaults();
    }

    public static function active(?array $settings = null): bool
    {
        $settings ??= self::read();
        $now = now(self::TIMEZONE);

        return $settings['enabled'] && $now->gte($settings['starts_at'])
            && $now->lt(Carbon::parse($settings['ends_at'], self::TIMEZONE)->addMinute());
    }

    public static function save(array $input): void
    {
        DB::transaction(function () use ($input): void {
            $previous = self::read(lock: true);
            $data = self::validate($input + $previous);
            $data['first_enabled_at'] = $previous['first_enabled_at'] ?? ($data['enabled'] ? now()->toDateTimeString() : null);
            Setting::setValue('lucky_spin', json_encode($data, JSON_THROW_ON_ERROR));
            if ($data['enabled'] && empty($previous['first_enabled_at'])) {
                self::createMissingProducts();
            }
        }, 3);
    }

    private static function validate(array $input): array
    {
        $data = Validator::make(['data' => $input], [
            'data.enabled' => 'required|boolean',
            'data.starts_at' => 'required|date',
            'data.ends_at' => 'required|date|after:data.starts_at',
            'data.threshold' => 'required|integer|min:1|max:999999999999',
            'data.prizes' => 'required|array|size:12',
            'data.prizes.*.type' => 'required|in:physical,cash,coupon,none',
            'data.prizes.*.art' => ['required', Rule::in(self::ART)],
            'data.prizes.*.name' => 'nullable|string|max:120',
            'data.prizes.*.label' => 'nullable|string|max:8',
            'data.prizes.*.value' => 'nullable|numeric|min:0|max:999999999999|decimal:0,2',
            'data.prizes.*.percent' => 'required|numeric|min:0|max:100|decimal:0,2',
            'data.prizes.*.stock' => 'nullable|integer|min:0|max:999999999',
        ])->validate()['data'];

        $total = 0;
        foreach ($data['prizes'] as $i => &$prize) {
            $prize['value'] = (float) ($prize['value'] ?? 0);
            if (($prize['type'] === 'coupon' && ($prize['value'] <= 0 || $prize['value'] > 100))
                || ($prize['type'] === 'cash' && ($prize['value'] < 1 || floor($prize['value']) !== $prize['value']))) {
                throw ValidationException::withMessages(["data.prizes.$i.value" => __('lucky_spin.invalid_value')]);
            }
            $prize['stock'] = filled($prize['stock'] ?? null) ? (int) $prize['stock'] : null;
            $prize['percent'] = (float) $prize['percent'];
            $total += (int) round($prize['percent'] * 100);
        }
        unset($prize);
        if ($total !== 10000) {
            throw ValidationException::withMessages(['data.prizes' => __('lucky_spin.invalid_total')]);
        }
        $data['prizes'] = array_values($data['prizes']);
        $data['enabled'] = (bool) $data['enabled'];
        $data['threshold'] = (int) $data['threshold'];
        foreach (['starts_at', 'ends_at'] as $field) {
            $data[$field] = Carbon::parse($data[$field])->startOfMinute()->toDateTimeString();
        }

        return $data;
    }

    private static function createMissingProducts(): void
    {
        foreach ([
            'LP1' => [500000, 20, 62500, 20],
            'LP2' => [4000000, 18, 585000, 30],
            'LP3' => [7500000, 16, 1290000, 40],
            'LP4' => [19000000, 14, 3900000, 50],
            'LP5' => [30000000, 10, 9000000, 60],
        ] as $code => [$price, $days, $income, $points]) {
            Product::withTrashed()->firstOrCreate(['code' => $code], [
                'name' => $code, 'product_type' => Product::TYPE_LIMITED_SPECIAL,
                'price' => $price, 'duration_days' => $days, 'daily_income' => $income,
                'claim_interval_hours' => 24, 'extra_points' => $points,
                'max_purchase_per_user' => 0, 'status' => 'active',
            ]);
        }
    }

    public static function display(array $prize): array
    {
        $art = $prize['art'];
        $value = (float) ($prize['value'] ?? 0);
        [$label, $name] = match ($prize['type']) {
            'cash' => [
                ($value >= 1000000 ? round($value / 1000000, 2).'M' : ($value >= 1000 ? round($value / 1000, 1).'K' : $value)).' ₫',
                number_format($value).' VND',
            ],
            'coupon' => [$value.'%', __('lucky_spin.discount', ['percent' => $value])],
            'none' => [__('lucky_spin.star_label'), __('lucky_spin.thanks')],
            default => match ($art) {
                'trip' => [__('lucky_spin.trip_label'), __('lucky_spin.trip')],
                'phone' => ['iPhone', 'iPhone 18 Pro Max 256GB'],
                'bike' => ['Honda', 'Honda Wave Alpha 110'],
                'gold' => [__('lucky_spin.gold_label'), __('lucky_spin.gold')],
                'tv' => ['4K TV', __('lucky_spin.tv')],
                default => [__('lucky_spin.gift'), __('lucky_spin.gift')],
            },
        };

        return [$art, ($prize['label'] ?? null) ?: $label, ($prize['name'] ?? null) ?: $name];
    }
}
