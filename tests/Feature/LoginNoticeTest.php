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
        $this->withSession(['locale' => 'vi'])->get('/login')->assertOk()
            ->assertSee('notice-ribbon', false)->assertSee('Title Tiếng Việt')
            ->assertSee('<script>example()</script>')->assertDontSee('<script>example()</script>', false)
            ->assertSeeInOrder(['notice-paper', route('contact.index'), 'name="username"'], false);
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
        $this->withSession(['locale' => 'en'])->get('/login')->assertSee('Updated title')->assertDontSee('notice-ribbon', false);
        Livewire::test(Dashboard::class)->mountAction('loginNoticeSettings')
            ->set('mountedActions.0.data.enabled', false)->callMountedAction()->assertHasNoActionErrors();
        auth()->shouldUse('web');
        $this->get('/login')->assertDontSee('Updated title')->assertDontSee('notice-paper', false);
        $this->assertSame('Updated title', Setting::loginNotice()['titles']['en']);
    }

    public function test_only_the_notice_for_the_header_language_is_rendered(): void
    {
        $languages = Setting::LOGIN_NOTICE_LANGUAGES;
        config(['app.supported_locales' => $languages]);
        $notice = ['enabled' => true];
        foreach ($languages as $locale => $label) {
            $notice['titles'][$locale] = "Title $label";
            $notice['bodies'][$locale] = "Message $label\nDetails $label";
        }
        Setting::setValue('login_notice', json_encode($notice, JSON_THROW_ON_ERROR));

        foreach ($languages as $locale => $label) {
            $this->from('/login')->post(route('locale.update'), ['locale' => $locale])->assertRedirect('/login');
            $response = $this->get('/login')->assertOk()->assertDontSee('notice-language', false)
                ->assertSee("Title $label")->assertSee("Message $label")->assertSee("Details $label")
                ->assertSee(__('login_notice.more', [], $locale))->assertSee(__('login_notice.less', [], $locale))
                ->assertSee(__('login_notice.support', [], $locale));
            foreach (array_diff($languages, [$label]) as $other) {
                $response->assertDontSee("Title $other")->assertDontSee("Message $other");
            }
        }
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
