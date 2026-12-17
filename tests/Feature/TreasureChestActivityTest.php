<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\TreasureChestConfiguration;
use App\Filament\Pages\TreasureKeyIssuanceRecords;
use App\Filament\Resources\TreasureChestClaims\Pages\ManageTreasureChestClaims;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\AdminUser;
use App\Models\Product;
use App\Models\PurchaseCoupon;
use App\Models\Setting;
use App\Models\TreasureChestClaim;
use App\Models\TreasureKeyEntry;
use App\Models\User;
use App\Models\UserProduct;
use App\Models\Wallet;
use App\Services\GoldenEggService;
use App\Services\ProductPurchaseService;
use App\Services\TreasureChestService;
use App\Services\Settings\TreasureChestSettings;
use Filament\Facades\Filament;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TreasureChestActivityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('SQLite PDO driver is unavailable.');
        }
        foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:'] as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        parent::setUp();
        app()->setLocale('en');
        config(['app.timezone' => 'Asia/Ho_Chi_Minh']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-01 12:00:00', 'Asia/Ho_Chi_Minh'));
    }

    public function test_defaults_closed_with_nine_chests_and_authentication_required(): void
    {
        $this->getJson('/api/v1/treasure-chest')->assertUnauthorized();
        $this->postJson('/api/v1/treasure-chest/claim', ['chest_number' => 1])->assertUnauthorized();
        $this->actingAs($this->user())->get('/treasure-chest')->assertOk()->assertSee('data-chest="9"', false);
        $this->postJson('/treasure-chest/claim', ['chest_number' => 1])->assertStatus(400);
        $this->getJson('/api/v1/app-config')->assertOk()->assertJsonPath('data.modules.treasure_chest', true);
        $this->assertDatabaseCount('treasure_chest_claims', 0);
    }

    #[DataProvider('products')]
    public function test_each_product_earns_keys_for_every_purchase_by_old_invitee(string $code, int $price, int $keys, string $type): void
    {
        $referrer = $this->user();
        $buyer = $this->user(['referrer_id' => $referrer->id, 'created_at' => now()->subYear()]);
        $product = $this->product($code, $price, $type);
        $this->fund($buyer);
        // Purchases before activation do not count, and do not prevent later purchases from counting.
        app(ProductPurchaseService::class)->purchase($buyer, $product);
        $this->open();
        $first = app(ProductPurchaseService::class)->purchase($buyer, $product);
        app(TreasureChestService::class)->givePurchaseKeys($buyer, $first);
        app(ProductPurchaseService::class)->purchase($buyer, $product);
        $this->assertSame($keys * 2, app(TreasureChestService::class)->totalKeys($referrer));
        $this->assertSame(0, app(TreasureChestService::class)->totalKeys($buyer));
        $this->assertDatabaseCount('treasure_key_entries', 2);
    }

    public static function products(): array
    {
        return [
            ['T1', 450000, 1, Product::TYPE_NORMAL],
            ['W2', 1950000, 2, Product::TYPE_NORMAL],
            ['WS-1', 2300000, 3, Product::TYPE_WEEKEND_SPECIAL],
            ['WP-1', 3600000, 4, Product::TYPE_WEEKEND_SPECIAL],
            ['WS-2', 5500000, 6, Product::TYPE_WEEKEND_SPECIAL],
            ['WP-2', 6850000, 8, Product::TYPE_WEEKEND_SPECIAL],
            ['W3', 9550000, 12, Product::TYPE_NORMAL],
            ['W4', 19500000, 20, Product::TYPE_NORMAL],
            ['W5', 38500000, 40, Product::TYPE_NORMAL],
            ['PRODUCTION-WEEKEND', 2300000, 3, Product::TYPE_WEEKEND_SPECIAL],
        ];
    }

    public function test_purchase_window_uses_vietnam_time_and_includes_start_but_excludes_end(): void
    {
        $referrer = $this->user();
        $buyer = $this->user(['referrer_id' => $referrer->id]);
        $this->fund($buyer);
        $this->open();
        Setting::setValue(TreasureChestService::SETTING_START, '2026-11-01 00:00:00');
        Setting::setValue(TreasureChestService::SETTING_END, '2026-11-02 00:00:00');
        $product = $this->product();
        foreach ([['2026-10-31 16:59:59', 0], ['2026-10-31 17:00:00', 1], ['2026-11-01 16:59:59', 2], ['2026-11-01 17:00:00', 2]] as [$utc, $expected]) {
            $this->travelTo(\Illuminate\Support\Carbon::parse($utc, 'UTC')->timezone('Asia/Ho_Chi_Minh'));
            app(ProductPurchaseService::class)->purchase($buyer, $product);
            $this->assertSame($expected, app(TreasureChestService::class)->totalKeys($referrer));
        }
        $this->actingAs($referrer)->postJson('/treasure-chest/claim', ['chest_number' => 1])->assertStatus(400);
    }

    public function test_bonus_keys_unlock_later_chests_and_each_reward_is_paid_only_once(): void
    {
        $this->open();
        $user = $this->user();
        $this->keys($user, 6);
        $this->actingAs($user);
        $this->postJson('/treasure-chest/claim', ['chest_number' => 5])->assertStatus(400);
        $this->postJson('/treasure-chest/claim', ['chest_number' => 4])->assertOk()->assertJsonPath('data.activity.total_keys', 8);
        $this->postJson('/treasure-chest/claim', ['chest_number' => 5])->assertOk()->assertJsonPath('data.activity.total_keys', 13);
        $this->postJson('/treasure-chest/claim', ['chest_number' => 6])->assertOk();
        $this->postJson('/treasure-chest/claim', ['chest_number' => 7])->assertStatus(400);
        $this->keys($user, 19); // 25 purchased keys + 7 bonus keys = 32.
        $this->postJson('/treasure-chest/claim', ['chest_number' => 8])->assertOk()->assertJsonPath('data.activity.total_keys', 40);
        foreach ([1, 2, 3, 7, 9] as $number) {
            $this->postJson('/treasure-chest/claim', ['chest_number' => $number])->assertOk();
        }
        Setting::setValue(TreasureChestService::SETTING_ENABLED, false);
        foreach (range(1, 9) as $number) {
            // Lost responses remain safely retryable even after the activity closes.
            $this->postJson('/treasure-chest/claim', ['chest_number' => $number, 'amount' => 9999999])->assertOk();
        }
        $this->assertSame(60, app(TreasureChestService::class)->totalKeys($user));
        $this->assertDatabaseCount('treasure_chest_claims', 9);
        $this->assertDatabaseCount('purchase_coupons', 3);
        $this->assertDatabaseCount('wallet_transactions', 5);
        $this->assertEquals(1020000, $user->wallets()->where('type', Wallet::TYPE_WITHDRAWABLE)->value('balance'));
        $this->assertSame([10, 15, 20], PurchaseCoupon::query()->orderBy('discount_percent')->pluck('discount_percent')->map(fn ($v) => (int) $v)->all());
    }

    public function test_api_cannot_claim_for_another_user_or_spoof_keys_and_retries_are_idempotent(): void
    {
        $this->open();
        $owner = $this->user();
        $other = $this->user();
        $this->keys($owner, 1);
        Sanctum::actingAs($other);
        $this->postJson('/api/v1/treasure-chest/claim', ['chest_number' => 1, 'user_id' => $owner->id, 'total_keys' => 40, 'is_virtual' => true])->assertStatus(400);
        $this->postJson('/api/v1/treasure-chest/claim', ['chest_number' => 10])->assertUnprocessable();
        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/treasure-chest')->assertOk()->assertJsonCount(9, 'data.chests');
        foreach (range(1, 2) as $attempt) {
            $this->postJson('/api/v1/treasure-chest/claim', ['chest_number' => 1])->assertOk()->assertJsonPath('data.activity.total_keys', 1);
        }
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseHas('wallet_transactions', ['user_id' => $owner->id, 'amount' => 70000]);
    }

    public function test_chest_coupon_works_at_checkout_and_keys_use_original_weekend_price(): void
    {
        $this->open();
        $referrer = $this->user();
        $buyer = $this->user(['referrer_id' => $referrer->id]);
        $this->keys($buyer, 12);
        app(TreasureChestService::class)->claim($buyer, 6);
        $coupon = PurchaseCoupon::query()->sole();
        $this->assertNull($coupon->golden_egg_draw_id);
        $this->fund($buyer);
        $product = $this->product('CUSTOM-WEEKEND', 2300000, Product::TYPE_WEEKEND_SPECIAL);
        Sanctum::actingAs($buyer);
        $this->postJson('/api/v1/products/'.$product->id.'/purchase', ['wallet_type' => Wallet::TYPE_RECHARGE, 'coupon_id' => $coupon->id])->assertCreated();
        $this->assertDatabaseHas('user_products', ['user_id' => $buyer->id, 'price_snapshot' => 2070000]);
        $this->assertNotNull($coupon->fresh()->used_at);
        $this->assertSame(3, app(TreasureChestService::class)->totalKeys($referrer));
        $this->postJson('/api/v1/products/'.$product->id.'/purchase', ['wallet_type' => Wallet::TYPE_RECHARGE, 'coupon_id' => $coupon->id])->assertStatus(400);
        $this->assertSame(1, UserProduct::query()->count());
    }

    public function test_failed_purchase_does_not_grant_keys(): void
    {
        $this->open();
        $referrer = $this->user();
        $buyer = $this->user(['referrer_id' => $referrer->id]);
        Sanctum::actingAs($buyer);
        $this->postJson('/api/v1/products/'.$this->product()->id.'/purchase', ['wallet_type' => Wallet::TYPE_RECHARGE])->assertStatus(400);
        $this->assertDatabaseCount('treasure_key_entries', 0);
        $this->assertDatabaseCount('user_products', 0);
    }

    public function test_combined_reward_failure_rolls_back_cash_coupon_and_claim(): void
    {
        $this->open();
        $user = $this->user();
        $this->keys($user, 40);
        PurchaseCoupon::creating(function (): void {
            throw new RuntimeException('Coupon unavailable');
        });
        try {
            app(TreasureChestService::class)->claim($user, 9);
            $this->fail('Expected failure');
        } catch (RuntimeException $exception) {
            $this->assertSame('Coupon unavailable', $exception->getMessage());
        } finally {
            PurchaseCoupon::flushEventListeners();
        }
        $this->assertDatabaseCount('treasure_chest_claims', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('purchase_coupons', 0);
        $this->assertSame(40, app(TreasureChestService::class)->totalKeys($user));
    }

    public function test_unlisted_products_do_not_earn_keys(): void
    {
        $this->open();
        $referrer = $this->user();
        $buyer = $this->user(['referrer_id' => $referrer->id]);
        $this->fund($buyer);
        app(ProductPurchaseService::class)->purchase($buyer, $this->product('UNLISTED'));
        $this->assertDatabaseCount('treasure_key_entries', 0);
    }

    #[DataProvider('virtualReferrals')]
    public function test_virtual_accounts_earn_purchase_keys_and_claim_rewards_once(bool $virtualReferrer, bool $virtualBuyer): void
    {
        $this->open();
        $referrer = $this->user(['is_virtual' => $virtualReferrer]);
        $buyer = $this->user(['referrer_id' => $referrer->id, 'is_virtual' => $virtualBuyer]);
        $this->fund($buyer);
        $product = $this->product('W4', 19500000);
        $purchase = app(ProductPurchaseService::class)->purchase($buyer, $product);
        app(TreasureChestService::class)->givePurchaseKeys($buyer, $purchase);
        app(ProductPurchaseService::class)->purchase($buyer, $product);
        $this->assertSame(40, app(TreasureChestService::class)->totalKeys($referrer));
        $this->assertDatabaseCount('treasure_key_entries', 2);
        $this->actingAs($referrer)->getJson('/api/v1/treasure-chest')->assertOk()
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.status', 'active');
        foreach (range(1, 2) as $attempt) {
            $this->postJson('/treasure-chest/claim', ['chest_number' => 9])->assertOk()
                ->assertJsonPath('data.activity.total_keys', 60);
        }
        $this->assertDatabaseCount('treasure_chest_claims', 1);
        $this->assertDatabaseCount('purchase_coupons', 1);
        $this->assertEquals(500000, $referrer->wallets()->where('type', Wallet::TYPE_WITHDRAWABLE)->value('balance'));
    }

    public static function virtualReferrals(): array
    {
        return [[true, false], [false, true], [true, true]];
    }

    public function test_admin_settings_require_permission_and_validate_dates(): void
    {
        $admin = AdminUser::query()->create(['username' => 'chest-admin', 'password' => 'password', 'status' => 'active']);
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ManageTreasureChestClaims::class)->assertForbidden();
        $admin->givePermissionTo(Permission::findOrCreate('Manage:TreasureChest', 'admin'));
        $manager = Livewire::test(ManageTreasureChestClaims::class)->assertOk();
        $manager->callAction('activity_settings', [
            'enabled' => true, 'starts_at' => '2026-11-01 00:00:00', 'ends_at' => '2026-10-31 00:00:00',
        ])->assertHasActionErrors(['ends_at']);
        $this->assertFalse(Setting::bool(TreasureChestService::SETTING_ENABLED));
        Livewire::test(ManageTreasureChestClaims::class)->callAction('activity_settings', [
            'enabled' => true, 'starts_at' => '2026-11-01 00:00:00', 'ends_at' => '2026-11-02 00:00:00',
        ])->assertHasNoActionErrors();
        $this->assertTrue(app(TreasureChestService::class)->isActiveAt());
        $this->assertSame('2026-11-01 00:00:00', Setting::getValue(TreasureChestService::SETTING_START));
    }

    public function test_dashboard_settings_open_member_activity_and_share_settings_with_claims_page(): void
    {
        $admin = AdminUser::query()->create(['username' => 'chest-dashboard', 'password' => 'password', 'status' => 'active']);
        $admin->givePermissionTo(Permission::findOrCreate('Manage:TreasureChest', 'admin'));
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(Dashboard::class)
            ->assertActionVisible('treasureChestSettings')
            ->callAction('treasureChestSettings', [
                'enabled' => true, 'starts_at' => '2026-11-01 00:00:00', 'ends_at' => '2026-10-31 00:00:00',
            ])->assertHasActionErrors(['ends_at']);
        $this->assertFalse(Setting::bool(TreasureChestService::SETTING_ENABLED));

        Livewire::test(Dashboard::class)->callAction('treasureChestSettings', [
            'enabled' => true, 'starts_at' => '2026-11-01 00:00:00', 'ends_at' => null,
        ])->assertHasNoActionErrors();
        $this->assertFalse(Setting::bool(GoldenEggService::SETTING_ENABLED));
        $user = $this->user();
        $this->keys($user, 1);
        $this->actingAs($user, 'web')->getJson('/api/v1/treasure-chest')->assertOk()
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.chests.0.claimable', true);

        Livewire::test(ManageTreasureChestClaims::class)->mountAction('activity_settings')
            ->assertActionDataSet(['enabled' => true, 'starts_at' => '2026-11-01 00:00:00', 'ends_at' => null])
            ->setActionData(['enabled' => false])->callMountedAction()->assertHasNoActionErrors();
        Livewire::test(Dashboard::class)->mountAction('treasureChestSettings')
            ->assertActionDataSet(['enabled' => false]);
        $this->getJson('/api/v1/treasure-chest')->assertOk()->assertJsonPath('data.status', 'closed');
    }

    public function test_dashboard_settings_cannot_be_used_without_treasure_permission(): void
    {
        $admin = AdminUser::query()->create(['username' => 'chest-viewer', 'password' => 'password', 'status' => 'active']);
        $admin->givePermissionTo(Permission::findOrCreate('Manage:GoldenEgg', 'admin'));
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(Dashboard::class)->assertActionHidden('treasureChestSettings')
            ->call('mountAction', 'treasureChestSettings')->assertActionNotMounted('treasureChestSettings');
        $this->assertFalse(Setting::bool(TreasureChestService::SETTING_ENABLED));
    }

    #[DataProvider('unavailableStatuses')]
    public function test_unavailable_activity_explains_the_reason_on_web_and_api(bool $enabled, bool $virtual, ?string $start, ?string $end, string $status): void
    {
        Setting::setValue(TreasureChestService::SETTING_ENABLED, $enabled);
        Setting::setValue(TreasureChestService::SETTING_START, $start ?? '');
        Setting::setValue(TreasureChestService::SETTING_END, $end ?? '');
        $user = $this->user(['is_virtual' => $virtual]);
        $this->keys($user, 40);
        $message = __('treasure_chest.'.$status);
        $this->actingAs($user)->get('/treasure-chest')->assertOk()->assertSee($message);
        $this->getJson('/api/v1/treasure-chest')->assertOk()
            ->assertJsonPath('data.status', $status)->assertJsonPath('data.status_message', $message)
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.chests.0.claimable', false);
        $this->postJson('/treasure-chest/claim', ['chest_number' => 1])->assertStatus(400)->assertJsonPath('message', $message);
        $this->assertDatabaseCount('treasure_chest_claims', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public static function unavailableStatuses(): array
    {
        return [
            'switch off' => [false, false, null, null, 'closed'],
            'before start' => [true, false, '2026-11-01 12:00:01', null, 'scheduled'],
            'at end' => [true, false, null, '2026-11-01 12:00:00', 'ended'],
            'virtual account before start' => [true, true, '2026-11-01 12:00:01', null, 'scheduled'],
            'virtual account after end' => [true, true, null, '2026-11-01 12:00:00', 'ended'],
            'virtual account while closed' => [false, true, null, null, 'closed'],
        ];
    }

    public function test_admin_can_add_virtual_keys_with_audit_details_without_resetting_claims(): void
    {
        $admin = $this->keyAdmin();
        $virtual = $this->user(['is_virtual' => true]);
        $this->keys($virtual, 1);
        $this->open();
        app(TreasureChestService::class)->claim($virtual, 1);
        Livewire::test(ListUsers::class)
            ->assertActionVisible(TestAction::make('addTreasureKeys')->table($virtual))
            ->mountAction(TestAction::make('addTreasureKeys')->table($virtual))
            ->assertMountedActionModalSee('Current total: 1 keys.')
            ->setActionData(['keys' => 39, 'remarks' => 'Demo account setup'])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertDatabaseHas('treasure_key_entries', [
            'user_id' => $virtual->id, 'keys' => 39, 'admin_user_id' => $admin->id,
            'remarks' => 'Demo account setup', 'user_product_id' => null,
        ]);
        $this->assertSame(40, app(TreasureChestService::class)->totalKeys($virtual));
        $this->assertTrue(app(TreasureChestService::class)->activity($virtual)['enabled']);
        $activity = app(TreasureChestService::class)->activity($virtual);
        $this->assertTrue($activity['chests'][0]['claimed']);
        $this->assertTrue($activity['chests'][8]['claimable']);
        app(TreasureChestService::class)->claim($virtual, 9);
        app(TreasureChestService::class)->claim($virtual, 9);
        $this->assertSame(60, app(TreasureChestService::class)->totalKeys($virtual));
        $this->assertDatabaseCount('treasure_chest_claims', 2);
        $this->assertDatabaseCount('purchase_coupons', 1);
    }

    public function test_manual_keys_reject_invalid_quantities_and_require_remarks(): void
    {
        $this->open();
        $this->keyAdmin();
        $virtual = $this->user(['is_virtual' => true]);
        foreach ([0, -1, 1.5, 'abc', 4294967296] as $keys) {
            Livewire::test(ListUsers::class)
                ->callAction(TestAction::make('addTreasureKeys')->table($virtual), ['keys' => $keys, 'remarks' => 'Demo'])
                ->assertHasActionErrors(['keys']);
        }
        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('addTreasureKeys')->table($virtual), ['keys' => 40, 'remarks' => ''])
            ->assertHasActionErrors(['remarks']);
        $this->assertDatabaseCount('treasure_key_entries', 0);
    }

    public function test_admin_can_add_keys_to_a_regular_member_in_the_current_round(): void
    {
        $admin = $this->keyAdmin();
        $real = $this->user();
        $service = app(TreasureChestService::class);
        $service->startNewRound(1, null, null);
        Livewire::test(ListUsers::class)
            ->assertActionVisible(TestAction::make('addTreasureKeys')->table($real))
            ->callAction(TestAction::make('addTreasureKeys')->table($real), ['keys' => 4, 'remarks' => 'Purchase adjustment'])
            ->assertHasNoActionErrors();
        $this->assertDatabaseHas('treasure_key_entries', [
            'user_id' => $real->id, 'round_number' => 2, 'keys' => 4,
            'admin_user_id' => $admin->id, 'remarks' => 'Purchase adjustment',
        ]);
        $this->assertSame(4, $service->totalKeys($real));
        $this->assertTrue($service->activity($real)['chests'][2]['claimable']);
    }

    public function test_manual_keys_require_permissions_for_both_account_types(): void
    {
        $this->open();
        $admin = $this->keyAdmin();
        $real = $this->user();
        $virtual = $this->user(['is_virtual' => true]);
        foreach (['Manage:TreasureChest', 'Update:User'] as $permission) {
            $admin->revokePermissionTo($permission);
            foreach ([$real, $virtual] as $member) {
                Livewire::test(ListUsers::class)
                    ->assertActionHidden(TestAction::make('addTreasureKeys')->table($member))
                    ->mountAction(TestAction::make('addTreasureKeys')->table($member))
                    ->assertActionNotMounted('addTreasureKeys');
            }
            $admin->givePermissionTo($permission);
        }
        $this->assertDatabaseCount('treasure_key_entries', 0);
    }

    public function test_manual_keys_respect_support_user_scope(): void
    {
        $this->open();
        $admin = $this->keyAdmin();
        $root = $this->user();
        $own = $this->user(['is_virtual' => true, 'referrer_id' => $root->id]);
        $other = $this->user(['is_virtual' => true]);
        $admin->update(['managed_user_id' => $root->id]);
        $admin->assignRole(Role::findOrCreate('Support', 'admin'));
        Livewire::test(ListUsers::class)->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$other])
            ->mountAction(TestAction::make('addTreasureKeys')->table($other))->assertActionNotMounted('addTreasureKeys');
        $this->assertDatabaseCount('treasure_key_entries', 0);
    }

    public function test_manual_keys_cannot_be_submitted_after_dashboard_switch_is_turned_off(): void
    {
        $this->open();
        $this->keyAdmin();
        $virtual = $this->user(['is_virtual' => true]);
        $page = Livewire::test(ListUsers::class)
            ->mountAction(TestAction::make('addTreasureKeys')->table($virtual))
            ->setActionData(['keys' => 40, 'remarks' => 'Demo']);
        Setting::setValue(TreasureChestService::SETTING_ENABLED, false);
        $page->callMountedAction();
        $this->assertDatabaseCount('treasure_key_entries', 0);
        Livewire::test(ListUsers::class)
            ->assertActionHidden(TestAction::make('addTreasureKeys')->table($virtual))
            ->mountAction(TestAction::make('addTreasureKeys')->table($virtual))
            ->assertActionNotMounted('addTreasureKeys');
    }

    public function test_migration_keeps_existing_keys_claims_and_coupon_links_in_round_one(): void
    {
        $migration = require database_path('migrations/2026_12_15_000003_add_treasure_chest_rounds.php');
        $migration->down();
        $member = $this->user();
        $this->keys($member, 40);
        $claim = TreasureChestClaim::query()->create([
            'user_id' => $member->id, 'chest_number' => 9, ...config('treasure_chest.prizes.9'),
        ]);
        $coupon = PurchaseCoupon::query()->create([
            'user_id' => $member->id, 'treasure_chest_claim_id' => $claim->id, 'discount_percent' => 20,
        ]);

        $migration->up();
        $activity = app(TreasureChestService::class)->activity($member);
        $this->assertSame(1, $activity['round_number']);
        $this->assertSame(60, $activity['total_keys']);
        $this->assertTrue($activity['chests'][8]['claimed']);
        $this->assertDatabaseHas('treasure_chest_claims', ['id' => $claim->id, 'round_number' => 1]);
        $this->assertDatabaseHas('purchase_coupons', ['id' => $coupon->id, 'treasure_chest_claim_id' => $claim->id]);
    }

    public function test_new_round_resets_progress_but_preserves_awards_and_per_round_history(): void
    {
        $this->keyAdmin();
        $this->open();
        $service = app(TreasureChestService::class);
        $member = $this->user();
        $buyer = $this->user(['referrer_id' => $member->id]);
        $this->fund($buyer);
        $product = $this->product('W5', 38500000);
        $purchase = app(ProductPurchaseService::class)->purchase($buyer, $product);
        $old = $service->claim($member, 9);
        $this->assertSame(60, $service->totalKeys($member));
        $settings = app(TreasureChestSettings::class);
        $rules = $settings->formData();
        $rules['show_rewards'] = true;
        $rules['prizes'][9]['amount'] = 100000;
        $settings->save($rules);
        Setting::setValue(TreasureChestService::SETTING_END, '2026-11-01 13:00:00');

        $page = Livewire::test(TreasureChestConfiguration::class)->assertActionVisible('startNewRound')
            ->mountAction('startNewRound')->assertMountedActionModalSee('Start treasure chest round 2?')
            ->assertMountedActionModalSee(__('treasure_chest.round_reset'))
            ->assertMountedActionModalSee(__('treasure_chest.round_retained'));
        $this->assertSame(1, TreasureChestService::currentRound());
        $page->callMountedAction()->assertHasNoActionErrors()->assertSet('roundNumber', 2);

        $activity = $service->activity($member);
        $this->assertTrue($activity['enabled']);
        $this->assertTrue($activity['show_rewards']);
        $this->assertEmpty($activity['ends_at']);
        $this->assertSame(0, $activity['total_keys']);
        $this->assertSame(0, $service->keyHistory($member)->total());
        $this->assertSame(array_fill(0, 9, false), array_column($activity['chests'], 'claimed'));
        $this->assertSame(array_fill(0, 9, false), array_column($activity['chests'], 'claimable'));
        $this->assertDatabaseHas('purchase_coupons', ['treasure_chest_claim_id' => $old->id]);
        $this->assertEquals(500000, $member->wallets()->where('type', Wallet::TYPE_WITHDRAWABLE)->value('balance'));
        $service->givePurchaseKeys($buyer, $purchase);
        $this->assertSame(0, $service->totalKeys($member));

        app(ProductPurchaseService::class)->purchase($buyer, $product);
        $this->assertSame(40, $service->totalKeys($member));
        $this->actingAs($member, 'web')->postJson('/treasure-chest/claim', ['chest_number' => 9, 'round_number' => 1])
            ->assertStatus(400);
        $this->assertDatabaseCount('treasure_chest_claims', 1);
        $new = $service->claim($member, 9, 2);
        $this->assertSame($new->id, $service->claim($member, 9, 2)->id);
        $this->assertSame(2, $service->keyHistory($member)->total());
        $this->assertDatabaseCount('purchase_coupons', 2);
        $this->assertEquals(600000, $member->wallets()->where('type', Wallet::TYPE_WITHDRAWABLE)->value('balance'));
        Livewire::test(ManageTreasureChestClaims::class)->filterTable('round_number', 1)
            ->assertCanSeeTableRecords([$old])->assertCanNotSeeTableRecords([$new]);
    }

    public function test_backdated_round_grants_only_unrewarded_orders_since_the_selected_start(): void
    {
        $this->keyAdmin();
        $referrer = $this->user(['is_virtual' => true]);
        $buyer = $this->user(['referrer_id' => $referrer->id]);
        $this->fund($buyer);
        $product = $this->product();
        $purchases = app(ProductPurchaseService::class);
        $this->open();
        $paid = $purchases->purchase($buyer, $product);
        $paid->update(['purchased_at' => '2026-11-01 01:00:00']);
        Setting::setValue(TreasureChestService::SETTING_ENABLED, false);

        $purchases->purchase($buyer, $product)->update(['purchased_at' => '2026-10-31 23:59:59']);
        $first = $purchases->purchase($buyer, $product);
        $first->update(['purchased_at' => '2026-11-01 00:00:00', 'status' => 'expired']);
        $purchases->purchase($buyer, $product)->update(['purchased_at' => '2026-11-01 12:00:00']);
        $purchases->purchase($buyer, $product)->update(['purchased_at' => '2026-11-01 12:00:01']);
        $purchases->purchase($buyer, $this->product('OTHER'))->update(['purchased_at' => '2026-11-01 02:00:00']);
        $weekend = $this->product('SPECIAL', 2300000, Product::TYPE_WEEKEND_SPECIAL);
        $purchases->purchase($buyer, $weekend)->update(['purchased_at' => '2026-11-01 04:00:00']);
        $settings = app(TreasureChestSettings::class);
        $rules = $settings->formData();
        $rules['products'][0]['keys'] = 4;
        $settings->save($rules);

        $start = ['starts_at' => '2026-11-01 00:00:00'];
        Livewire::test(TreasureChestConfiguration::class)->callAction('startNewRound', $start)
            ->assertHasNoActionErrors()->assertSet('roundNumber', 2);
        $service = app(TreasureChestService::class);
        $this->assertSame($start['starts_at'], Setting::getValue(TreasureChestService::SETTING_START));
        $this->assertSame(11, $service->totalKeys($referrer));
        $this->assertSame(3, $service->keyHistory($referrer)->total());
        $this->assertDatabaseHas('treasure_key_entries', ['round_number' => 1, 'user_product_id' => $paid->id, 'keys' => 1]);
        $this->assertDatabaseHas('treasure_key_entries', [
            'round_number' => 2, 'user_product_id' => $first->id, 'keys' => 4,
            'user_id' => $referrer->id, 'invited_user_id' => $buyer->id,
        ]);
        $service->givePurchaseKeys($buyer, $first);
        $this->assertSame(11, $service->totalKeys($referrer));

        Livewire::test(TreasureChestConfiguration::class)->callAction('startNewRound', $start)
            ->assertHasNoActionErrors()->assertSet('roundNumber', 3);
        $this->assertSame(0, $service->totalKeys($referrer));
        $this->assertDatabaseCount('treasure_key_entries', 4);
    }

    public function test_backdated_round_cannot_end_in_the_past(): void
    {
        $this->keyAdmin();
        Livewire::test(TreasureChestConfiguration::class)->callAction('startNewRound', [
            'starts_at' => '2026-11-01 00:00:00', 'ends_at' => '2026-11-01 11:59:59',
        ])->assertHasActionErrors(['ends_at']);
        $this->assertSame(1, TreasureChestService::currentRound());
    }

    public function test_key_issuance_report_separates_rounds_and_links_to_filtered_purchase_snapshots(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set(config('app.timezone'));
        $this->beforeApplicationDestroyed(fn () => date_default_timezone_set($timezone));
        $this->keyAdmin();
        $owner = $this->user(['username' => 'key-owner']);
        $other = $this->user(['username' => 'another-member']);
        $buyer = $this->user(['referrer_id' => $owner->id, 'username' => 'invited-buyer']);
        $this->keys($owner, 9);
        $this->keys($other, 2);
        $this->fund($buyer);
        $product = $this->product('W2', 1950000);
        $product->update(['name' => 'Original product']);
        $order = app(ProductPurchaseService::class)->purchase($buyer, $product);
        $order->update(['purchased_at' => '2026-11-01 08:25:31']);
        app(TreasureChestService::class)->startNewRound(1, '2026-11-01 00:00:00', null);
        $order->delete();
        $product->update(['name' => 'Renamed product']);
        app(ProductPurchaseService::class)->purchase($buyer, $product);
        TreasureKeyEntry::create(['user_id' => $owner->id, 'round_number' => 2, 'keys' => 3, 'remarks' => 'Manual']);
        TreasureKeyEntry::create(['user_id' => $owner->id, 'round_number' => 2, 'keys' => 5, 'invited_user_id' => $buyer->id]);
        app(TreasureChestService::class)->claim($owner, 4);
        app(TreasureChestService::class)->claim($owner, 1);

        $page = Livewire::test(TreasureKeyIssuanceRecords::class)->assertOk()->assertCountTableRecords(3)
            ->searchTable('key-owner')->assertCountTableRecords(2)->filterTable('round_number', 2)->assertCountTableRecords(1);
        $row = $page->instance()->getTableRecords()->getCollection()->sole();
        foreach (['total_keys' => 14, 'backfill_keys' => 2, 'live_keys' => 2, 'manual_keys' => 3, 'chest_keys' => 2, 'legacy_keys' => 5] as $field => $count) {
            $this->assertEquals($count, $row->$field, $field);
        }
        $url = TreasureKeyIssuanceRecords::getUrl(['recipient' => $owner->id, 'round' => 2, 'source' => 'backfill']);
        $page->filterTable('source', 'backfill')->assertSeeHtml($url);
        $this->assertEquals(2, $page->instance()->getTableRecords()->first()->total_keys);
        $this->get($url)->assertOk()->assertSee('invited-buyer')->assertSee('W2 · Original product')
            ->assertSee('2026-11-01 08:25:31')->assertSee('2026-11-01 12:00:00')->assertDontSee('Renamed product');
        Livewire::withQueryParams(['recipient' => $owner->id, 'round' => 2])
            ->test(TreasureKeyIssuanceRecords::class)->assertCountTableRecords(5)->assertSee('Renamed product')
            ->searchTable('invited-buyer')->assertCountTableRecords(3);
    }

    public function test_key_issuance_report_restricts_both_summary_and_direct_detail_links(): void
    {
        $admin = $this->keyAdmin();
        $root = $this->user();
        $own = $this->user(['referrer_id' => $root->id]);
        $other = $this->user();
        $this->keys($own, 1);
        $this->keys($other, 2);
        $admin->update(['managed_user_id' => $root->id]);
        $admin->assignRole(Role::findOrCreate('Support', 'admin'));
        Livewire::test(TreasureKeyIssuanceRecords::class)->assertCountTableRecords(1)
            ->assertSee($own->username)->assertDontSee($other->username);
        $this->get(TreasureKeyIssuanceRecords::getUrl(['recipient' => $other->id]))->assertNotFound();
        $admin->revokePermissionTo('Manage:TreasureChest');
        $this->get(TreasureKeyIssuanceRecords::getUrl())->assertForbidden();
        $this->get(TreasureKeyIssuanceRecords::getUrl(['recipient' => $own->id]))->assertForbidden();
    }

    public function test_new_round_validates_schedule_and_rejects_stale_confirmations_and_manual_keys(): void
    {
        $this->keyAdmin();
        $this->open();
        $virtual = $this->user(['is_virtual' => true]);
        $this->keys($virtual, 10);
        $manualAction = TestAction::make('addTreasureKeys')->table($virtual);
        $manual = Livewire::test(ListUsers::class)->mountAction($manualAction)
            ->setActionData(['keys' => 12, 'remarks' => 'Old round']);
        $stale = Livewire::test(TreasureChestConfiguration::class)->mountAction('startNewRound');
        $start = now(config('app.timezone'))->addDay();
        $end = $start->copy()->addDay();
        $page = Livewire::test(TreasureChestConfiguration::class)->mountAction('startNewRound');
        $page->setActionData(['starts_at' => $start->toDateTimeString(), 'ends_at' => $start->toDateTimeString()])
            ->callMountedAction()->assertHasActionErrors(['ends_at']);
        $this->assertSame(1, TreasureChestService::currentRound());
        $page->setActionData(['ends_at' => $end->toDateTimeString()])->callMountedAction()->assertHasNoActionErrors();
        $stale->callMountedAction()->assertNotified(__('treasure_chest.round_changed'));
        $manual->callMountedAction()->assertNotified(__('treasure_chest.round_changed'));
        $service = app(TreasureChestService::class);
        $this->assertSame(2, TreasureChestService::currentRound());
        $this->assertSame(0, $service->totalKeys($virtual));
        $this->assertFalse($service->isActiveAt());
        $this->assertTrue($service->isActiveAt($start));
        $this->assertFalse($service->isActiveAt($end));
        $this->travelTo($start);
        Livewire::test(ListUsers::class)->callAction($manualAction, ['keys' => 3, 'remarks' => 'New round'])
            ->assertHasNoActionErrors();
        $this->assertSame(3, $service->totalKeys($virtual));
    }

    public function test_configuration_page_loads_defaults_and_saves_custom_rewards_and_product_rules(): void
    {
        $this->keyAdmin();
        $custom = $this->product('NEW-PRODUCT', 123000);
        $settings = app(TreasureChestSettings::class);
        $data = $settings->formData();
        $this->assertSame(config('treasure_chest.prizes'), $data['prizes']);
        $this->assertFalse($data['show_rewards']);
        $data['show_rewards'] = true;
        $data['prizes'][1] = ['threshold' => 3, 'amount' => 12345, 'keys' => 2, 'discount_percent' => 7.5];
        $data['products'] = [['code' => $custom->code, 'price' => 123000, 'keys' => 3, 'match_weekend_price' => false]];
        Livewire::test(TreasureChestConfiguration::class)->assertOk()->set('data.products', [])
            ->fillForm($data)->call('save')->assertHasNoFormErrors();
        $this->assertSame(3, $settings->rules()['prizes'][1]['threshold']);
        $this->assertCount(1, $settings->rules()['products']);
        $referrer = $this->user();
        $buyer = $this->user(['referrer_id' => $referrer->id]);
        $this->fund($buyer);
        $this->open();
        app(ProductPurchaseService::class)->purchase($buyer, $this->product());
        $this->assertSame(0, app(TreasureChestService::class)->totalKeys($referrer));
        app(ProductPurchaseService::class)->purchase($buyer, $custom);
        $claim = app(TreasureChestService::class)->claim($referrer, 1);
        $this->assertEquals(12345, $claim->amount);
        $this->assertEquals(7.5, PurchaseCoupon::query()->sole()->discount_percent);
        $this->assertSame(5, app(TreasureChestService::class)->totalKeys($referrer));
        $this->assertEquals(12345, $referrer->wallets()->where('type', Wallet::TYPE_WITHDRAWABLE)->value('balance'));

        $data['prizes'][1] = ['threshold' => 99, 'amount' => 999999, 'keys' => 30, 'discount_percent' => 80];
        $data['products'] = [];
        $settings->save($data);
        $again = app(TreasureChestService::class)->claim($referrer, 1);
        $this->assertSame($claim->id, $again->id);
        $chest = app(TreasureChestService::class)->activity($referrer)['chests'][0];
        $this->assertSame(3, $chest['threshold']);
        $this->assertEquals(12345, $chest['amount']);
        app(ProductPurchaseService::class)->purchase($buyer, $custom);
        $this->assertSame(5, app(TreasureChestService::class)->totalKeys($referrer));
        $this->assertDatabaseCount('purchase_coupons', 1);
    }

    public function test_saved_product_rules_backfill_missing_purchases_and_apply_to_new_ones_without_resetting_the_round(): void
    {
        $this->keyAdmin();
        $this->open();
        $owner = $this->user();
        $buyer = $this->user(['referrer_id' => $owner->id]);
        $this->fund($buyer);
        $purchases = app(ProductPurchaseService::class);
        $chests = app(TreasureChestService::class);
        $old = $this->product('T1');
        $purchases->purchase($buyer, $old);
        $this->assertSame(1, $chests->totalKeys($owner));

        $rules = app(TreasureChestSettings::class)->formData();
        $rules['products'] = [];
        $products = [];
        foreach ([
            ['Y1', 399999, 1], ['Y2', 1999999, 2], ['PS-1', 3000000, 3], ['MC-1', 3500000, 3],
            ['Y3', 10999999, 4], ['PS-2', 6000000, 5], ['MC-2', 6500000, 5],
            ['Y4', 19999999, 15], ['Y5', 39999999, 30],
        ] as [$code, $price, $keys]) {
            $type = str_starts_with($code, 'Y') ? Product::TYPE_NORMAL : Product::TYPE_WEEKEND_SPECIAL;
            $products[$code] = $this->product($code, $price, $type);
            $rules['products'][] = compact('code', 'price', 'keys') + ['match_weekend_price' => false];
        }
        $early = $purchases->purchase($buyer, $products['Y1']);
        $early->update(['purchased_at' => '2026-11-01 08:00:00']);
        Livewire::test(TreasureChestConfiguration::class)->set('data.products', [])
            ->fillForm($rules)->call('save')->assertHasNoFormErrors();
        $this->assertSame(2, $chests->totalKeys($owner));
        $this->assertDatabaseHas('treasure_key_entries', [
            'user_product_id' => $early->id, 'keys' => 1, 'is_backfill' => true,
        ]);
        $this->assertSame(1, TreasureChestService::currentRound());
        $this->assertEquals($rules['products'], $chests->activity($owner)['products']);
        $this->actingAs($owner, 'web')->get('/treasure-chest')->assertOk()
            ->assertSeeInOrder(array_column($rules['products'], 'code'))->assertDontSee('<h3>T1</h3>', false);
        foreach ($rules['products'] as $rule) {
            $order = $purchases->purchase($buyer, $products[$rule['code']]);
            $this->assertDatabaseHas('treasure_key_entries', [
                'user_product_id' => $order->id, 'user_id' => $owner->id, 'keys' => $rule['keys'],
            ]);
        }
        $purchases->purchase($buyer, $old);
        $this->assertSame(2 + array_sum(array_column($rules['products'], 'keys')), $chests->totalKeys($owner));
    }

    public function test_second_round_reconciliation_preserves_manual_coverage_and_never_reissues_an_order(): void
    {
        $service = app(TreasureChestService::class);
        $owner = $this->user();
        $buyer = $this->user(['referrer_id' => $owner->id]);
        $this->fund($buyer);
        $product = $this->product('Y2', 1999999);
        $purchases = app(ProductPurchaseService::class);
        $before = $purchases->purchase($buyer, $product);
        $before->update(['purchased_at' => '2026-10-31 23:59:59']);
        $covered = $purchases->purchase($buyer, $product);
        $covered->update(['purchased_at' => '2026-11-01 01:00:00']);
        $early = $purchases->purchase($buyer, $product);
        $early->update(['purchased_at' => '2026-11-01 02:00:00']);
        $service->startNewRound(1, '2026-11-01 00:00:00', null);
        $late = $purchases->purchase($buyer, $product);
        $late->update(['purchased_at' => '2026-11-01 12:00:00']);
        $manual = TreasureKeyEntry::query()->create(['round_number' => 2, 'user_id' => $owner->id, 'keys' => 2]);
        DB::table('treasure_key_manual_purchases')->insert([
            'treasure_key_entry_id' => $manual->id, 'user_product_id' => $covered->id,
        ]);
        $settings = app(TreasureChestSettings::class);
        $data = $settings->formData();
        $data['products'] = [['code' => 'Y2', 'price' => 1999999, 'keys' => 2, 'match_weekend_price' => false]];
        Setting::setValue(TreasureChestSettings::RULES, json_encode($data));

        $this->assertNull($service->backfillCurrentRound(1));
        $this->assertSame(['orders' => 2, 'keys' => 4], $service->backfillCurrentRound(2, dryRun: true));
        $this->assertSame(2, $service->totalKeys($owner));
        $this->assertSame(['orders' => 2, 'keys' => 4], $service->backfillCurrentRound(2));
        $this->assertSame(['orders' => 0, 'keys' => 0], $service->backfillCurrentRound(2));
        $data['products'][0]['keys'] = 5;
        $settings->save($data);
        foreach ([$covered, $early, $late] as $order) {
            $service->givePurchaseKeys($buyer, $order);
        }
        $this->assertSame(6, $service->totalKeys($owner));
        $this->assertDatabaseCount('treasure_key_entries', 3);
        $this->assertDatabaseMissing('treasure_key_entries', ['user_product_id' => $before->id]);
        $this->assertDatabaseMissing('treasure_key_entries', ['user_product_id' => $covered->id]);
        $this->assertDatabaseCount('treasure_chest_claims', 0);
        $this->assertSame(['orders' => 0, 'keys' => 0], $service->startNewRound(2, '2026-11-01 00:00:00', null));
    }

    public function test_reconciliation_skips_closed_future_ended_and_unbounded_rounds(): void
    {
        $owner = $this->user();
        $buyer = $this->user(['referrer_id' => $owner->id]);
        $this->fund($buyer);
        app(ProductPurchaseService::class)->purchase($buyer, $this->product())->update(['purchased_at' => '2026-11-01 10:00:00']);
        $service = app(TreasureChestService::class);
        foreach ([
            [false, '2026-11-01 00:00:00', ''],
            [true, '', ''],
            [true, '2026-11-01 12:00:01', ''],
            [true, '2026-11-01 00:00:00', '2026-11-01 12:00:00'],
        ] as [$enabled, $start, $end]) {
            Setting::setValue(TreasureChestService::SETTING_ENABLED, $enabled);
            Setting::setValue(TreasureChestService::SETTING_START, $start);
            Setting::setValue(TreasureChestService::SETTING_END, $end);
            $this->assertSame(['orders' => 0, 'keys' => 0], $service->backfillCurrentRound(1));
        }
        $this->assertDatabaseCount('treasure_key_entries', 0);
    }

    public function test_backdating_the_schedule_credits_eligible_orders_but_reopening_excludes_paused_purchases(): void
    {
        $service = app(TreasureChestService::class);
        $owner = $this->user();
        $buyer = $this->user(['referrer_id' => $owner->id]);
        $this->fund($buyer);
        $product = $this->product();
        $purchases = app(ProductPurchaseService::class);
        $schedule = ['enabled' => true, 'starts_at' => '2026-11-01 16:00:00'];
        $service->saveSchedule($schedule);
        $early = $purchases->purchase($buyer, $product);
        $early->update(['purchased_at' => '2026-11-01 11:00:00']);
        $schedule['starts_at'] = '2026-11-01 10:00:00';
        $this->assertSame(['orders' => 1, 'keys' => 1], $service->saveSchedule($schedule));
        $service->saveSchedule(['enabled' => false] + $schedule);
        $paused = $purchases->purchase($buyer, $product);
        $paused->update(['purchased_at' => '2026-11-01 12:00:00']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-01 14:00:00', 'Asia/Ho_Chi_Minh'));
        $service->saveSchedule($schedule);
        $settings = app(TreasureChestSettings::class);
        $data = $settings->formData();
        $data['products'][0]['keys'] = 3;
        $this->assertNull($settings->save($data, 2));
        $this->assertSame(1, $settings->rules()['products'][0]['keys']);
        $this->assertSame(['orders' => 0, 'keys' => 0], $settings->save($data, 1));
        $this->assertSame(1, $service->totalKeys($owner));
        $this->assertDatabaseMissing('treasure_key_entries', ['user_product_id' => $paused->id]);
    }

    public function test_reward_visibility_is_shared_by_settings_page_quick_settings_and_member_page(): void
    {
        $this->keyAdmin();
        $user = $this->user();
        $this->actingAs($user, 'web')->get('/treasure-chest')->assertOk()->assertSee('class="tc-rewards"  hidden', false);
        $this->getJson('/api/v1/treasure-chest')->assertOk()->assertJsonPath('data.show_rewards', false);
        Livewire::test(TreasureChestConfiguration::class)->fillForm(['show_rewards' => true])->call('save')->assertHasNoFormErrors();
        $this->get('/treasure-chest')->assertOk()->assertDontSee('class="tc-rewards"  hidden', false);
        Livewire::test(Dashboard::class)->mountAction('treasureChestSettings')->assertActionDataSet(['show_rewards' => true])
            ->setActionData(['show_rewards' => false])->callMountedAction()->assertHasNoActionErrors();
        Livewire::test(TreasureChestConfiguration::class)->assertSchemaStateSet(['show_rewards' => false], 'form');
    }

    public function test_configuration_requires_manage_permission_even_on_save(): void
    {
        $admin = $this->keyAdmin();
        $pending = Livewire::test(TreasureChestConfiguration::class)->mountAction('startNewRound');
        $page = Livewire::test(TreasureChestConfiguration::class)->assertOk();
        $admin->revokePermissionTo('Manage:TreasureChest');
        $pending->callMountedAction()->assertForbidden();
        $this->assertSame(1, TreasureChestService::currentRound());
        Livewire::test(TreasureChestConfiguration::class)->assertForbidden();
        $page->call('save')->assertForbidden();
        $this->assertNull(Setting::getValue(TreasureChestSettings::RULES));
    }

    public function test_configuration_rejects_invalid_rewards_and_duplicate_purchase_rules_atomically(): void
    {
        $this->keyAdmin();
        $data = app(TreasureChestSettings::class)->formData();
        $data['prizes'][1]['threshold'] = 0;
        $data['prizes'][2]['amount'] = -1;
        $data['prizes'][3]['discount_percent'] = 101;
        $data['prizes'][4]['keys'] = 1.5;
        Livewire::test(TreasureChestConfiguration::class)->fillForm($data)->call('save')
            ->assertHasFormErrors(['prizes.1.threshold', 'prizes.2.amount', 'prizes.3.discount_percent', 'prizes.4.keys']);
        $data = app(TreasureChestSettings::class)->formData();
        $data['prizes'][1] = ['threshold' => 1, 'amount' => 0, 'keys' => 0, 'discount_percent' => 0];
        $data['products'][] = $data['products'][0];
        Livewire::test(TreasureChestConfiguration::class)->fillForm($data)->call('save')->assertHasFormErrors(['prizes.1.amount']);
        $this->assertNull(Setting::getValue(TreasureChestSettings::RULES));
        $this->assertFalse(Setting::bool(TreasureChestSettings::SHOW_REWARDS));
    }

    public function test_explicit_product_rule_takes_priority_over_weekend_price_fallback(): void
    {
        $settings = app(TreasureChestSettings::class);
        $data = $settings->formData();
        $data['products'][] = ['code' => 'CUSTOM-WEEKEND', 'price' => 2300000, 'keys' => 17, 'match_weekend_price' => false];
        $settings->save($data);
        $this->open();
        $referrer = $this->user();
        $buyer = $this->user(['referrer_id' => $referrer->id]);
        $this->fund($buyer);
        app(ProductPurchaseService::class)->purchase($buyer, $this->product('CUSTOM-WEEKEND', 2300000, Product::TYPE_WEEKEND_SPECIAL));
        $this->assertSame(17, app(TreasureChestService::class)->totalKeys($referrer));
    }

    public function test_key_history_combines_sources_and_keeps_purchase_snapshot_without_exposing_other_users(): void
    {
        $originalTimezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Ho_Chi_Minh');
        $this->beforeApplicationDestroyed(fn () => date_default_timezone_set($originalTimezone));
        $this->open();
        $owner = $this->user();
        $buyer = $this->user(['referrer_id' => $owner->id, 'created_at' => now()->subYear()]);
        $this->fund($buyer);
        $product = $this->product();
        $purchase = app(ProductPurchaseService::class)->purchase($buyer, $product);
        $product->update(['code' => 'RENAMED', 'name' => 'Renamed product']);
        $purchase->delete(); // Soft-deleted purchases still explain previously awarded keys.
        $this->travel(1)->minutes();
        TreasureKeyEntry::query()->create(['user_id' => $owner->id, 'keys' => 7, 'remarks' => 'Private admin note']);
        $this->travel(1)->minutes();
        $service = app(TreasureChestService::class);
        $service->claim($owner, 4);
        $service->claim($owner, 1); // Cash-only rewards do not appear in key history.
        $this->keys($buyer, 999);
        $service->claim($buyer, 5);

        Sanctum::actingAs($owner);
        $response = $this->getJson('/api/v1/treasure-chest/history?user_id='.$buyer->id)->assertOk()
            ->assertJsonPath('data.pagination.total', 3)
            ->assertJsonPath('data.items.0.source', 'chest')
            ->assertJsonPath('data.items.0.chest_number', 4)
            ->assertJsonPath('data.items.0.keys', 2)
            ->assertJsonPath('data.items.0.created_at', '2026-11-01T12:02:00+07:00')
            ->assertJsonPath('data.items.1.source', 'manual')
            ->assertJsonPath('data.items.1.keys', 7)
            ->assertJsonPath('data.items.2.source', 'purchase')
            ->assertJsonPath('data.items.2.username', $buyer->username)
            ->assertJsonPath('data.items.2.product_code', 'T1')
            ->assertDontSee('Private admin note')->assertDontSee('RENAMED');
        $this->assertSame($service->totalKeys($owner), array_sum(array_column($response->json('data.items'), 'keys')));
        $this->actingAs($owner)->get('/treasure-chest/history')->assertOk()
            ->assertSee($buyer->username)->assertSee('T1')->assertSee('Chest 4')->assertSee('+7');
        $this->get('/treasure-chest')->assertSee(route('treasure-chest.history'));
    }

    public function test_key_history_requires_authentication_and_handles_empty_and_paginated_results(): void
    {
        $this->get('/treasure-chest/history')->assertRedirect(route('login'));
        $this->getJson('/api/v1/treasure-chest/history')->assertUnauthorized();
        $owner = $this->user();
        $this->actingAs($owner)->get('/treasure-chest/history')->assertOk()->assertSee('No keys earned yet.');
        foreach (range(1, 21) as $keys) {
            $this->keys($owner, $keys);
        }
        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/treasure-chest/history')->assertOk()
            ->assertJsonCount(20, 'data.items')->assertJsonPath('data.pagination.total', 21)
            ->assertJsonPath('data.items.0.keys', 21)->assertJsonPath('data.items.19.keys', 2);
        $this->getJson('/api/v1/treasure-chest/history?page=2')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.keys', 1);
        $this->get('/treasure-chest/history?page=2')->assertOk()->assertSee('+1');
    }

    private function keyAdmin(): AdminUser
    {
        $admin = AdminUser::query()->create(['username' => 'key-admin', 'password' => 'password', 'status' => 'active']);
        foreach (['ViewAny:User', 'Update:User', 'Manage:TreasureChest'] as $permission) {
            $admin->givePermissionTo(Permission::findOrCreate($permission, 'admin'));
        }
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $admin;
    }

    private function open(): void
    {
        Setting::setValue(TreasureChestService::SETTING_ENABLED, true);
        Setting::setValue(TreasureChestService::SETTING_START, '2026-11-01 00:00:00');
    }

    private function user(array $attributes = []): User
    {
        $number = User::query()->count() + 1;

        return User::query()->create(array_replace([
            'name' => 'Chest User '.$number, 'username' => 'chest-user-'.$number,
            'password' => 'password', 'referral_code' => 'CHEST'.$number, 'status' => 'active',
            'order_status' => true, 'is_virtual' => false, 'accumulated_recharge' => 0,
        ], $attributes));
    }

    private function product(string $code = 'T1', int $price = 450000, string $type = Product::TYPE_NORMAL): Product
    {
        return Product::query()->create([
            'name' => $code, 'code' => $code, 'price' => $price, 'daily_income' => 0,
            'duration_days' => 10, 'max_purchase_per_user' => 10, 'status' => 'active', 'product_type' => $type,
        ]);
    }

    private function fund(User $user): void
    {
        $user->wallets()->create(['type' => Wallet::TYPE_RECHARGE, 'balance' => 200000000, 'locked_balance' => 0]);
    }

    private function keys(User $user, int $keys): void
    {
        TreasureKeyEntry::query()->create(['user_id' => $user->id, 'keys' => $keys]);
    }
}
