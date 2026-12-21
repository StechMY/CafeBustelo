<?php

namespace Tests\Feature;

use App\Filament\Pages\WithdrawalCardRecords;
use App\Filament\Pages\WithdrawalCards;
use App\Models\AdminUser;
use App\Models\Contact;
use App\Models\User;
use App\Models\UserBankAccount;
use App\Models\VipLevel;
use App\Models\Wallet;
use App\Models\WithdrawalCard;
use App\Models\WithdrawalCardPurchase;
use App\Models\WithdrawRequest;
use App\Services\AdminWalletDecreaseService;
use App\Services\WithdrawalCardService;
use App\Services\WithdrawService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PDO;
use Tests\TestCase;

class WithdrawalCardTest extends TestCase
{
    use RefreshDatabase;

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
        $this->at('2026-12-22 15:00:00');
    }

    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse($time, 'Asia/Ho_Chi_Minh')->timezone(config('app.timezone')));
    }

    private function member(): User
    {
        Contact::create(['name' => 'Support', 'link' => 'https://example.com/help', 'type' => 'link', 'status' => 'active']);
        VipLevel::create(['name' => 'VIP1', 'level' => 1, 'required_accumulated_recharge' => 0,
            'required_active_team_size' => 0, 'min_withdraw_amount' => 110000, 'withdraw_fee_percent' => 7, 'status' => 'active']);
        $user = User::create(['name' => 'Tester', 'username' => 'cardtester', 'password' => 'password',
            'status' => 'active', 'order_status' => true, 'withdraw_status' => true, 'display_vip_level' => 1]);
        foreach ([Wallet::TYPE_RECHARGE, Wallet::TYPE_WITHDRAWABLE] as $type) {
            Wallet::create(['user_id' => $user->id, 'type' => $type, 'balance' => 50000000, 'locked_balance' => 0]);
        }
        UserBankAccount::create(['user_id' => $user->id, 'bank_name' => 'Vietcombank', 'bank_code' => '970436',
            'bank_account_no' => '1234567890', 'bank_account_name' => 'Test Member', 'status' => 'active']);

        return $user;
    }

    private function buy(WithdrawalCard $card)
    {
        return $this->post('/withdrawal-cards/'.$card->id.'/purchase', ['price' => $card->price,
            'daily_limit' => $card->daily_limit, 'duration_days' => $card->duration_days, 'confirm' => '1']);
    }

    public function test_launch_is_in_vietnam_time_and_does_not_count_previous_requests(): void
    {
        $user = $this->member();
        $this->at('2026-12-22 14:59:59');
        $this->actingAs($user)->get('/withdraw')->assertOk()->assertDontSee('/withdrawal-cards');
        $this->get('/withdrawal-cards')->assertNotFound();
        $this->buy(WithdrawalCard::first())->assertNotFound();
        $this->post('/withdraw', ['amount' => 300000])->assertSessionHas('success');
        $this->at('2026-12-22 15:00:00');
        $this->get('/withdraw')->assertOk()->assertSee('/withdrawal-cards')->assertSee(route('contact.index'));
        $this->get('/withdraw/create')->assertOk()->assertSee('max="100000"', false)->assertSee(route('contact.index'));
        $page = $this->get('/withdrawal-cards')->assertOk()->assertSee(route('contact.index'));
        foreach (['green', 'red', 'yellow', 'gold', 'black'] as $code) {
            $page->assertSee("withdrawal-cards/$code.webp");
        }
        $this->post('/withdraw', ['amount' => 99999])->assertSessionHas('error');
        $this->post('/withdraw', ['amount' => 100001])->assertSessionHas('error');
        $this->post('/withdraw', ['amount' => 100000])->assertSessionHas('success');
        $this->assertDatabaseHas('withdraw_requests', ['amount' => 100000, 'fee_amount' => 7000, 'net_amount' => 93000]);
        $this->post('/withdraw', ['amount' => 100000])->assertSessionHas('error');
        $this->assertDatabaseCount('withdraw_requests', 2);
        $this->assertDatabaseCount('withdrawal_card_purchases', 0);
    }

    public function test_settings_apply_to_web_and_api_and_reservations_reset_at_midnight(): void
    {
        $user = $this->member();
        $this->actingAs($user)->post('/withdraw', ['amount' => 100000])->assertSessionHas('success');
        $admin = AdminUser::create(['username' => 'settingadmin', 'password' => 'password', 'status' => 'active']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin->givePermissionTo('Manage:WithdrawalCard');
        $this->actingAs($admin, 'admin');
        Livewire::test(WithdrawalCards::class)->callAction('rules', ['minimum' => 200000, 'daily_limit' => 100000])
            ->assertHasActionErrors(['daily_limit']);
        Livewire::test(WithdrawalCards::class)->callAction('rules', ['minimum' => 50000, 'daily_limit' => 250000])
            ->assertHasNoActionErrors();
        $this->actingAs($user, 'web')->get('/withdraw/create')->assertOk()
            ->assertSee('min="50000"', false)->assertSee('max="150000"', false);
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/withdraw')->assertOk()->assertJsonPath('data.self_service.remaining', 150000);
        $this->postJson('/api/v1/withdraw', ['amount' => 49000])->assertStatus(400);
        $this->postJson('/api/v1/withdraw', ['amount' => 150000])->assertCreated();
        $this->postJson('/api/v1/withdraw', ['amount' => 50000])->assertStatus(400);
        $this->getJson('/api/v1/withdraw')->assertJsonPath('data.can_withdraw', false);
        app(WithdrawService::class)->reject(WithdrawRequest::first(), $admin);
        $this->getJson('/api/v1/withdraw')->assertJsonPath('data.self_service.remaining', 100000);
        $this->at('2026-12-23 00:00:00');
        $this->getJson('/api/v1/withdraw')->assertJsonPath('data.self_service.remaining', 250000);
        $this->postJson('/api/v1/withdraw', ['amount' => 250000])->assertCreated();
        app(WithdrawService::class)->reject(WithdrawRequest::where('amount', 150000)->first(), $admin);
        $this->getJson('/api/v1/withdraw')->assertJsonPath('data.self_service.remaining', 0);
    }

    public function test_cards_are_full_price_once_each_stack_and_keep_purchased_terms(): void
    {
        $user = $this->member();
        $this->actingAs($user);
        $green = WithdrawalCard::where('code', 'green')->firstOrFail();
        $red = WithdrawalCard::where('code', 'red')->firstOrFail();
        $this->buy($green)->assertSessionHas('success');
        $this->assertEquals(2000000, WithdrawalCardService::quota($user)['daily_limit']);
        $this->buy($green)->assertSessionHas('error');
        $green->update(['daily_limit' => 4300000, 'is_active' => false, 'duration_days' => 1]);
        $this->get('/withdrawal-cards')->assertOk()->assertSee('green.webp')->assertSee('2,000,000');
        $red->update(['duration_days' => 1]);
        Sanctum::actingAs($user);
        $url = '/api/v1/withdrawal-cards/'.$red->id.'/purchase';
        $this->postJson($url, $red->terms() + ['confirm' => true])->assertCreated()
            ->assertJsonPath('data.quota.daily_limit', 6000000)
            ->assertJsonPath('data.quota.minimum', 110000);
        $this->postJson($url, $red->terms() + ['confirm' => true])->assertStatus(409);
        $this->assertDatabaseCount('withdrawal_card_purchases', 2);
        $this->assertDatabaseCount('wallet_transactions', 2);
        $this->assertDatabaseHas('wallet_transactions', ['type' => 'withdrawal_card_purchase', 'amount' => 2000000]);
        $this->assertDatabaseHas('wallets', ['type' => 'recharge', 'balance' => 46700000]);
        $this->assertDatabaseHas('wallets', ['type' => 'withdrawable', 'balance' => 50000000]);
        $this->postJson('/api/v1/withdraw', ['amount' => 100000])->assertStatus(400);
        $this->postJson('/api/v1/withdraw', ['amount' => 6000000])->assertCreated();
        $this->assertDatabaseHas('withdraw_requests', ['fee_amount' => 420000, 'net_amount' => 5580000]);
        $this->at('2026-12-23 14:59:59');
        $this->assertEquals(6000000, WithdrawalCardService::quota($user)['remaining']);
        $this->at('2026-12-23 15:00:00');
        $this->getJson('/api/v1/withdrawal-cards')->assertOk()->assertJsonPath('data.quota.remaining', 2000000)
            ->assertJsonPath('data.cards.1.expired', true);
        $this->postJson($url, $red->terms() + ['confirm' => true])->assertStatus(409);
        $this->assertDatabaseCount('withdrawal_card_purchases', 2);
    }

    public function test_buying_a_card_keeps_usage_and_only_a_confirmed_refund_releases_the_quota(): void
    {
        $user = $this->member();
        $this->actingAs($user);
        $pending = app(WithdrawService::class)->submit($user, 100000);
        $this->buy(WithdrawalCard::first())->assertSessionHas('success');
        $this->assertEquals(1900000, WithdrawalCardService::quota($user)['remaining']);
        $pending->update(['status' => WithdrawRequest::STATUS_APPROVED, 'payout_status' => WithdrawRequest::PAYOUT_COMPLETED]);
        $this->assertEquals(1900000, WithdrawalCardService::quota($user)['remaining']);
        $pending->update(['payout_status' => WithdrawRequest::PAYOUT_REFUND_REVIEW]);
        $this->assertEquals(1900000, WithdrawalCardService::quota($user)['remaining']);
        $pending->update(['payout_status' => WithdrawRequest::PAYOUT_REFUNDED]);
        $this->assertEquals(2000000, WithdrawalCardService::quota($user)['remaining']);
    }

    public function test_invalid_or_stale_offers_never_charge_either_wallet(): void
    {
        $user = $this->member();
        Sanctum::actingAs($user);
        $card = WithdrawalCard::first();
        $url = '/api/v1/withdrawal-cards/'.$card->id.'/purchase';
        $data = $card->terms() + ['confirm' => true];
        $this->postJson($url, $card->terms())->assertJsonValidationErrors('confirm');
        $this->postJson($url, $data + ['wallet_type' => 'withdrawable'])->assertJsonValidationErrors('wallet_type');
        $card->update(['is_active' => false]);
        $this->postJson($url, $data)->assertStatus(409);
        $this->getJson('/api/v1/withdrawal-cards')->assertJsonCount(4, 'data.cards');
        $card->update(['is_active' => true, 'price' => 2400000]);
        $this->postJson($url, $data)->assertStatus(409);
        Wallet::where('type', Wallet::TYPE_RECHARGE)->update(['balance' => 2300000]);
        $this->postJson($url, $card->terms() + ['confirm' => true])->assertStatus(409);
        $this->assertDatabaseCount('withdrawal_card_purchases', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_assisted_channel_is_independent_and_offline_fallback_keeps_ordinary_withdrawals(): void
    {
        $user = $this->member();
        $this->actingAs($user)->post('/withdraw', ['amount' => 100000])->assertSessionHas('success');
        $this->get('/withdraw/create')->assertOk()->assertSee(route('contact.index'));
        $this->withoutMiddleware(\App\Http\Middleware\HumanOnly::class)->get(route('contact.index'))
            ->assertOk()->assertSee('https://example.com/help');
        app(AdminWalletDecreaseService::class)->decrease($user, null, Wallet::TYPE_WITHDRAWABLE, 500000, 'Manual settlement');
        $this->assertEquals(100000, WithdrawalCardService::quota($user)['used']);
        $this->assertDatabaseHas('wallets', ['type' => 'withdrawable', 'balance' => 49400000, 'locked_balance' => 100000]);
        Contact::query()->update(['status' => 'inactive']);
        $this->get('/withdrawal-cards')->assertNotFound();
        $this->post('/withdraw', ['amount' => 300000])->assertSessionHas('success');
        $this->assertDatabaseCount('withdrawal_card_purchases', 0);
    }

    public function test_purchase_records_are_protected_and_searchable(): void
    {
        $user = $this->member();
        $this->actingAs($user);
        $this->buy(WithdrawalCard::first())->assertSessionHas('success');
        $admin = AdminUser::create(['username' => 'recordsadmin', 'password' => 'password', 'status' => 'active']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin, 'admin');
        Livewire::test(WithdrawalCardRecords::class)->assertForbidden();
        $admin->givePermissionTo('Manage:WithdrawalCard');
        $records = WithdrawalCardPurchase::all();
        Livewire::test(WithdrawalCardRecords::class)->searchTable('cardtester')->assertCanSeeTableRecords($records)
            ->searchTable('nobody')->assertCanNotSeeTableRecords($records);
    }

    public function test_only_authorized_admins_can_edit_each_card_and_clear_its_expiry(): void
    {
        $cards = WithdrawalCard::orderBy('id')->get();
        $this->assertSame([
            'green' => [1300000, 2000000], 'red' => [2000000, 4000000],
            'yellow' => [5000000, 7000000], 'gold' => [8000000, 15000000],
            'black' => [10000000, 20000000],
        ], $cards->mapWithKeys(fn ($card) => [$card->code => [$card->price, $card->daily_limit]])->all());
        $this->assertTrue($cards->every(fn ($card) => $card->duration_days === null && $card->is_active));
        $admin = AdminUser::create(['username' => 'cardsadmin', 'password' => 'password', 'status' => 'active']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin, 'admin');
        $this->assertFalse(WithdrawalCards::canAccess());
        Livewire::test(WithdrawalCards::class)->assertForbidden();
        $admin->givePermissionTo('Manage:WithdrawalCard');
        $green = $cards->first();
        $page = Livewire::test(WithdrawalCards::class)->assertCanSeeTableRecords($cards);
        $page->callTableAction('edit', $green, [
            'price' => 0, 'daily_limit' => -1, 'duration_days' => 0,
        ])->assertHasTableActionErrors(['price', 'daily_limit', 'duration_days']);
        $data = ['price' => 1400000, 'daily_limit' => 3000000, 'duration_days' => 30, 'is_active' => false];
        $page->callTableAction('edit', $green, $data)->assertHasNoTableActionErrors();
        $this->assertDatabaseHas('withdrawal_cards', ['code' => 'green'] + $data);
        $this->assertDatabaseHas('withdrawal_cards', ['code' => 'red', 'price' => 2000000, 'duration_days' => null]);
        $page->callTableAction('edit', $green, ['duration_days' => null, 'is_active' => true])
            ->assertHasNoTableActionErrors();
        $this->assertDatabaseHas('withdrawal_cards', ['code' => 'green', 'duration_days' => null, 'is_active' => true]);
    }

    public function test_super_admin_sees_the_card_settings_in_the_admin_panel(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = AdminUser::create(['username' => 'cardsowner', 'password' => 'password', 'status' => 'active']);
        $admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('super_admin', 'admin'));
        $this->actingAs($admin, 'admin');
        $this->assertTrue(WithdrawalCards::canAccess());
        $this->assertSame(__('filament.platform_management'), WithdrawalCards::getNavigationGroup());
        Livewire::test(WithdrawalCards::class)
            ->assertSee(__('withdrawal_cards.names.yellow'))
            ->assertSee(__('withdrawal_cards.names.gold'))
            ->assertSee(__('filament.lifetime'));
    }
}
