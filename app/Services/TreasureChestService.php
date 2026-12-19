<?php

namespace App\Services;

use App\Models\Product;
use App\Models\PurchaseCoupon;
use App\Models\Setting;
use App\Models\TreasureChestClaim;
use App\Models\TreasureKeyEntry;
use App\Models\User;
use App\Models\UserProduct;
use App\Models\Wallet;
use App\Services\Settings\TreasureChestSettings;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class TreasureChestService
{
    public const SETTING_ENABLED = 'treasure_chest_enabled';
    public const SETTING_START = 'treasure_chest_starts_at';
    public const SETTING_END = 'treasure_chest_ends_at';
    private const SETTING_ROUND = 'treasure_chest_round';
    private const SETTING_PAUSES = 'treasure_chest_pauses';

    public function __construct(private readonly WalletService $walletService)
    {
    }

    public static function currentRound(bool $lock = false): int
    {
        return (int) Setting::query()->where('key', self::SETTING_ROUND)
            ->when($lock, fn ($query) => $query->sharedLock())->firstOrFail()->value;
    }

    /** Serialize rule and schedule changes with live grants before reading any purchase snapshots. */
    public static function lockRound(): int
    {
        return (int) Setting::query()->where('key', self::SETTING_ROUND)->lockForUpdate()->firstOrFail()->value;
    }

    /** @return array{orders: int, keys: int}|null Null means another admin already changed the round. */
    public function startNewRound(int $expectedRound, ?string $start, ?string $end): ?array
    {
        return DB::transaction(function () use ($expectedRound, $start, $end): ?array {
            // Only one confirmation from a given round can advance it.
            $updated = Setting::query()->where('key', self::SETTING_ROUND)->where('value', (string) $expectedRound)
                ->update(['value' => (string) ($expectedRound + 1)]);
            if (! $updated) {
                return null;
            }

            $now = now(config('app.timezone'))->toDateTimeString();
            Setting::setValue(self::SETTING_START, $start ?: $now);
            Setting::setValue(self::SETTING_END, $end ?? '');
            Setting::setValue(self::SETTING_ENABLED, true);
            Setting::setValue(self::SETTING_PAUSES, '[]');

            return $start && $start <= $now
                ? $this->backfillPurchaseKeys($expectedRound + 1, $start, $now)
                : ['orders' => 0, 'keys' => 0];
        }, 3);
    }

    public function saveSchedule(array $data): array
    {
        return DB::transaction(function () use ($data): array {
            $round = self::lockRound();
            $enabled = (bool) $data['enabled'];
            $previous = $this->schedule();
            $wasEnabled = filter_var($previous[self::SETTING_ENABLED] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($enabled !== $wasEnabled) {
                $pauses = $this->pauses();
                $now = now(config('app.timezone'))->toDateTimeString();
                if (! $enabled) {
                    $pauses[] = [$now, null];
                } elseif ($pauses && $pauses[array_key_last($pauses)][1] === null) {
                    $pauses[array_key_last($pauses)][1] = $now;
                }
                Setting::setValue(self::SETTING_PAUSES, json_encode($pauses, JSON_THROW_ON_ERROR));
            }
            Setting::setValue(self::SETTING_START, $data['starts_at']);
            Setting::setValue(self::SETTING_END, $data['ends_at'] ?? '');
            Setting::setValue(self::SETTING_ENABLED, $enabled);
            Setting::setValue(TreasureChestSettings::SHOW_REWARDS, (bool) ($data['show_rewards'] ?? false));

            return $enabled && (! $wasEnabled || $data['starts_at'] < ($previous[self::SETTING_START] ?? ''))
                ? $this->backfillCurrentRound($round)
                : ['orders' => 0, 'keys' => 0];
        }, 3);
    }

    private function pauses(): array
    {
        return json_decode(Setting::getValue(self::SETTING_PAUSES, '[]'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array{orders: int, keys: int}|null */
    public function backfillCurrentRound(int $expectedRound, bool $dryRun = false): ?array
    {
        return DB::transaction(function () use ($expectedRound, $dryRun): ?array {
            if (self::lockRound() !== $expectedRound) {
                return null;
            }
            $schedule = $this->schedule();
            $now = now(config('app.timezone'));
            $start = $schedule[self::SETTING_START] ?? null;
            if (! $start || $this->activityStatus($schedule, $now) !== 'active') {
                return ['orders' => 0, 'keys' => 0];
            }

            return $this->backfillPurchaseKeys($expectedRound, $start, $now->toDateTimeString(), $dryRun);
        }, 3);
    }

    private function backfillPurchaseKeys(int $round, string $start, string $now, bool $dryRun = false): array
    {
        $rules = app(TreasureChestSettings::class)->rules()['products'];
        $totals = ['orders' => 0, 'keys' => 0];
        $orders = UserProduct::query()
            ->select(['user_products.id', 'user_products.user_id', 'user_products.meta', 'user_products.product_type_snapshot', 'buyers.referrer_id'])
            ->join('users as buyers', 'buyers.id', '=', 'user_products.user_id')
            ->whereColumn('buyers.referrer_id', '<>', 'buyers.id')
            ->whereBetween('user_products.purchased_at', [$start, $now])
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('treasure_key_entries')
                ->whereColumn('treasure_key_entries.user_product_id', 'user_products.id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('treasure_key_manual_purchases')
                ->whereColumn('treasure_key_manual_purchases.user_product_id', 'user_products.id'));
        foreach ($this->pauses() as [$from, $until]) {
            $orders->where(fn ($query) => $query->where('user_products.purchased_at', '<', $from)
                ->when($until, fn ($query) => $query->orWhere('user_products.purchased_at', '>=', $until)));
        }
        $orders->chunkById(500, function ($purchases) use ($rules, $round, $now, $dryRun, &$totals): void {
            $entries = [];
            foreach ($purchases as $purchase) {
                $keys = $this->purchaseKeys($purchase, $rules);
                if ($keys === 0) {
                    continue;
                }
                $entries[] = [
                    'round_number' => $round, 'user_product_id' => $purchase->id, 'is_backfill' => true,
                    'user_id' => $purchase->referrer_id, 'invited_user_id' => $purchase->user_id,
                    'keys' => $keys, 'created_at' => $now, 'updated_at' => $now,
                ];
                $totals['orders']++;
                $totals['keys'] += $keys;
            }
            if (! $dryRun && $entries) {
                TreasureKeyEntry::query()->insert($entries);
            }
        }, 'user_products.id', 'id');

        return $totals;
    }

    private function schedule(bool $lock = false): array
    {
        return Setting::query()->whereIn('key', [self::SETTING_ROUND, self::SETTING_ENABLED, self::SETTING_START, self::SETTING_END])
            ->when($lock, fn ($query) => $query->sharedLock())->pluck('value', 'key')->all();
    }

    public function isActiveAt(?CarbonInterface $time = null): bool
    {
        return $this->activityStatus($this->schedule(), $time) === 'active';
    }

    private function activityStatus(array $schedule, ?CarbonInterface $time = null): string
    {
        if (! filter_var($schedule[self::SETTING_ENABLED] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return 'closed';
        }
        $time ??= now();
        $start = $schedule[self::SETTING_START] ?? null;
        $end = $schedule[self::SETTING_END] ?? null;

        if ($start && $time->lt(Carbon::parse($start, config('app.timezone')))) {
            return 'scheduled';
        }
        if ($end && $time->gte(Carbon::parse($end, config('app.timezone')))) {
            return 'ended';
        }

        return 'active';
    }

    private function purchaseKeys(UserProduct $purchase, array $products): int
    {
        if ($purchase->product_type_snapshot === Product::TYPE_LIMITED_SPECIAL) {
            return 0;
        }

        $code = strtoupper(str_replace('-', '', $purchase->meta['product_code_snapshot'] ?? ''));
        // An explicitly configured product takes precedence over a weekend price fallback.
        foreach ($products as $product) {
            if ($code === strtoupper(str_replace('-', '', $product['code']))) {
                return $product['keys'];
            }
        }
        foreach ($products as $product) {
            // Weekend products may have custom production codes; match their original price too.
            $weekendMatch = $purchase->product_type_snapshot === Product::TYPE_WEEKEND_SPECIAL
                && $product['match_weekend_price']
                && (float) ($purchase->meta['original_price'] ?? 0) === (float) $product['price'];
            if ($weekendMatch) {
                return $product['keys'];
            }
        }

        return 0;
    }

    public function givePurchaseKeys(User $buyer, UserProduct $purchase): void
    {
        if (! $buyer->referrer_id) {
            return;
        }
        DB::transaction(function () use ($buyer, $purchase): void {
            $schedule = $this->schedule(lock: true);
            if ($this->activityStatus($schedule, $purchase->purchased_at) !== 'active') {
                return;
            }
            $keys = $this->purchaseKeys($purchase, app(TreasureChestSettings::class)->rules(lock: true)['products']);
            if ($keys === 0 || DB::table('treasure_key_manual_purchases')->where('user_product_id', $purchase->id)->exists()) {
                return;
            }
            $referrer = User::query()->whereKey($buyer->referrer_id)->lockForUpdate()->first();
            if (! $referrer || $referrer->id === $buyer->id) {
                return;
            }
            TreasureKeyEntry::query()->firstOrCreate(['user_product_id' => $purchase->id], [
                'round_number' => $schedule[self::SETTING_ROUND], 'is_backfill' => false,
                'user_id' => $referrer->id, 'invited_user_id' => $buyer->id, 'keys' => $keys,
            ]);
        }, 3);
    }

    public function totalKeys(User $user, ?int $round = null): int
    {
        $scope = ['user_id' => $user->id, 'round_number' => $round ?? self::currentRound()];

        return (int) TreasureKeyEntry::query()->where($scope)->sum('keys')
            + (int) TreasureChestClaim::query()->where($scope)->sum('keys');
    }

    public function keyHistory(User $user): LengthAwarePaginator
    {
        $round = self::currentRound();
        $entries = DB::table('treasure_key_entries as entries')
            ->leftJoin('users as buyers', 'buyers.id', '=', 'entries.invited_user_id')
            ->leftJoin('user_products as purchases', 'purchases.id', '=', 'entries.user_product_id')
            ->where('entries.user_id', $user->id)
            ->where('entries.round_number', $round)
            ->select(['entries.id', 'entries.keys', 'entries.created_at', 'buyers.username', 'purchases.meta'])
            ->selectRaw("CASE WHEN entries.user_product_id IS NOT NULL OR entries.invited_user_id IS NOT NULL THEN 'purchase' ELSE 'manual' END as source, NULL as chest_number");
        $claims = DB::table('treasure_chest_claims')
            ->where('round_number', $round)
            ->where('user_id', $user->id)->where('keys', '>', 0)
            ->select(['id', 'keys', 'created_at'])
            ->selectRaw("NULL as username, NULL as meta, 'chest' as source, chest_number");

        return DB::query()->fromSub($entries->unionAll($claims), 'history')
            ->orderByDesc('created_at')->orderByDesc('id')->orderBy('source')
            ->paginate(20)->through(function ($entry): array {
                $meta = json_decode($entry->meta ?? '{}', true) ?? [];

                return [
                    'keys' => (int) $entry->keys,
                    'source' => $entry->source,
                    'username' => $entry->username,
                    'product_code' => $meta['product_code_snapshot'] ?? null,
                    'product_name' => $meta['product_name_snapshot'] ?? null,
                    'chest_number' => $entry->chest_number === null ? null : (int) $entry->chest_number,
                    'created_at' => Carbon::parse($entry->created_at, config('app.timezone'))->toIso8601String(),
                ];
            });
    }

    public function claim(User $user, int $number, ?int $expectedRound = null): TreasureChestClaim
    {
        $prize = app(TreasureChestSettings::class)->rules()['prizes'][$number] ?? null;
        if (! $prize) {
            throw new RuntimeException(__('treasure_chest.invalid_chest'));
        }

        return DB::transaction(function () use ($user, $number, $prize, $expectedRound): TreasureChestClaim {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $schedule = $this->schedule(lock: true);
            $round = (int) $schedule[self::SETTING_ROUND];
            if ($expectedRound !== null && $expectedRound !== $round) {
                throw new RuntimeException(__('treasure_chest.round_changed'));
            }
            $identity = ['user_id' => $user->id, 'round_number' => $round, 'chest_number' => $number];
            $existing = TreasureChestClaim::query()->where($identity)->first();
            if ($existing) {
                return $existing;
            }
            $status = $this->activityStatus($schedule);
            if ($status !== 'active') {
                throw new RuntimeException(__('treasure_chest.'.$status));
            }
            if ($this->totalKeys($user, $round) < $prize['threshold']) {
                throw new RuntimeException(__('treasure_chest.not_enough_keys'));
            }
            $claim = TreasureChestClaim::query()->create($identity + $prize);
            if ($claim->amount > 0) {
                $this->walletService->credit(
                    user: $user, walletType: Wallet::TYPE_WITHDRAWABLE, transactionType: 'treasure_chest',
                    amount: $claim->amount, reference: $claim, remarks: 'Treasure chest '.$number,
                );
            }
            if ($claim->discount_percent > 0) {
                PurchaseCoupon::query()->create([
                    'user_id' => $user->id, 'treasure_chest_claim_id' => $claim->id,
                    'discount_percent' => $claim->discount_percent,
                ]);
            }

            return $claim;
        }, 3);
    }

    public function activity(User $user): array
    {
        $schedule = $this->schedule();
        $round = (int) $schedule[self::SETTING_ROUND];
        $claims = TreasureChestClaim::query()->where('user_id', $user->id)->where('round_number', $round)->orderBy('chest_number')->get();
        $keys = $this->totalKeys($user, $round);
        $status = $this->activityStatus($schedule);
        $enabled = $status === 'active';
        $chests = [];
        $rules = app(TreasureChestSettings::class)->rules();
        foreach ($rules['prizes'] as $number => $prize) {
            $claim = $claims->firstWhere('chest_number', $number);
            if ($claim) {
                $prize = $claim->only(['threshold', 'amount', 'keys', 'discount_percent']);
            }
            $chests[] = [
                'number' => $number, ...$prize, 'claimed' => $claim !== null,
                'claimable' => $enabled && ! $claim && $keys >= $prize['threshold'],
                'claimed_at' => $claim?->created_at->toIso8601String(),
            ];
        }

        return [
            'round_number' => $round,
            'enabled' => $enabled, 'total_keys' => $keys, 'chests' => $chests,
            'status' => $status, 'status_message' => $enabled ? null : __('treasure_chest.'.$status),
            'starts_at' => $schedule[self::SETTING_START] ?? null,
            'ends_at' => $schedule[self::SETTING_END] ?? null, 'timezone' => config('app.timezone'),
            'products' => $rules['products'],
            'show_rewards' => Setting::bool(TreasureChestSettings::SHOW_REWARDS),
            'invite_url' => url('/register?ref='.$user->referral_code),
        ];
    }
}
