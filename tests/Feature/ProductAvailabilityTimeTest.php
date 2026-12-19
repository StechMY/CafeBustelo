<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\AdminUser;
use App\Models\Product;
use App\Models\User;
use App\Models\Wallet;
use App\Services\ProductPurchaseService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ProductAvailabilityTimeTest extends TestCase
{
    use RefreshDatabase;

    private string $originalTimezone = 'UTC';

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

        $this->originalTimezone = date_default_timezone_get();
        app()->setLocale('en');
        config(['app.timezone' => 'Asia/Ho_Chi_Minh']);
        date_default_timezone_set(config('app.timezone'));
        $this->travelTo(Carbon::parse('2026-09-30 15:00:00', config('app.timezone')));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        date_default_timezone_set($this->originalTimezone);
    }

    #[DataProvider('dailyWindows')]
    public function test_only_time_of_day_controls_availability(?string $from, ?string $until, string $now, bool $available): void
    {
        // Deliberately use unrelated dates to cover existing product settings.
        $product = new Product([
            'available_from' => $from ? '2030-01-01 '.$from : null,
            'available_until' => $until ? '2020-01-01 '.$until : null,
        ]);
        $this->travelTo(Carbon::parse($now, config('app.timezone')));

        $this->assertSame($available, $product->isWithinAvailablePeriod());
    }

    public static function dailyWindows(): array
    {
        return [
            'no limits' => [null, null, '2026-09-30 00:00:00', true],
            'before start' => ['15:00:00', '18:00:00', '2026-09-30 14:59:59', false],
            'at start' => ['15:00:00', '18:00:00', '2026-09-30 15:00:00', true],
            'at end' => ['15:00:00', '18:00:00', '2026-09-30 18:00:00', true],
            'after end' => ['15:00:00', '18:00:00', '2026-09-30 18:00:01', false],
            'reopens tomorrow' => ['15:00:00', '18:00:00', '2026-10-01 15:00:00', true],
            'start only closed' => ['15:00:00', null, '2026-09-30 14:59:59', false],
            'start only open' => ['15:00:00', null, '2026-09-30 23:59:59', true],
            'end only open' => [null, '18:00:00', '2026-09-30 00:00:00', true],
            'end only closed' => [null, '18:00:00', '2026-09-30 18:00:01', false],
            'overnight before opening' => ['22:00:00', '02:00:00', '2026-09-30 21:59:59', false],
            'overnight evening' => ['22:00:00', '02:00:00', '2026-09-30 22:00:00', true],
            'overnight midnight' => ['22:00:00', '02:00:00', '2026-10-01 00:00:00', true],
            'overnight at end' => ['22:00:00', '02:00:00', '2026-10-01 02:00:00', true],
            'overnight after end' => ['22:00:00', '02:00:00', '2026-10-01 02:00:01', false],
        ];
    }

    public function test_sale_dates_are_inclusive_and_bound_overnight_hours_to_the_selected_days(): void
    {
        $product = new Product(['start_date' => '2026-10-01', 'end_date' => '2026-10-01']);
        foreach ([
            '2026-09-30 23:59:59' => false,
            '2026-10-01 00:00:00' => true,
            '2026-10-01 23:59:59' => true,
            '2026-10-02 00:00:00' => false,
        ] as $now => $expected) {
            $this->travelTo(Carbon::parse($now));
            $this->assertSame($expected, $product->isWithinAvailablePeriod(), $now);
        }

        $product->fill(['available_from' => '2030-01-01 22:00:00', 'available_until' => '2020-01-01 02:00:00']);
        $this->assertFalse($product->isWithinAvailablePeriod());
        $product->end_date = null;
        $this->assertTrue($product->isWithinAvailablePeriod());
        $this->travelTo(Carbon::parse('2026-10-01 12:00:00'));
        $this->assertFalse($product->isWithinAvailablePeriod());
    }

    public function test_product_dates_filter_web_and_api_and_block_direct_orders_without_charging(): void
    {
        $product = $this->product();
        $product->update(['start_date' => '2026-10-01']);
        $buyer = $this->buyer();
        $this->actingAs($buyer)->get('/products')->assertOk()->assertDontSee($product->name);
        $this->post("/products/{$product->id}/purchase", ['wallet_type' => Wallet::TYPE_RECHARGE])
            ->assertSessionHas('error', __('products.product_not_available_now'));

        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/products')->assertJsonCount(0, 'data.items');
        $product->update(['start_date' => null, 'end_date' => '2026-09-29']);
        $this->postJson("/api/v1/products/{$product->id}/purchase", ['wallet_type' => Wallet::TYPE_RECHARGE])
            ->assertStatus(400)->assertJsonPath('message', __('products.product_not_available_now'));
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('user_products', 0);

        $product->update(['end_date' => '2026-09-30']);
        $this->getJson('/api/v1/products')->assertOk()->assertJsonPath('data.items.0.start_date', null)
            ->assertJsonPath('data.items.0.end_date', '2026-09-30')
            ->assertJsonPath('data.items.0.available_from', '15:00:00');
        $this->postJson("/api/v1/products/{$product->id}/purchase", ['wallet_type' => Wallet::TYPE_RECHARGE])
            ->assertCreated();
    }

    public function test_catalog_and_direct_purchases_use_the_daily_window_on_web_and_api(): void
    {
        $product = $this->product();
        $buyer = $this->buyer();
        $this->travelTo(Carbon::parse('2026-09-30 14:59:59', config('app.timezone')));

        $this->actingAs($buyer)->get('/products')->assertOk()->assertDontSee($product->name);
        $this->from('/products')->post("/products/{$product->id}/purchase", ['wallet_type' => Wallet::TYPE_RECHARGE])
            ->assertRedirect('/products')
            ->assertSessionHas('error', __('products.product_not_available_now'));
        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/products')->assertOk()->assertJsonCount(0, 'data.items');
        $this->postJson("/api/v1/products/{$product->id}/purchase", ['wallet_type' => Wallet::TYPE_RECHARGE])
            ->assertStatus(400)->assertJsonPath('message', __('products.product_not_available_now'));
        $this->assertDatabaseCount('user_products', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);

        $this->travelTo(Carbon::parse('2026-09-30 15:00:00', config('app.timezone')));
        $this->get('/products')->assertOk()->assertSee($product->name)->assertSee('18:00')->assertDontSee('2020-01-01');
        $this->getJson('/api/v1/products')->assertOk()
            ->assertJsonPath('data.items.0.available_from', '15:00:00')
            ->assertJsonPath('data.items.0.available_until', '18:00:00')
            ->assertJsonPath('data.items.0.available_until_label', '18:00')
            ->assertJsonPath('data.items.0.can_purchase', true);
        $this->postJson("/api/v1/products/{$product->id}/purchase", ['wallet_type' => Wallet::TYPE_RECHARGE])
            ->assertCreated();

        $this->travelTo(Carbon::parse('2026-09-30 18:00:01', config('app.timezone')));
        $this->getJson('/api/v1/products')->assertOk()->assertJsonCount(0, 'data.items');
        $this->postJson("/api/v1/products/{$product->id}/purchase", ['wallet_type' => Wallet::TYPE_RECHARGE])
            ->assertStatus(400);

        $this->travelTo(Carbon::parse('2026-10-01 15:00:00', config('app.timezone')));
        $this->post("/products/{$product->id}/purchase", ['wallet_type' => Wallet::TYPE_RECHARGE])
            ->assertSessionHas('success');
        $this->assertDatabaseCount('user_products', 2);
        $this->assertDatabaseCount('wallet_transactions', 2);
    }

    public function test_available_lp_products_get_a_separate_catalog_tab_from_limited_time_products(): void
    {
        \App\Models\Setting::setValue('lucky_spin', json_encode([
            'enabled' => true, 'starts_at' => '2026-09-30 14:00:00', 'ends_at' => '2026-09-30 18:00:00',
        ]));
        $limited = $this->product();
        $limited->update(['product_type' => Product::TYPE_LIMITED_TIME]);
        $lp = $limited->replicate();
        $lp->fill(['code' => 'LP1', 'name' => 'LP1', 'product_type' => Product::TYPE_LIMITED_SPECIAL])->save();
        $buyer = $this->buyer();

        $this->assertSame('Limited Special Products', Product::typeOptions()[Product::TYPE_LIMITED_SPECIAL]);
        $this->actingAs($buyer)->get('/products')->assertOk()->assertSee('Limited Special Products')->assertSee('Limited Time');
        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/app-config')->assertJsonPath('data.product_type_labels.limited_special', 'Limited Special Products');
        $this->getJson('/api/v1/products')->assertOk()->assertJsonCount(2, 'data.tabs')
            ->assertJsonFragment(['key' => 'limited_special', 'label' => 'Limited Special Products', 'count' => 1]);

        $lp->update(['start_date' => '2026-10-01']);
        $this->getJson('/api/v1/products')->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.code', $limited->code);
        $this->travelTo(Carbon::parse('2026-10-01 15:00:00'));
        $this->assertFalse($lp->isPurchasableNow());

        $this->travelTo(Carbon::parse('2026-09-30 15:00:00'));
        $lp->update(['start_date' => null, 'available_from' => '2030-01-01 16:00:00']);
        $this->getJson('/api/v1/products')->assertJsonCount(1, 'data.tabs')
            ->assertJsonPath('data.tabs.0.key', 'limited_time');
    }

    public function test_weekday_and_daily_limit_are_not_reset_by_changing_the_opening_time(): void
    {
        $product = $this->product();
        $product->update(['available_days' => [3], 'daily_limit' => 1]);
        $buyer = $this->buyer();
        $service = app(ProductPurchaseService::class);
        $service->purchase($buyer, $product);
        $product->update(['available_from' => '2026-09-30 16:00:00']);
        $this->travelTo(Carbon::parse('2026-09-30 16:00:00', config('app.timezone')));
        $this->assertTrue($product->isWithinAvailablePeriod());
        $this->assertFalse($product->isPurchasableNow());
        $this->assertFalse($product->hasDailyStock());

        $this->travelTo(Carbon::parse('2026-10-01 16:00:00', config('app.timezone')));
        $this->assertTrue($product->isWithinAvailablePeriod());
        $this->assertTrue($product->hasDailyStock());
        $this->assertFalse($product->isPurchasableNow());
    }

    public function test_admin_can_set_and_clear_dates_independently_of_daily_times(): void
    {
        $admin = AdminUser::query()->create([
            'username' => 'time-admin', 'password' => 'password', 'status' => 'active',
        ]);
        foreach (['ViewAny:Product', 'View:Product', 'Create:Product', 'Update:Product'] as $permission) {
            $admin->givePermissionTo(Permission::findOrCreate($permission, 'admin'));
        }
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin, 'admin');
        Livewire::test(CreateProduct::class)
            ->assertSeeHtml('type="date"')->assertSeeHtml('type="time"')->assertDontSeeHtml('type="datetime-local"')
            ->fillForm([
                'name' => 'Daily Time Product', 'code' => 'DAILYTIME',
                'price' => 50, 'daily_income' => 1, 'duration_days' => 10,
                'start_date' => '2026-10-01', 'end_date' => '2026-10-01',
                'available_from' => '15:00', 'available_until' => '18:00',
            ])->call('create')->assertHasNoFormErrors();
        $product = Product::query()->where('code', 'DAILYTIME')->firstOrFail();
        $this->assertSame('2026-10-01', $product->start_date->toDateString());
        $this->assertSame('2026-10-01', $product->end_date->toDateString());
        $this->assertSame('15:00:00', $product->available_from->format('H:i:s'));
        $this->assertSame('18:00:00', $product->available_until->format('H:i:s'));

        $product->update(['available_from' => '2020-01-01 15:00:00', 'available_until' => '2020-01-01 18:00:00']);
        Livewire::test(EditProduct::class, ['record' => $product->id])
            ->fillForm(['end_date' => '2026-09-30'])->call('save')->assertHasFormErrors(['end_date' => 'after_or_equal']);

        Livewire::test(EditProduct::class, ['record' => $product->id])
            ->fillForm(['start_date' => '', 'end_date' => '2026-09-30'])->call('save')->assertHasNoFormErrors();
        $this->assertNull($product->refresh()->start_date);
        $this->assertSame('2026-09-30', $product->end_date->toDateString());
        $this->assertSame('15:00:00', $product->available_from->format('H:i:s'));

        Livewire::test(EditProduct::class, ['record' => $product->id])
            ->fillForm(['available_from' => '22:00', 'available_until' => '02:00'])
            ->call('save')->assertHasNoFormErrors();
        $product->refresh();
        $this->assertSame('2026-09-30', $product->end_date->toDateString());
        $this->assertSame('22:00:00', $product->available_from->format('H:i:s'));
        $this->assertSame('02:00:00', $product->available_until->format('H:i:s'));

        Livewire::test(EditProduct::class, ['record' => $product->id])
            ->fillForm(['available_from' => '', 'available_until' => '', 'end_date' => ''])
            ->call('save')->assertHasNoFormErrors();
        $this->assertNull($product->fresh()->end_date);
        $this->assertNull($product->fresh()->available_from);
        $this->assertNull($product->fresh()->available_until);
    }

    private function product(): Product
    {
        return Product::query()->create([
            'name' => 'Recurring Time Product', 'code' => 'TIMED',
            'price' => 50, 'daily_income' => 1, 'duration_days' => 10,
            'max_purchase_per_user' => 10, 'status' => 'active',
            'available_from' => '2030-01-01 15:00:00', 'available_until' => '2020-01-01 18:00:00',
        ]);
    }

    private function buyer(): User
    {
        $user = User::query()->create([
            'name' => 'Time Buyer', 'username' => 'time-buyer',
            'phone' => '84912345678', 'password' => 'password',
            'referral_code' => 'TIMEBUYER', 'status' => 'active', 'order_status' => true,
            'accumulated_recharge' => 0,
        ]);
        $user->wallets()->create(['type' => Wallet::TYPE_RECHARGE, 'balance' => 1000, 'locked_balance' => 0]);

        return $user;
    }
}
