<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\AdminUser;
use App\Models\Product;
use Filament\Facades\Filament;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PDO;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ListProductsTest extends TestCase
{
    use RefreshDatabase;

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

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = AdminUser::create(['username' => 'catalogue', 'password' => 'password', 'status' => 'active']);
        $admin->givePermissionTo(Permission::findOrCreate('ViewAny:Product', 'admin'));
        $this->actingAs($admin, 'admin');
    }

    public function test_listing_and_sorting_use_public_images_without_checking_remote_files(): void
    {
        $disk = $this->createMock(FilesystemAdapter::class);
        $disk->expects($this->never())->method('exists');
        $disk->method('url')->willReturnCallback(fn ($path) => "https://cdn.example.com/{$path}");
        Storage::set('do_spaces', $disk);

        $this->product('Y1', 100, ['image_path' => 'products/y1.webp']);
        $this->product('LP1', 200, ['product_type' => Product::TYPE_LIMITED_SPECIAL]);
        $this->product('Y2', 300);

        Livewire::test(ListProducts::class)
            ->assertSeeHtml('https://cdn.example.com/products/y1.webp')
            ->assertSeeHtml(asset('images/lucky-spin/LP1.webp'))
            ->sortTable('price', 'desc')
            ->assertSeeHtml('https://cdn.example.com/products/y1.webp');
    }

    public function test_natural_name_order_applies_before_pagination_and_can_be_overridden(): void
    {
        $names = ['LP1', 'LP2', 'LP10', 'MC-1', 'PS-2', 'PS-10', 'Y1'];
        $descending = [];
        foreach (array_reverse($names) as $index => $name) {
            $descending[] = $this->product($name, $index + 1, ['code' => 'ITEM-'.$index]);
        }
        $ascending = array_reverse($descending);

        Livewire::test(ListProducts::class)
            ->set('tableRecordsPerPage', 5)
            ->assertCanSeeTableRecords(array_slice($ascending, 0, 5), inOrder: true)
            ->call('gotoPage', 2)
            ->assertCanSeeTableRecords(array_slice($ascending, 5), inOrder: true)
            ->sortTable('name', 'desc')
            ->assertCanSeeTableRecords(array_slice($descending, 0, 5), inOrder: true)
            ->sortTable('name', 'asc')
            ->assertCanSeeTableRecords(array_slice($ascending, 0, 5), inOrder: true)
            ->sortTable('price', 'asc')
            ->assertCanSeeTableRecords(array_slice($descending, 0, 5), inOrder: true)
            ->sortTable('name', 'asc')
            ->searchTable('LP')
            ->assertCanSeeTableRecords(array_slice($ascending, 0, 3), inOrder: true);
    }

    private function product(string $name, int $price, array $attributes = []): Product
    {
        return Product::create($attributes + [
            'name' => $name, 'code' => $name, 'price' => $price, 'daily_income' => 1, 'duration_days' => 10,
        ]);
    }
}
