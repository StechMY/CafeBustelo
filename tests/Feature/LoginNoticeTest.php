<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Http\Middleware\HumanOnly;
use App\Models\AdminUser;
use App\Models\Setting;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LoginNoticeTest extends TestCase
{
    use RefreshDatabase;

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
    }

    private function signIn(string $role): void
    {
        $admin = AdminUser::create(['username' => 'editor', 'status' => 'active', 'password' => 'password']);
        $admin->assignRole(Role::findOrCreate($role, 'admin'));
        $this->actingAs($admin, 'admin');
    }

    public function test_super_admin_can_save_edit_and_disable_the_four_languages_without_losing_text(): void
    {
        $this->get('/login')->assertOk()->assertDontSee('notice-paper', false);
        $this->signIn('super_admin');
        $data = ['enabled' => true, 'memorial' => true];
        foreach (Setting::LOGIN_NOTICE_LANGUAGES as $locale => $label) {
            $data['titles'][$locale] = 'Title '.$label;
            $data['bodies'][$locale] = "Message $label\n<script>example()</script>";
        }
        Livewire::test(Dashboard::class)->callAction('loginNoticeSettings', $data)->assertHasNoActionErrors();
        $this->assertTrue(Setting::loginNotice()['enabled']);

        config(['app.supported_locales' => ['en' => [], 'vi' => []]]);
        auth()->shouldUse('web');
        $response = $this->withSession(['locale' => 'vi'])->get('/login')->assertOk()
            ->assertSee('notice-ribbon', false)->assertSee("language: 'vi'", false)
            ->assertSee('<script>example()</script>')->assertDontSee('<script>example()</script>', false)
            ->assertSeeInOrder(['notice-paper', route('contact.index'), 'name="username"'], false);
        foreach (Setting::LOGIN_NOTICE_LANGUAGES as $locale => $label) {
            $response->assertSee("Title $label")->assertSee("Message $label")->assertSee(__('login_notice.support', [], $locale));
        }
        $this->withSession(['team_notice' => [
            'contact_url' => 'https://wa.me/60123456789?text=UID%20123',
            'whatsapp' => '60123456789',
        ]])->get('/login')->assertOk()->assertSee('notice-paper', false)
            ->assertSee('WhatsApp +60123456789')->assertSee('https://wa.me/60123456789?text=UID%20123');
        $this->get('/register')->assertOk()->assertDontSee('notice-paper', false);

        $data['titles']['en'] = 'Updated title';
        $data['memorial'] = false;
        Livewire::test(Dashboard::class)->callAction('loginNoticeSettings', $data)->assertHasNoActionErrors();
        auth()->shouldUse('web');
        $this->get('/login')->assertSee('Updated title')->assertDontSee('notice-ribbon', false);
        Livewire::test(Dashboard::class)->mountAction('loginNoticeSettings')
            ->set('mountedActions.0.data.enabled', false)->callMountedAction()->assertHasNoActionErrors();
        auth()->shouldUse('web');
        $this->get('/login')->assertDontSee('Updated title')->assertDontSee('notice-paper', false);
        $this->assertSame('Updated title', Setting::loginNotice()['titles']['en']);
    }

    public function test_incomplete_draft_cannot_be_published(): void
    {
        $this->signIn('super_admin');
        Livewire::test(Dashboard::class)->callAction('loginNoticeSettings', ['enabled' => false, 'titles' => ['en' => 'Draft']])
            ->assertHasNoActionErrors();
        Livewire::test(Dashboard::class)->callAction('loginNoticeSettings', ['enabled' => true])
            ->assertHasActionErrors(['titles.vi' => 'required', 'bodies.zh_CN' => 'required']);
        $this->assertFalse(Setting::loginNotice()['enabled']);
        $this->assertSame('Draft', Setting::loginNotice()['titles']['en']);
    }

    public function test_support_cannot_publish_login_notices(): void
    {
        $this->signIn('Support');
        Livewire::test(Dashboard::class)->assertActionHidden('loginNoticeSettings');
    }
}
