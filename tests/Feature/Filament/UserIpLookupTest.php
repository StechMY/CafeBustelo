<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\UserIpLookup;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\AdminUser;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserIpLookupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:'] as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_summary_and_linked_list_count_only_distinct_visible_accounts(): void
    {
        $ip = '192.0.2.1';
        $root = $this->user('leader');
        $a = $this->user('first', $root, $ip);
        $b = $this->user('second', $root);
        $near = $this->user('nearby', $root, $ip.'0');
        $outside = $this->user('outside', null, $ip);
        $a->update(['last_login_ip' => $ip]);
        foreach ([$a, $b, $b] as $user) {
            $user->loginLogs()->create(['ip_address' => $ip, 'login_at' => now()]);
        }
        $b->loginLogs()->create(['ip_address' => '2001:db8::b', 'login_at' => now()]);
        $outside->loginLogs()->create(['ip_address' => '2001:db8::c', 'login_at' => now()]);

        $admin = AdminUser::create(['username' => 'ip-support', 'password' => 'secret',
            'managed_user_id' => $root->id, 'status' => 'active']);
        $admin->assignRole(Role::findOrCreate('Support', 'admin'));
        $this->actingAs($admin, 'admin')->get(UserIpLookup::getUrl())->assertForbidden();
        $admin->givePermissionTo(Permission::findOrCreate('ViewAny:User', 'admin'));
        $lookup = Livewire::test(UserIpLookup::class)->searchTable($ip);
        $rows = $lookup->instance()->getTableRecords();
        $this->assertCount(1, $rows->items());
        $this->assertEquals(2, $rows->items()[0]['account_count']);

        $list = Livewire::withQueryParams(['filters' => ['ip_address' => ['ip' => $ip]]])
            ->test(ListUsers::class)->assertCanSeeTableRecords([$a, $b])
            ->assertCanNotSeeTableRecords([$near, $root, $outside])
            ->mountAction(TestAction::make('showUserIps')->table($b))
            ->assertActionMounted(TestAction::make('showUserIps')->table($b));
        $modal = $list->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('2001:db8::b', $modal);
        $this->assertStringNotContainsString('2001:db8::c', $modal);
    }

    private function user(string $name, ?User $parent = null, ?string $ip = null): User
    {
        return User::create(['username' => $name, 'name' => $name, 'password' => 'secret',
            'status' => 'active', 'referrer_id' => $parent?->id, 'registered_ip' => $ip]);
    }
}
