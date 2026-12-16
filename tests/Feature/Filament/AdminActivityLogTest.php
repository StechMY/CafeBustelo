<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\AdminActivityLogs;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\AdminActivityLog;
use App\Models\AdminUser;
use App\Models\Product;
use App\Models\Setting;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PDO;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminActivityLogTest extends TestCase
{
    use RefreshDatabase;

    private AdminUser $admin;

    protected function setUp(): void
    {
        if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('SQLite PDO driver is unavailable.');
        }

        foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:'] as $key => $value) {
            putenv($key.'='.$value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        parent::setUp();
        app()->setLocale('en');
        Http::fake(fn () => Http::response([], 503));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->admin = AdminUser::create(['username' => 'editor', 'password' => 'password', 'status' => 'active']);
        $this->admin->givePermissionTo(Permission::findOrCreate('ViewAny:Product', 'admin'));
        $this->admin->givePermissionTo(Permission::findOrCreate('Update:Product', 'admin'));
        $this->actingAs($this->admin, 'admin');
    }

    private function product(string $price = '199999.00'): Product
    {
        return Product::create([
            'code' => 'Y2', 'name' => 'Y2', 'price' => $price, 'daily_income' => 132143,
            'duration_days' => 28, 'product_type' => 'normal', 'status' => 'active',
        ]);
    }

    public function test_initial_price_is_searchable_even_if_the_product_is_renamed_or_removed(): void
    {
        $this->admin->givePermissionTo(Permission::findOrCreate('Create:Product', 'admin'));
        Livewire::test(CreateProduct::class)->fillForm([
            'name' => 'Y2', 'code' => 'Y2', 'price' => '199999.00', 'daily_income' => '132143', 'duration_days' => 28,
        ])->call('create')->assertHasNoErrors();
        $product = Product::where('code', 'Y2')->sole();
        $product->update(['code' => 'Y3']);
        $product->forceDelete();

        $log = AdminActivityLog::where('subject_label', 'Y2')->sole();
        $this->assertSame('created', $log->event);
        $this->assertSame([null, '199999.00'], $log->differences['price']);
        $this->assertSame(['Y2', 'Y3'], AdminActivityLog::where('event', 'updated')->sole()->differences['code']);
    }

    public function test_big_price_increase_needs_confirmation_and_logs_the_confirmed_values_once(): void
    {
        $product = $this->product();
        $page = Livewire::test(EditProduct::class, ['record' => $product->id])->assertOk()
            ->set('data.price', '1999999')->call('save')->assertHasNoErrors()
            ->assertActionMounted('confirmPriceChange')
            ->assertMountedActionModalSee('199,999.00')->assertMountedActionModalSee('1,999,999.00');
        $this->assertSame('199999.00', $product->fresh()->price);
        $this->assertDatabaseCount('admin_activity_logs', 1);

        $page->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame('1999999.00', $product->fresh()->price);
        $log = AdminActivityLog::where('event', 'updated')->sole();
        $this->assertSame($this->admin->id, $log->admin_id);
        $this->assertSame('editor', $log->admin_username);
        $this->assertSame('127.0.0.1', $log->ip_address);
        $this->assertSame('Product', $log->subject_type);
        $this->assertSame($product->id, $log->subject_id);
        $this->assertSame('Y2', $log->subject_label);
        $this->assertSame(['199999.00', '1999999.00'], $log->differences['price']);
    }

    public function test_cancelled_price_drop_and_stale_confirmations_cannot_write(): void
    {
        $product = $this->product('100.00');
        $page = Livewire::test(EditProduct::class, ['record' => $product->id])
            ->set('data.price', '49.99')->call('save')
            ->assertActionMounted('confirmPriceChange')->call('unmountAction');
        $this->assertSame('100.00', $product->fresh()->price);
        $page->call('save')->assertActionMounted('confirmPriceChange')
            ->set('data.price', '10.00')->callMountedAction();
        $this->assertSame('100.00', $product->fresh()->price);
        $page->call('save')->assertActionMounted('confirmPriceChange');
        $product->update(['price' => '120.00']);
        $page->callMountedAction();
        $this->assertSame('120.00', $product->fresh()->price);
        $this->assertSame(1, AdminActivityLog::where('event', 'updated')->count());
    }

    public function test_exactly_fifty_percent_is_saved_without_a_prompt_in_both_directions(): void
    {
        $product = $this->product('100.00');
        foreach (['150.00', '75.00'] as $price) {
            Livewire::test(EditProduct::class, ['record' => $product->id])
                ->set('data.price', $price)->call('save')->assertHasNoFormErrors()
                ->assertActionNotMounted('confirmPriceChange');
            $this->assertSame($price, $product->fresh()->price);
        }
    }

    public function test_lifecycle_is_recorded_only_for_panel_writes_and_rolls_back_with_them(): void
    {
        $product = $this->product();
        $product->save();
        DB::beginTransaction();
        $product->update(['price' => 500]);
        DB::rollBack();
        $product->refresh()->delete();
        $product->restore();
        $product->forceDelete();
        Filament::setCurrentPanel(null);
        $this->product();
        $this->assertSame(['created', 'deleted', 'restored', 'forceDeleted'],
            AdminActivityLog::orderBy('id')->pluck('event')->all());
    }

    public function test_sensitive_fields_are_not_stored_and_the_log_is_read_only(): void
    {
        $this->admin->update(['password' => 'private-password', 'whatsapp' => '60123456789']);
        Setting::setValue('gateway_secret', 'private-key');
        $product = $this->product();
        $product->update(['meta' => ['token' => 'private-token']]);
        $logs = AdminActivityLog::all();
        $this->assertCount(4, $logs);
        foreach (['private-password', $this->admin->password, '60123456789', 'private-key', 'private-token'] as $secret) {
            $this->assertStringNotContainsString($secret, $logs->toJson());
        }
        $this->assertFalse($logs->first()->delete());
        $this->assertFalse($logs->first()->forceFill(['admin_username' => 'changed'])->save());
    }

    public function test_only_authorized_admins_can_search_the_log_and_super_admin_has_access(): void
    {
        $this->product()->update(['price' => '1999999']);
        $this->get('/admin/admin-activity-logs')->assertForbidden();
        $this->admin->givePermissionTo('View:AdminActivityLog');
        $this->get('/admin/admin-activity-logs')->assertOk();
        Livewire::test(AdminActivityLogs::class)->searchTable('Y2')->filterTable('event', 'updated')
            ->assertCountTableRecords(1)->assertSee('editor')->assertSee('199,999.00')->assertSee('1,999,999.00');
        $this->admin->revokePermissionTo('View:AdminActivityLog');
        $this->admin->assignRole(Role::findOrCreate('super_admin', 'admin'));
        $this->assertTrue(AdminActivityLogs::canAccess());
    }
}
