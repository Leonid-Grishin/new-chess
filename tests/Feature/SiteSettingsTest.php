<?php

namespace Tests\Feature;

use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SiteSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        (require database_path('migrations/2026_11_30_000000_create_site_settings_table.php'))->up();
        $this->withoutVite();
    }

    public function test_admin_can_open_site_settings(): void
    {
        $this->signInAsAdmin();

        $this->get(route('admin.settings.edit'))
            ->assertOk()
            ->assertSee('Настройки сайта')
            ->assertSee('name="phone"', false)
            ->assertSee(SiteSetting::findOrFail(1)->phone);
    }

    public function test_admin_can_update_the_phone(): void
    {
        $this->signInAsAdmin();

        $this->patch(route('admin.settings.update'), ['phone' => '+1 (202) 555-0199'])
            ->assertRedirect(route('admin.settings.edit'))
            ->assertSessionHas('success');

        $settings = SiteSetting::findOrFail(1);
        $this->assertSame('+1 (202) 555-0199', $settings->phone);
        $this->assertSame('+12025550199', $settings->phone_link);
        $this->assertSame(1, SiteSetting::count());

        $this->get(route('admin.settings.edit'))->assertSee('+1 (202) 555-0199');
    }

    public function test_invalid_phones_do_not_replace_the_saved_phone(): void
    {
        $this->signInAsAdmin();
        $originalPhone = SiteSetting::findOrFail(1)->phone;

        foreach (['', '123', '+1 (202) CALL-NOW', '+1234567890123456', '<script>alert(1)</script>', ['1234567']] as $phone) {
            $this->from(route('admin.settings.edit'))
                ->patch(route('admin.settings.update'), ['phone' => $phone])
                ->assertRedirect(route('admin.settings.edit'))
                ->assertSessionHasErrors('phone');

            $this->assertSame($originalPhone, SiteSetting::findOrFail(1)->phone);
        }
    }

    public function test_guests_cannot_read_or_update_settings(): void
    {
        $this->withoutExceptionHandling();

        foreach (['get', 'patch'] as $method) {
            try {
                $this->{$method}('/admin/settings', ['phone' => '+1 (202) 555-0199']);
                $this->fail('A guest must not access site settings.');
            } catch (HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
            }
        }

        $this->assertSame(1, SiteSetting::count());
    }

    public function test_public_layout_uses_the_saved_phone_for_links_javascript_and_structured_data(): void
    {
        DB::table('site_settings')->where('id', 1)->update(['phone' => '+1 (202) 555-0199']);

        Route::get('/site-phone-preview', fn () => view('layouts.chess', [
            'meta' => ['title' => 'Preview', 'description' => 'Preview', 'og-image' => 'images/logo.svg'],
        ]));

        $this->get('/site-phone-preview')
            ->assertOk()
            ->assertSee('href="tel:+12025550199"', false)
            ->assertSee('data-site-phone="+1 (202) 555-0199"', false)
            ->assertSee('data-site-phone-link="+12025550199"', false)
            ->assertSee('"telephone": "+1 (202) 555-0199"', false)
            ->assertDontSee('+7 (902) 202-71-48');
    }

    public function test_migration_copies_the_existing_address_phone(): void
    {
        Schema::create('addresses', function (Blueprint $table) {
            $table->id();
            $table->string('phone')->nullable();
        });
        DB::table('addresses')->insert(['phone' => '+1 (202) 555-0199']);

        $migration = require database_path('migrations/2026_11_30_000000_create_site_settings_table.php');
        $migration->down();
        $migration->up();

        $this->assertSame('+1 (202) 555-0199', SiteSetting::findOrFail(1)->phone);
        $this->assertSame('+1 (202) 555-0199', DB::table('addresses')->value('phone'));
    }

    private function signInAsAdmin(): void
    {
        $user = new User(['name' => 'Test admin']);
        $user->id = 1;

        $this->actingAs($user);
    }
}
