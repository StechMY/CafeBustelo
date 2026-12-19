<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\LuckySpinDrawRecords;
use App\Filament\Pages\LuckySpinIssuanceRecords;
use App\Filament\Pages\LuckySpinPrizes;
use App\Models\AdminUser;
use App\Models\LuckySpinDraw;
use App\Models\Product;
use App\Models\PurchaseCoupon;
use App\Models\RechargeRequest;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AdminTopUpService;
use App\Services\LuckySpinService;
use App\Services\ProductPurchaseService;
use App\Services\Settings\LuckySpinSettings as Spin;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PDO;
use Tests\TestCase;

class LuckySpinTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    protected function setUp(): void
    {
        if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('Requires PDO SQLite.');
        }
        foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:'] as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-19 16:00:00', Spin::TIMEZONE)->timezone(config('app.timezone')));
        $this->buyer = User::create([
            'name' => 'Wheel User', 'username' => 'wheelbuyer', 'phone' => '84912345678',
            'referral_code' => 'WHEEL123', 'password' => 'password', 'status' => 'active', 'order_status' => true,
            'accumulated_recharge' => 0, 'is_virtual' => false,
        ]);
    }

    private function focusPrize(int $slot, ?int $stock = null): void
    {
        $prizes = Spin::read()['prizes'];
        foreach ($prizes as $i => &$prize) {
            $prize['percent'] = $slot === $i ? 100 : 0;
            $prize['stock'] = $stock;
        }
        Spin::save(['enabled' => true, 'prizes' => $prizes]);
    }

    private function deposit(int $amount, string $time): RechargeRequest
    {
        return RechargeRequest::create([
            'user_id' => $this->buyer->id, 'amount' => $amount, 'status' => 'approved',
            'reviewed_at' => Carbon::parse($time, Spin::TIMEZONE)->timezone(config('app.timezone')),
        ]);
    }

    public function test_late_activation_counts_deposits_across_days_once_and_honors_reversals(): void
    {
        $this->deposit(20000000, '2026-12-19 14:59:59');
        $request = $this->deposit(12000000, '2026-12-19 15:00:00');
        $this->deposit(20000000, '2026-12-19 15:01:00')->update(['status' => 'pending']);
        Spin::save(['enabled' => true]);
        $this->travel(1)->day();
        $admin = app(AdminTopUpService::class);
        $admin->topUp($this->buyer, null, Wallet::TYPE_RECHARGE, 8000000, true);
        $admin->topUp($this->buyer, null, Wallet::TYPE_RECHARGE, 20000000, false);
        $admin->topUp($this->buyer, null, Wallet::TYPE_WITHDRAWABLE, 20000000, true);
        $progress = fn () => app(LuckySpinService::class)->progress($this->buyer, Spin::read());
        $this->assertEquals(['remaining' => 1, 'total' => 20000000, 'next' => 20000000], $progress());
        $this->deposit(40000000, '2026-12-20 12:00:00');
        Spin::save(['enabled' => false]);
        Spin::save(['enabled' => true]);
        $this->assertSame(3, $progress()['remaining']);
        $request->update(['status' => 'rejected']);
        $this->assertSame(2, $progress()['remaining']);
        $this->assertSame(5, Product::where('product_type', Product::TYPE_LIMITED_SPECIAL)->count());
    }

    public function test_cash_award_retries_stock_and_virtual_draws_are_isolated(): void
    {
        $this->focusPrize(3, 1);
        $this->deposit(40000000, '2026-12-19 15:10:00');
        $id = ['request_id' => (string) Str::uuid()];
        $this->actingAs($this->buyer)->get('/lucky-spin')->assertOk()->assertSee('5,000,000 VND')
            ->assertSeeHtml('id="remaining">2</b>')->assertDontSee(__('lucky_spin.preview'));
        $this->postJson('/lucky-spin/draw', $id)->assertOk()->assertJsonPath('data.slot', 3)->assertJsonPath('data.progress.remaining', 1);
        $this->postJson('/lucky-spin/draw', $id)->assertOk()->assertJsonPath('data.progress.remaining', 1);
        $this->postJson('/lucky-spin/draw', ['request_id' => Str::uuid()])->assertStatus(409);
        $this->assertDatabaseHas('wallets', ['type' => Wallet::TYPE_WITHDRAWABLE, 'balance' => 5000000]);
        $this->buyer->update(['is_virtual' => true]);
        $demo = $this->get('/lucky-spin')->assertOk()->assertDontSee(__('lucky_spin.preview'))->assertDontSee('∞');
        $this->assertMatchesRegularExpression('~id="remaining">([1-9]|10)</b>~', $demo->getContent());
        $this->postJson('/lucky-spin/draw', ['request_id' => Str::uuid()])->assertOk()->assertJsonPath('data.progress.remaining', null);
        $service = app(LuckySpinService::class);
        foreach (range(1, 3) as $i) {
            $this->assertTrue($service->draw($this->buyer, Str::uuid())->is_virtual);
        }
        $this->focusPrize(1);
        $service->draw($this->buyer, Str::uuid());
        $this->assertDatabaseCount('purchase_coupons', 0);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertSame(1, LuckySpinDraw::where('is_virtual', false)->count());
    }

    public function test_live_accounts_share_the_wheel_and_only_the_local_preview_shows_preview_copy(): void
    {
        $locales = ['en', 'vi', 'zh_CN', 'id'];
        config(['app.supported_locales' => array_fill_keys($locales, [])]);
        Spin::save(['enabled' => true]);
        $this->deposit(23000000, '2026-12-19 15:10:00');
        $this->actingAs($this->buyer);
        foreach ([false, true] as $virtual) {
            $this->buyer->update(['is_virtual' => $virtual]);
            foreach ($locales as $locale) {
                $page = $this->withSession(['locale' => $locale])->get('/lucky-spin')->assertOk();
                $this->assertSame($locale, app()->getLocale());
                $page->assertDontSee(__('lucky_spin.preview'))->assertDontSee(__('lucky_spin.result'))
                    ->assertDontSee('试转')->assertDontSee('Quay thử')
                    ->assertSee(__('lucky_spin.your_result'))
                    ->assertSee(__('lucky_spin.rule', ['amount' => '20,000,000']))
                    ->assertSee('23,000,000 ₫')->assertSee('17,000,000 ₫')
                    ->assertSee(route('recharge.index'))->assertSee(__('lucky_spin.thanks'));
                if ($locale === 'en') {
                    $page->assertSeeHtml('<b>Try again</b>');
                }
                if ($virtual) {
                    $page->assertDontSeeHtml('data-cash=')->assertDontSeeHtml('data-coupon=');
                } else {
                    $page->assertSee(__('lucky_spin.cash_paid'))->assertSee(__('lucky_spin.coupon_paid'));
                }
            }
        }

        $this->get('/preview/lucky-spin/en')->assertOk()->assertSee(__('lucky_spin.preview'))
            ->assertDontSee(route('lucky-spin.draw'));
    }

    public function test_all_product_coupon_and_lp_points_on_each_purchase(): void
    {
        $this->focusPrize(1);
        $this->deposit(20000000, '2026-12-19 15:10:00');
        $buyer = $this->buyer;
        $buyer->wallets()->create(['type' => Wallet::TYPE_RECHARGE, 'balance' => 5000000, 'locked_balance' => 0]);
        $prize = app(LuckySpinService::class)->draw($buyer, Str::uuid());
        $product = Product::where('code', 'LP1')->firstOrFail();
        $product->update(['min_vip_level' => 100, 'allow_coupons' => false, 'max_purchase_per_user' => 1]);
        $coupon = PurchaseCoupon::where('lucky_spin_draw_id', $prize->id)->firstOrFail();
        $service = app(ProductPurchaseService::class);
        $order = $service->purchase($buyer, $product, couponId: $coupon->id);
        $this->assertEquals(425000, $order->price_snapshot);
        $this->assertTrue($order->next_claim_at->equalTo(now()->addDay()));
        $this->assertNotNull($coupon->refresh()->used_at);
        $service->purchase($buyer, $product);
        $service->purchase($buyer, $product);
        $this->assertEquals(60, $buyer->refresh()->points_balance);
        $this->assertDatabaseCount('point_transactions', 3);
        $this->actingAs($buyer)->postJson('/lucky-spin/draw', ['request_id' => Str::uuid()])->assertStatus(409);
    }

    public function test_schedule_includes_the_entire_last_vietnam_minute(): void
    {
        Spin::save(['enabled' => true]);
        $product = Product::where('code', 'LP5')->firstOrFail();
        foreach (['19 14:59:59' => false, '19 15:00:00' => true, '23 23:59:59' => true, '24 00:00:00' => false] as $time => $expected) {
            $this->travelTo(Carbon::parse('2026-12-'.$time, Spin::TIMEZONE)->timezone(config('app.timezone')));
            $this->assertSame($expected, Spin::active());
            $this->assertSame($expected, $product->isPurchasableNow());
        }
        $this->actingAs($this->buyer)->get('/lucky-spin')->assertNotFound();
        $this->postJson('/lucky-spin/draw', ['request_id' => Str::uuid()])->assertStatus(409);
    }

    public function test_dashboard_prize_editor_and_scoped_records(): void
    {
        $admin = AdminUser::create(['username' => 'wheeladmin', 'password' => 'password', 'status' => 'active']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin, 'admin');
        $this->assertFalse(LuckySpinPrizes::canAccess());
        $admin->givePermissionTo('Manage:LuckySpin');
        Livewire::test(Dashboard::class)->assertActionVisible('luckySpinSettings')
            ->callAction('luckySpinSettings', [
                'enabled' => true, 'starts_at' => '2026-12-19 15:00:00', 'ends_at' => '2026-12-23 23:59:00', 'threshold' => 20000000,
            ])->assertHasNoActionErrors();
        $this->assertTrue(Spin::active());
        Livewire::test(LuckySpinPrizes::class)->call('save')->assertHasNoFormErrors();
        Livewire::test(LuckySpinIssuanceRecords::class)->assertSee(__('lucky_spin.no_grants'));
        Livewire::test(LuckySpinDrawRecords::class)->assertSee(__('lucky_spin.no_draws'));
        $this->deposit(60000000, '2026-12-19 15:10:00');
        app(LuckySpinService::class)->draw($this->buyer, Str::uuid());
        $page = Livewire::test(LuckySpinIssuanceRecords::class)->searchTable('wheelbuyer')
            ->assertCanSeeTableRecords([$this->buyer]);
        $summary = $page->instance()->getTableRecords()->first();
        foreach (['earned' => 3, 'spent' => 1, 'remaining' => 2, 'backfilled' => 3] as $column => $count) {
            $page->assertTableColumnStateSet($column, $count, $summary);
        }
        $page->mountTableAction('details', $summary);
        $this->assertStringContainsString('60,000,000.00', $page->instance()->getMountedAction()->getModalContent()->render());
        Livewire::test(LuckySpinDrawRecords::class)->searchTable('wheelbuyer')->assertCanSeeTableRecords(LuckySpinDraw::all());
        $invalid = Spin::read();
        $invalid['prizes'][0]['percent'] = 99;
        $this->expectException(ValidationException::class);
        Spin::save($invalid);
    }

    public function test_visible_only_during_activity_and_products_keep_their_term_after_closing(): void
    {
        Spin::save(['enabled' => true]);
        $this->actingAs($this->buyer)->get('/dashboard')->assertOk()->assertSee(route('lucky-spin.index'));
        $this->get('/products')->assertOk()->assertSee('LP5.webp');
        $this->buyer->wallets()->create(['type' => Wallet::TYPE_RECHARGE, 'balance' => 500000, 'locked_balance' => 0]);
        $order = app(ProductPurchaseService::class)->purchase($this->buyer, Product::where('code', 'LP1')->firstOrFail());
        Spin::save(['enabled' => false]);
        $this->get('/dashboard')->assertOk()->assertDontSee(route('lucky-spin.index'));
        $this->get('/products')->assertOk()->assertDontSee('LP5.webp');
        $this->assertFalse(Product::where('code', 'LP1')->firstOrFail()->isPurchasableNow());
        $this->assertSame(20, $order->refresh()->effectiveTotalClaims());
        $this->assertSame('active', $order->status);
    }
}
