<?php

namespace Tests\Feature;

use App\Filament\Resources\AdminUsers\Pages\EditAdminUser;
use App\Filament\Resources\AdminUsers\Pages\ListAdminUsers;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Http\Middleware\HumanOnly;
use App\Models\AdminUser;
use App\Models\CommissionLevel;
use App\Models\Contact;
use App\Models\Product;
use App\Models\SvipPackage;
use App\Models\SvipPurchase;
use App\Models\TeamAssignment;
use App\Models\User;
use App\Models\UserProduct;
use App\Services\CommissionService;
use App\Services\DailyIncomeClaimService;
use App\Services\OtpService;
use App\Services\TeamTransferService;
use App\Support\WhatsAppContacts;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TeamTransferTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private AdminUser $owner;

    private AdminUser $source;

    private AdminUser $first;

    private AdminUser $second;

    private TeamTransferService $service;

    protected function setUp(): void
    {
        foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:'] as $key => $value) {
            putenv("$key=$value");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        parent::setUp();
        Http::fake();
        $this->withoutMiddleware(HumanOnly::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->owner = $this->admin(null);
        $this->source = $this->admin($this->member());
        $this->source->update(['status' => 'inactive']);
        $this->first = $this->admin($this->member());
        $this->second = $this->admin($this->member());
        $this->service = app(TeamTransferService::class);
    }

    private function member(?User $parent = null, string $status = 'active', bool $virtual = false): User
    {
        $n = ++$this->seq;

        return User::withoutEvents(fn () => User::create([
            'name' => "Member $n", 'username' => "member$n", 'password' => 'password',
            'referral_code' => "REF$n", 'referrer_id' => $parent?->id, 'status' => $status, 'is_virtual' => $virtual,
        ]));
    }

    private function admin(?User $root): AdminUser
    {
        $admin = AdminUser::create(['username' => 'support'.++$this->seq, 'managed_user_id' => $root?->id,
            'whatsapp' => '6012345678'.$this->seq, 'password' => 'password', 'status' => 'active']);
        $admin->assignRole(Role::findOrCreate($root ? 'Support' : 'super_admin', 'admin'));

        return $admin;
    }

    private function product(User $member, int $interval = 24, int $price = 100): UserProduct
    {
        $product = Product::create(['name' => 'Test', 'code' => 'P'.++$this->seq, 'product_type' => Product::TYPE_NORMAL,
            'price' => $price, 'daily_income' => 20, 'duration_days' => 4, 'status' => 'active']);

        return UserProduct::create([
            'user_id' => $member->id, 'product_id' => $product->id, 'status' => 'active',
            'price_snapshot' => $price, 'daily_income_snapshot' => 20, 'duration_days_snapshot' => 4,
            'claim_interval_hours_snapshot' => $interval, 'total_claims_snapshot' => 4,
            'purchased_at' => now()->subHours($interval), 'next_claim_at' => now(),
            'expires_at' => now()->addDays(4)->endOfDay(), 'claimed_days' => 0, 'missed_days' => 0,
        ]);
    }

    private function transfer(): void
    {
        $ids = [$this->first->id, $this->second->id];
        $preview = $this->service->preview($this->owner, $this->source, $ids);
        $this->service->execute($this->owner, $this->source, $ids, $preview['signature']);
    }

    public function test_split_is_individual_reconciled_and_preserves_referrals_and_bans(): void
    {
        $parent = $this->member($this->source->managedUser, 'inactive');
        $a = $this->member($parent);
        $b = $this->member($a);
        $c = $this->member($b);
        $banned = $this->member($a, 'suspended');
        $virtual = $this->member($a, 'active', true);
        foreach ([$a, $b, $c, $banned, $virtual] as $member) {
            $this->product($member);
        }
        $this->transfer();
        $this->assertEqualsCanonicalizing([$a->id, $c->id], $this->first->fresh()->managedDownlineUserIds());
        $this->assertSame([$b->id], $this->second->fresh()->managedDownlineUserIds());
        $this->assertSame($a->id, $b->fresh()->referrer_id);
        $this->assertNull($parent->fresh()->teamAssignment->admin_id);
        $this->assertSame('suspended', $banned->fresh()->status);
        $this->assertNull($banned->fresh()->teamAssignment);
        $this->assertNull($virtual->fresh()->teamAssignment);
        $this->assertDatabaseCount('team_assignments', 4);
        $this->service->assign($this->owner, $parent, $this->second->id);
        $this->service->restore($this->second, $parent);
        $this->assertSame('inactive', $parent->fresh()->status);
        $this->assertNull($parent->fresh()->team_paused_at);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->expectException(AuthorizationException::class);
        $this->service->restore($this->second, $a);
    }

    public function test_changed_preview_and_forged_transfers_cannot_commit(): void
    {
        $a = $this->member($this->source->managedUser);
        $this->product($a);
        $ids = [$this->first->id];
        $preview = $this->service->preview($this->owner, $this->source, $ids);
        $this->member($a);
        try {
            $this->service->execute($this->owner, $this->source, $ids, $preview['signature']);
            $this->fail('Stale preview accepted');
        } catch (ValidationException) {
            $this->assertDatabaseCount('team_transfers', 0);
            $this->assertNull($a->fresh()->team_paused_at);
        }
        $this->expectException(AuthorizationException::class);
        $this->service->execute($this->first, $this->source, $ids, $preview['signature']);
    }

    public function test_pause_survives_expiry_midnight_and_automated_claims_and_is_resumed_exactly_once(): void
    {
        $this->travelTo(now()->setTime(17, 30));
        $user = $this->member($this->source->managedUser);
        $daily = $this->product($user);
        $daily->update(['next_claim_at' => now()->startOfDay()->addHour()]);
        $hourly = $this->product($user, 5);
        $hourly->update(['next_claim_at' => now()->addHour()]);
        $pass = SvipPackage::create(['name' => 'Auto', 'price' => 123, 'duration_days' => 1, 'is_active' => true]);
        $svip = SvipPurchase::create(['user_id' => $user->id, 'svip_package_id' => $pass->id,
            'amount' => 123, 'started_at' => now(), 'expires_at' => now()->addDay(), 'status' => 'active']);
        $this->transfer();
        $this->artisan('svip:auto-claim-daily-income')->assertSuccessful();
        $this->travel(128)->hours();
        $this->artisan('products:sync-status')->assertSuccessful();
        $this->artisan('svip:auto-claim-daily-income')->assertSuccessful();
        $this->assertDatabaseCount('daily_income_claims', 0);
        $this->assertSame('active', $daily->fresh()->status);
        $this->assertSame(0, $daily->fresh()->missed_days);
        $this->assertSame('active', $svip->fresh()->status);
        $this->service->restore($this->first, $user);
        $this->assertTrue($daily->fresh()->next_claim_at->equalTo(now()));
        $this->assertFalse($hourly->fresh()->handover_claim_window);
        $this->assertTrue($hourly->fresh()->next_claim_at->equalTo(now()->addHour()));
        $this->assertTrue($hourly->fresh()->expires_at->equalTo($hourly->expires_at->copy()->addHours(128)));
        $this->assertTrue($svip->fresh()->expires_at->equalTo(now()->addDay()));
        $this->artisan('products:sync-status')->assertSuccessful();
        $claim = app(DailyIncomeClaimService::class)->claim($user->fresh(), $daily->fresh());
        $this->assertSame(1, $claim->claim_day_no);
        $this->assertSame(0, $daily->fresh()->missed_days);
        $this->expectException(AuthorizationException::class);
        $this->service->restore($this->first, $user);
    }

    public function test_handover_keeps_late_evening_slot_open_across_midnight_without_moving_the_next_slot(): void
    {
        $this->travelTo(Carbon::parse('2026-12-14 15:36:50'));
        $user = $this->member($this->source->managedUser);
        $daily = $this->product($user);
        $daily->update([
            'purchased_at' => '2026-12-08 11:47:57', 'next_claim_at' => '2026-12-15 11:47:57',
            'claimed_days' => 6, 'total_claims_snapshot' => 31, 'duration_days_snapshot' => 31,
            'expires_at' => '2027-01-08 23:59:59',
        ]);
        $this->transfer();
        $this->travelTo(Carbon::parse('2026-12-15 03:44:16'));
        $this->service->restore($this->first, $user);
        $this->assertSame('2026-12-15 23:55:23', $daily->fresh()->next_claim_at->toDateTimeString());
        $this->assertSame('2027-01-09 23:55:23', $daily->fresh()->expires_at->toDateTimeString());

        $this->travelTo(Carbon::parse('2026-12-16 00:01:03'));
        $this->artisan('products:sync-status')->assertSuccessful();
        $this->assertSame(0, $daily->fresh()->missed_days);
        $service = app(DailyIncomeClaimService::class);
        $this->travelTo(Carbon::parse('2026-12-16 23:55:22'));
        $claim = $service->claim($user, $daily);
        $this->assertSame(7, $claim->claim_day_no);
        $this->assertSame('2026-12-15 23:55:23', $claim->claimable_at->toDateTimeString());
        try {
            $service->claim($user, $daily);
            $this->fail('Claimed twice in one window');
        } catch (\RuntimeException $e) {
            $this->assertSame(__('daily_income.not_claimable_yet'), $e->getMessage());
        }
        $this->travel(1)->second();
        $this->assertSame(8, $service->claim($user, $daily)->claim_day_no);
        $this->assertDatabaseCount('wallet_transactions', 2);
        $this->assertSame('2026-12-17 23:55:23', $daily->fresh()->next_claim_at->toDateTimeString());
    }

    public function test_handover_skips_only_fully_elapsed_slots_even_without_scheduler_and_expires_after_last(): void
    {
        $this->travelTo(Carbon::parse('2026-12-14 18:10:10'));
        $user = $this->member($this->source->managedUser);
        $manual = $this->product($user);
        $auto = $this->product($user);
        $this->transfer();
        $this->service->restore($this->first, $user);
        $this->travel(48)->hours();
        $service = app(DailyIncomeClaimService::class);
        $this->assertSame(3, $service->claim($user, $manual)->claim_day_no);
        $this->assertSame(3, $service->claim($user, $auto, 'svip_auto_claim')->claim_day_no);
        $this->assertSame(2, $auto->fresh()->missed_days);

        $this->travel(48)->hours();
        try {
            $service->claim($user, $manual);
            $this->fail('Last window already closed');
        } catch (\RuntimeException $e) {
            $this->assertSame(__('daily_income.product_expired'), $e->getMessage());
        }
        $this->assertSame('expired', $manual->fresh()->status);
        $this->artisan('products:sync-status --handover-only')->assertSuccessful();
        $this->assertSame('expired', $auto->fresh()->status);
        $this->assertSame(3, $auto->fresh()->missed_days);
        $this->assertNull($auto->fresh()->next_claim_at);
        $this->assertSame('inactive', $user->fresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 2);
    }

    public function test_handover_pausing_again_preserves_an_open_slot_but_not_an_earlier_missed_one(): void
    {
        $this->travelTo(Carbon::parse('2026-12-14 18:00:00'));
        $user = $this->member($this->source->managedUser);
        $daily = $this->product($user);
        $this->transfer();
        $this->service->restore($this->first, $user);
        $this->travel(32)->hours();
        $targets = [$this->second->id];
        $preview = $this->service->preview($this->owner, $this->first, $targets);
        $this->service->execute($this->owner, $this->first, $targets, $preview['signature']);
        $this->travel(3)->days();
        $this->artisan('products:sync-status --handover-only')->assertSuccessful();
        $this->assertSame(0, $daily->fresh()->missed_days);
        $this->service->restore($this->second, $user);
        $this->assertSame(1, $daily->fresh()->missed_days);
        $this->assertTrue($daily->fresh()->next_claim_at->equalTo(now()));
        $this->travel(23)->hours();
        $this->assertSame(2, app(DailyIncomeClaimService::class)->claim($user, $daily)->claim_day_no);
    }

    public function test_handover_backfill_reopens_only_an_unpaid_still_open_midnight_skip_and_runs_once(): void
    {
        $this->travelTo(Carbon::parse('2026-12-14 15:36:50'));
        $user = $this->member($this->source->managedUser);
        $last = $this->product($user);
        $last->update([
            'purchased_at' => '2026-12-10 15:30:41', 'claimed_days' => 3, 'next_claim_at' => '2026-12-14 15:30:41',
            'expires_at' => '2026-12-14 23:59:59',
        ]);
        $this->transfer();
        $this->travelTo(Carbon::parse('2026-12-14 15:48:07'));
        $this->service->restore($this->first, $user);

        // Recreate the legacy sync after the last available slot was cut short at midnight.
        $this->travelTo(Carbon::parse('2026-12-15 00:01:03'));
        $last->refresh()->forceFill([
            'handover_claim_window' => false, 'next_claim_at' => '2026-12-15 15:41:58',
            'expires_at' => '2026-12-15 00:11:16', 'missed_days' => 1, 'status' => 'expired',
        ])->save();
        $user->refresh()->update(['status' => 'inactive']);
        $this->travelTo(Carbon::parse('2026-12-15 09:30:00'));
        $migration = require database_path('migrations/2026_12_15_000002_backfill_handover_claim_windows.php');
        $migration->up();
        $migration->up();
        $this->assertSame('active', $user->fresh()->status);
        $this->assertSame(0, $last->fresh()->missed_days);
        $this->assertSame('2026-12-14 15:48:07', $last->fresh()->next_claim_at->toDateTimeString());
        $this->assertSame('2026-12-15 15:48:07', $last->fresh()->expires_at->toDateTimeString());
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->travelTo(Carbon::parse('2026-12-15 15:48:06'));
        $this->assertSame(4, app(DailyIncomeClaimService::class)->claim($user, $last)->claim_day_no);
        $migration->up();
        $this->assertSame('expired', $last->fresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_handover_backfill_excludes_later_purchases_inherited_members_and_paid_periods(): void
    {
        $this->travelTo(Carbon::parse('2026-12-14 16:00:00'));
        $user = $this->member($this->source->managedUser);
        $paid = $this->product($user);
        $paid->update(['missed_days' => 1]);
        $unpaid = $this->product($user);
        $hourly = $this->product($user, 5);
        $this->transfer();
        $this->travel(1)->hour();
        $this->service->restore($this->first, $user);
        $inherited = $this->member($user);
        TeamTransferService::inheritAssignment($inherited, $user);
        $other = $this->product($inherited);
        $this->travelTo(Carbon::parse('2026-12-15 00:01:03'));
        app(DailyIncomeClaimService::class)->claim($user, $paid);
        $paid->refresh()->forceFill(['handover_claim_window' => false])->save();
        $unpaid->refresh()->forceFill(['handover_claim_window' => false, 'missed_days' => 1, 'next_claim_at' => '2026-12-15 17:00:00'])->save();
        $new = $this->product($user);
        $new->update(['purchased_at' => now(), 'next_claim_at' => now()->addDay()]);
        $this->travel(8)->hours();
        $migration = require database_path('migrations/2026_12_15_000002_backfill_handover_claim_windows.php');
        $migration->up();
        $this->assertTrue($paid->fresh()->handover_claim_window);
        $this->assertSame(1, $paid->fresh()->missed_days);
        $this->assertSame('2026-12-15 17:00:00', $paid->fresh()->next_claim_at->toDateTimeString());
        $this->assertSame(0, $unpaid->fresh()->missed_days);
        $this->assertSame('2026-12-14 17:00:00', $unpaid->fresh()->next_claim_at->toDateTimeString());
        foreach ([$new, $other, $hourly] as $product) {
            $this->assertFalse($product->fresh()->handover_claim_window);
        }
        $this->artisan('products:sync-status --handover-only')->assertSuccessful();
        $this->assertSame(0, $other->fresh()->missed_days);
        $this->artisan('products:sync-status')->assertSuccessful();
        $this->assertSame(1, $other->fresh()->missed_days);
        $this->assertSame(0, $unpaid->fresh()->missed_days);
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_only_verified_credentials_receive_contact_details_and_existing_sessions_are_blocked(): void
    {
        Contact::create(['name' => 'Customer service', 'type' => Contact::TYPE_LINK, 'status' => Contact::STATUS_ACTIVE,
            'link' => 'https://example.test/service', 'sort_order' => 1]);
        $user = $this->member($this->source->managedUser);
        $this->product($user);
        $manual = $this->member($user, 'inactive');
        $user->createToken('old');
        $this->transfer();
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->postJson('/api/v1/login', ['username' => $user->username, 'password' => 'wrong'])
            ->assertUnauthorized()->assertJsonMissingPath('errors.contact_url');
        $credentials = ['username' => $user->username, 'password' => 'password'];
        $this->postJson('/api/v1/login', $credentials)->assertForbidden()
            ->assertJsonPath('errors.uid', $user->id)->assertJsonPath('errors.whatsapp', $this->first->whatsapp)
            ->assertJsonMissingPath('data.access_token');
        $this->postJson('/api/v1/login', ['username' => $manual->username, 'password' => 'password'])
            ->assertForbidden()->assertJsonPath('errors.code', 'team_transfer_pending')->assertJsonPath('errors.whatsapp', null)
            ->assertJsonPath('errors.contact_url', 'https://example.test/service');
        $this->post('/login', $credentials)->assertSessionHas('team_notice.whatsapp', $this->first->whatsapp);
        $this->assertGuest('web');
        $this->actingAs($user->fresh(), 'web')->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest('web');
        $this->service->restore($this->first, $user);
        $this->postJson('/api/v1/login', $credentials)->assertOk();
    }

    public function test_commission_follows_only_original_manager_slot_and_respects_product_qualification(): void
    {
        foreach ([1 => 10, 2 => 5] as $level => $rate) {
            CommissionLevel::create(['level' => $level, 'name' => 'Level '.$level, 'rate_percent' => $rate, 'is_active' => true]);
        }
        $parent = $this->member($this->source->managedUser);
        $child = $this->member($parent);
        $this->product($this->source->managedUser);
        $this->product($this->first->managedUser, price: 50);
        $this->product($this->second->managedUser);
        $p = $this->product($parent);
        $c = $this->product($child);
        $this->transfer();
        $this->service->restore($this->first, $parent);
        $this->service->restore($this->second, $child);
        $income = app(DailyIncomeClaimService::class);
        $income->claim($parent->fresh(), $p);
        $this->assertDatabaseCount('commission_records', 0);
        $income->claim($child->fresh(), $c);
        $this->assertDatabaseHas('commission_records', ['earner_user_id' => $parent->id, 'generation_level' => 1, 'amount' => 2]);
        $this->assertDatabaseHas('commission_records', ['earner_user_id' => $this->second->managed_user_id, 'generation_level' => 2, 'amount' => 1]);
        $this->assertDatabaseCount('commission_records', 2);
        $this->assertDatabaseHas('wallet_transactions', ['type' => 'commission', 'user_id' => $this->second->managed_user_id, 'amount' => 1]);
    }

    public function test_filament_preview_submit_and_recipient_restoration(): void
    {
        $user = $this->member($this->source->managedUser);
        $this->product($user);
        $this->member($user, 'inactive');
        $this->owner->givePermissionTo(Permission::findOrCreate('ViewAny:AdminUser', 'admin'));
        $this->actingAs($this->owner, 'admin');
        $action = TestAction::make('transferTeam')->table($this->source);
        Livewire::test(ListAdminUsers::class)->assertOk()->mountAction($action)
            ->set('mountedActions.0.data.targets', [(string) $this->first->id])
            ->assertMountedActionModalSee($this->first->username.' · '.$this->first->managedUser->username.' × 1')
            ->assertMountedActionModalSee(__('transfer.summary', ['total' => 2, 'manual' => 1, 'excluded' => 0]))
            ->set('mountedActions.0.data.confirmed', true)
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertNotNull($user->fresh()->team_paused_at);
        $this->first->givePermissionTo(Permission::findOrCreate('ViewAny:User', 'admin'));
        $this->actingAs($this->first, 'admin');
        Livewire::test(ListUsers::class)->assertCanSeeTableRecords([$user])
            ->callAction(TestAction::make('restoreTeamMember')->table($user))
            ->assertHasNoActionErrors();
        $this->assertNull($user->fresh()->team_paused_at);
    }

    public function test_uid_lookup_and_manual_assignment_are_separate_from_restoring_login(): void
    {
        $user = $this->member($this->source->managedUser, 'inactive');
        $user->update(['username' => 'lookupname', 'referral_code' => 'FINDME']);
        $other = $this->member($user);
        $this->product($other);
        $this->transfer();

        $permission = Permission::findOrCreate('ViewAny:User', 'admin');
        $this->owner->givePermissionTo($permission);
        $this->actingAs($this->owner, 'admin');
        Livewire::test(ListUsers::class)
            ->filterTable('team_transfer', 'unassigned')
            ->searchTable((string) $user->id)
            ->assertCanSeeTableRecords([$user])->assertCanNotSeeTableRecords([$other])
            ->callAction(TestAction::make('assignSupport')->table($user), ['target' => $this->second->id])
            ->assertHasNoActionErrors();
        $this->assertSame($this->second->id, $user->fresh()->teamAssignment->admin_id);
        $this->assertNotNull($user->fresh()->team_paused_at);
        $this->first->givePermissionTo($permission);
        $this->actingAs($this->first, 'admin');
        Livewire::test(ListUsers::class)->filterTable('team_transfer', 'pending')
            ->assertCanSeeTableRecords([$other])->assertCanNotSeeTableRecords([$user]);
    }

    public function test_master_can_set_recipient_whatsapp_and_then_select_the_recipient(): void
    {
        $role = Role::findOrCreate('Master', 'admin');
        foreach (['ViewAny:AdminUser', 'Update:AdminUser', 'Execute:TeamTransfer'] as $name) {
            $role->givePermissionTo(Permission::findOrCreate($name, 'admin'));
        }
        $master = AdminUser::create(['username' => 'manager', 'password' => 'password', 'status' => 'active']);
        $master->assignRole($role);
        $this->actingAs($master, 'admin');
        $this->first->update(['username' => '1002', 'whatsapp' => null]);
        $this->assertArrayNotHasKey($this->first->id, $this->service->recipients($this->source));

        Livewire::test(EditAdminUser::class, ['record' => $this->first->id])
            ->assertFormFieldVisible('whatsapp')->assertFormFieldHidden('name')
            ->assertFormFieldDisabled('managed_user_id')
            ->fillForm(['whatsapp' => '+84912345678'])->call('save')->assertHasFormErrors(['whatsapp'])
            ->fillForm(['whatsapp' => '84912345678'])->call('save')->assertHasNoFormErrors();
        $saved = $this->first->fresh();
        $this->assertSame('84912345678', $saved->whatsapp);
        $this->assertSame($this->first->password, $saved->password);
        $this->assertSame($this->first->managed_user_id, $saved->managed_user_id);
        $this->assertTrue($saved->isSupport());
        $this->assertArrayHasKey($saved->id, $this->service->recipients($this->source));
        Livewire::test(EditAdminUser::class, ['record' => $this->first->id])->assertFormSet(['whatsapp' => '84912345678']);
        Livewire::test(EditAdminUser::class, ['record' => $master->id])->assertFormFieldHidden('whatsapp');
    }

    public function test_admin_without_team_transfer_cannot_view_or_change_support_whatsapp(): void
    {
        $admin = AdminUser::create(['username' => 'editor', 'password' => 'password', 'status' => 'active']);
        $admin->givePermissionTo(Permission::findOrCreate('ViewAny:AdminUser', 'admin'));
        $admin->givePermissionTo(Permission::findOrCreate('Update:AdminUser', 'admin'));
        $admin->givePermissionTo(['AssignSupport:TeamTransfer', 'RestoreLogin:TeamTransfer']);
        $this->actingAs($admin, 'admin');
        Livewire::test(EditAdminUser::class, ['record' => $this->first->id])
            ->assertFormFieldHidden('whatsapp')->assertSet('data.whatsapp', null)
            ->set('data.whatsapp', '84912345678')->call('save')->assertHasNoFormErrors();
        $this->assertSame($this->first->whatsapp, $this->first->fresh()->whatsapp);
    }

    public function test_support_contacts_accept_multiple_lines_and_reject_invalid_links_without_overwriting(): void
    {
        $this->owner->givePermissionTo(Permission::findOrCreate('ViewAny:AdminUser', 'admin'));
        $this->owner->givePermissionTo(Permission::findOrCreate('Update:AdminUser', 'admin'));
        $this->actingAs($this->owner, 'admin');
        $old = $this->first->whatsapp;
        $contacts = $old."\nhttps://wa.me/84912345678\nhttps://api.whatsapp.com/send?phone=60123456789";
        Livewire::test(EditAdminUser::class, ['record' => $this->first->id])
            ->assertOk()->assertFormSet(['whatsapp' => $old])
            ->fillForm(['whatsapp' => $contacts])->call('save')->assertHasNoFormErrors();
        Livewire::test(EditAdminUser::class, ['record' => $this->first->id])
            ->assertFormSet(['whatsapp' => $contacts])
            ->fillForm(['whatsapp' => $old."\nhttps://wa.me.example.org/84912345678"])
            ->call('save')->assertHasFormErrors(['whatsapp']);
        $this->assertSame($contacts, $this->first->fresh()->whatsapp);
        $this->assertArrayHasKey($this->first->id, $this->service->recipients($this->source));
    }

    public function test_each_login_notice_returns_one_matching_whatsapp_contact_for_the_assigned_admin(): void
    {
        $this->first->update(['whatsapp' => "https://wa.me/84912345678\r\n\n60123456789\nhttps://wa.me/60123456789"]);
        $this->assertSame(['84912345678', '60123456789'], array_column(WhatsAppContacts::parse($this->first->whatsapp), 'number'));
        $user = $this->member($this->source->managedUser);
        $this->product($user);
        $this->transfer();
        $credentials = ['username' => $user->username, 'password' => 'password'];
        $notice = $this->postJson('/api/v1/login', $credentials)->assertForbidden()->json('errors');
        $this->assertContains($notice['whatsapp'], ['84912345678', '60123456789']);
        $this->assertSame('https://wa.me/'.$notice['whatsapp'].'?text=UID%20'.$user->id, $notice['contact_url']);

        $this->first->update(['whatsapp' => 'https://api.whatsapp.com/send?phone=84912345678&text=Hello%20there']);
        $this->post('/login', $credentials)
            ->assertSessionHas('team_notice.whatsapp', '84912345678')
            ->assertSessionHas('team_notice.contact_url', 'https://wa.me/84912345678?text=Hello%20there%0AUID%20'.$user->id);

        $this->first->update(['whatsapp' => 'https://wa.me/message/ABC123']);
        $this->postJson('/api/v1/login', $credentials)->assertForbidden()
            ->assertJsonPath('errors.whatsapp', null)
            ->assertJsonPath('errors.contact_url', 'https://wa.me/message/ABC123');

        Contact::create(['name' => 'Customer service', 'type' => Contact::TYPE_LINK, 'status' => Contact::STATUS_ACTIVE,
            'link' => 'https://example.test/support', 'sort_order' => 1]);
        $this->first->update(['whatsapp' => null]);
        $this->assertArrayNotHasKey($this->first->id, $this->service->recipients($this->source));
        $this->assertSame('https://example.test/support', TeamAssignment::loginNotice($user->fresh())['contact_url']);
    }

    public function test_role_editor_can_delegate_assignment_and_restoration_independently(): void
    {
        $user = $this->member($this->source->managedUser, 'inactive');
        $this->transfer();
        $role = Role::findOrCreate('Master', 'admin');
        $master = AdminUser::create(['username' => 'manager', 'password' => 'password', 'status' => 'active']);
        $master->assignRole($role);
        $master->givePermissionTo(Permission::findOrCreate('ViewAny:User', 'admin'));
        $assign = TestAction::make('assignSupport')->table($user);
        $restore = TestAction::make('restoreTeamMember')->table($user);

        $this->actingAs($master, 'admin');
        Livewire::test(ListUsers::class)->assertActionHidden($assign)->assertActionHidden($restore);
        foreach (['ViewAny:Role', 'View:Role', 'Update:Role'] as $permission) {
            $this->owner->givePermissionTo(Permission::findOrCreate($permission, 'admin'));
        }
        $this->actingAs($this->owner, 'admin');
        Livewire::test(EditRole::class, ['record' => $role->id])
            ->assertSee('Transfer Entire Support Team')
            ->assertSee('Assign Support To Unassigned Members')->assertSee('Restore Login For Assigned Members')
            ->fillForm(['custom_permissions_tab' => ['AssignSupport:TeamTransfer']])
            ->call('save')->assertHasNoFormErrors();

        $this->actingAs($master->fresh(), 'admin');
        Livewire::test(ListUsers::class)->callAction($assign, ['target' => $this->second->id])->assertHasNoActionErrors();
        $this->assertSame($master->id, $user->fresh()->teamAssignment->assigned_by);
        Livewire::test(ListUsers::class)->assertActionHidden($assign)->assertActionHidden($restore);
        try {
            $this->service->restore($master, $user);
            $this->fail('Assignment permission must not grant restoration');
        } catch (AuthorizationException) {
            $this->assertNotNull($user->fresh()->team_paused_at);
        }

        $this->actingAs($this->owner, 'admin');
        Livewire::test(EditRole::class, ['record' => $role->id])
            ->fillForm(['custom_permissions_tab' => ['RestoreLogin:TeamTransfer']])
            ->call('save')->assertHasNoFormErrors();
        $this->actingAs($master->fresh(), 'admin');
        Livewire::test(ListUsers::class)->callAction($restore)->assertHasNoActionErrors();
        $this->assertNull($user->fresh()->team_paused_at);
        $this->assertSame($master->id, $user->fresh()->teamAssignment->restored_by);
        $this->expectException(AuthorizationException::class);
        $this->service->assign($master, $user, $this->first->id);
    }

    public function test_assignment_and_restoration_do_not_allow_team_transfer_or_override_support_scope(): void
    {
        $member = $this->member($this->source->managedUser);
        $this->product($member);
        $unassigned = $this->member($member, 'inactive');
        $this->transfer();
        $permissions = ['AssignSupport:TeamTransfer', 'RestoreLogin:TeamTransfer'];
        $this->second->givePermissionTo([...$permissions, 'Execute:TeamTransfer']);
        $this->assertFalse($this->second->canManageTeamTransfer('Execute:TeamTransfer'));
        $this->assertFalse($member->fresh()->teamAssignment->canRestore($this->second));
        $this->assertTrue($member->fresh()->teamAssignment->canRestore($this->first));
        try {
            $this->service->assign($this->second, $unassigned, $this->second->id);
            $this->fail('Support cannot take unassigned members');
        } catch (AuthorizationException) {
            $this->assertNull($unassigned->fresh()->teamAssignment->admin_id);
        }

        $master = AdminUser::create(['username' => 'manager', 'password' => 'password', 'status' => 'active']);
        $master->givePermissionTo($permissions);
        $this->assertFalse($unassigned->fresh()->teamAssignment->canRestore($master));
        $this->expectException(AuthorizationException::class);
        $this->service->preview($master, $this->first, [$this->second->id]);
    }

    public function test_transfer_permission_is_rechecked_at_confirmation_and_does_not_grant_assignment_or_restore(): void
    {
        $member = $this->member($this->source->managedUser);
        $this->product($member);
        $waiting = $this->member($member, 'inactive');
        $master = AdminUser::create(['username' => 'manager', 'password' => 'password', 'status' => 'active']);
        $role = Role::findOrCreate('Master', 'admin');
        $master->assignRole($role);
        $master->givePermissionTo(Permission::findOrCreate('ViewAny:AdminUser', 'admin'));
        $transfer = TestAction::make('transferTeam')->table($this->source);
        $this->actingAs($master, 'admin');
        Livewire::test(ListAdminUsers::class)->assertActionHidden($transfer);
        $role->givePermissionTo('Execute:TeamTransfer');
        $ids = [$this->first->id];
        $preview = $this->service->preview($master, $this->source, $ids);
        $role->revokePermissionTo('Execute:TeamTransfer');
        try {
            $this->service->execute($master, $this->source, $ids, $preview['signature']);
            $this->fail('Revoked transfer permission accepted');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('team_transfers', 0);
            $this->assertNull($member->fresh()->team_paused_at);
        }
        $role->givePermissionTo('Execute:TeamTransfer');
        $this->actingAs($master->fresh(), 'admin');
        Livewire::test(ListAdminUsers::class)->mountAction($transfer)
            ->set('mountedActions.0.data.targets', [(string) $this->first->id])
            ->set('mountedActions.0.data.confirmed', true)
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertDatabaseHas('team_transfers', ['created_by' => $master->id]);
        $this->assertFalse($member->fresh()->teamAssignment->canRestore($master));
        $this->expectException(AuthorizationException::class);
        $this->service->assign($master, $waiting, $this->first->id);
    }

    public function test_inactive_manager_cannot_use_delegated_permissions(): void
    {
        $member = $this->member($this->source->managedUser);
        $this->product($member);
        $this->transfer();
        $manager = AdminUser::create(['username' => 'inactive-manager', 'password' => 'password', 'status' => 'active']);
        $permissions = ['Execute:TeamTransfer', 'AssignSupport:TeamTransfer', 'RestoreLogin:TeamTransfer'];
        $manager->givePermissionTo($permissions);
        AdminUser::whereKey($manager->id)->update(['status' => 'inactive']);

        foreach ($permissions as $permission) {
            $this->assertFalse($manager->fresh()->canManageTeamTransfer($permission));
        }
        $this->expectException(AuthorizationException::class);
        $this->service->restore($manager, $member);
    }

    public function test_previous_commission_is_unchanged_when_claim_is_reprocessed_after_transfer(): void
    {
        CommissionLevel::create(['level' => 1, 'name' => 'Level 1', 'rate_percent' => 10, 'is_active' => true]);
        $member = $this->member($this->source->managedUser);
        $this->product($this->source->managedUser);
        $this->product($this->first->managedUser);
        $product = $this->product($member);
        $claim = app(DailyIncomeClaimService::class)->claim($member, $product);
        $this->travel(1)->hour();
        $this->transfer();
        $this->service->restore($this->first, $member);
        app(CommissionService::class)->payFromDailyIncomeClaim($member->fresh(), $product, $claim);
        $this->assertDatabaseCount('commission_records', 1);
        $this->assertDatabaseHas('commission_records', ['earner_user_id' => $this->source->managed_user_id, 'amount' => 2]);
        $this->assertDatabaseMissing('wallet_transactions', ['type' => 'commission', 'user_id' => $this->first->managed_user_id]);
    }

    public function test_large_transfer_splits_771_eligible_members_without_recharge_checks_or_duplicates(): void
    {
        $third = $this->admin($this->member());
        $targets = [$third->id, $this->second->id, $this->first->id];
        $parent = $this->member($this->source->managedUser);
        $template = $this->product($parent)->getAttributes();
        unset($template['id']);
        $members = $products = [];
        for ($i = 1; $i <= 1976; $i++) {
            $members[] = [
                'id' => 10000 + $i, 'referrer_id' => $parent->id, 'username' => "sample$i",
                'name' => "Sample $i", 'password' => $parent->password, 'referral_code' => "CODE$i",
                'status' => $i <= 770 ? 'active' : ($i <= 1960 ? 'inactive' : 'suspended'),
                'is_virtual' => false,
            ];
            if ($i <= 770 || $i > 1967) {
                $products[] = ['user_id' => 10000 + $i] + $template;
            }
        }
        foreach (array_chunk($members, 100) as $chunk) {
            DB::table('users')->insert($chunk);
        }
        foreach (array_chunk($products, 50) as $chunk) {
            DB::table('user_products')->insert($chunk);
        }
        $preview = $this->service->preview($this->owner, $this->source, $targets);
        $this->assertSame([257, 257, 257], array_values($preview['distribution']));
        $this->assertSame(1190, $preview['manual']);
        $this->assertSame(16, $preview['excluded']);
        $this->service->execute($this->owner, $this->source, $targets, $preview['signature']);
        $this->assertSame(1961, User::whereNotNull('team_paused_at')->count());
        $this->assertSame(1190, TeamAssignment::whereNull('admin_id')->count());
        foreach ($targets as $target) {
            $this->assertSame(257, TeamAssignment::where('admin_id', $target)->count());
        }
        $this->assertSame(16, User::where('status', 'suspended')->where('referrer_id', $parent->id)->whereNull('team_paused_at')->count());
        try {
            $this->service->execute($this->owner, $this->source, $targets, $preview['signature']);
            $this->fail('Duplicate transfer');
        } catch (ValidationException) {
            $this->assertDatabaseCount('team_transfers', 1);
            $this->assertDatabaseCount('team_assignments', 1961);
        }
    }

    public function test_invitations_and_second_transfer_keep_original_commission_root_and_pause_start(): void
    {
        $member = $this->member($this->source->managedUser);
        $this->product($member);
        $this->transfer();
        $start = $member->fresh()->team_paused_at;
        $this->assertSame('suspended', $this->source->managedUser->fresh()->status);
        $this->partialMock(OtpService::class)->shouldNotReceive('verify');
        $data = [
            'name' => 'New Member', 'username' => 'newMember', 'phone' => '84912345678',
            'otp_code' => '123456', 'referral_code' => $this->source->managedUser->referral_code,
            'password' => 'password123', 'password_confirmation' => 'password123',
        ];
        $this->postJson('/api/v1/register', $data)->assertUnprocessable()
            ->assertJsonPath('errors.referral_code.0', __('transfer.invite_disabled'));
        $this->from('/register')->post('/register', $data)
            ->assertSessionHasErrors(['referral_code' => __('transfer.invite_disabled')]);
        $referrer = TeamTransferService::registrationReferrer($member->referral_code);
        $new = $this->member($referrer, 'inactive');
        TeamTransferService::inheritAssignment($new, $referrer);
        $this->assertSame($this->first->id, $new->teamAssignment->admin_id);
        $this->assertNull($new->team_paused_at);
        $this->travel(2)->hours();
        $targets = [$this->second->id];
        $preview = $this->service->preview($this->owner, $this->first, $targets);
        $this->service->execute($this->owner, $this->first, $targets, $preview['signature']);
        $this->assertSame($this->source->managed_user_id, $member->fresh()->teamAssignment->original_root_id);
        $this->assertSame($this->second->id, $member->fresh()->teamAssignment->admin_id);
        $this->assertTrue($member->fresh()->team_paused_at->eq($start));
        $this->assertCount(2, TeamAssignment::where('user_id', $member->id)->get());
        $this->assertCount(1, TeamAssignment::where('user_id', $member->id)->where('is_current', true)->get());
    }
}
