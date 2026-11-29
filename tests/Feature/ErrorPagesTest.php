<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->group(function (): void {
            Route::get('/_test/errors/403', function (): void {
                abort(403);
            });

            Route::get('/_test/errors/404', function (): void {
                abort(404);
            });

            Route::get('/_test/errors/500', function (): void {
                throw new RuntimeException('Expected test server error.');
            });
        });
    }

    public function test_unmatched_error_page_defaults_to_english_without_session_locale(): void
    {
        $this->get('/_test/errors/missing')
            ->assertNotFound()
            ->assertSee('We could not find that page')
            ->assertSee('assets/brand/errors/404-not-found-cutout.png', false)
            ->assertDontSee('Ми не знайшли цю сторінку');
    }

    public function test_error_pages_use_session_locale_when_available(): void
    {
        $this->withSession(['locale' => 'uk'])
            ->get('/_test/errors/403')
            ->assertForbidden()
            ->assertSee('Цей розділ захищено')
            ->assertSee('assets/brand/errors/403-forbidden-cutout.png', false)
            ->assertSee('На головну');

        $this->withSession(['locale' => 'uk'])
            ->get('/_test/errors/404')
            ->assertNotFound()
            ->assertSee('Ми не знайшли цю сторінку')
            ->assertSee('assets/brand/errors/404-not-found-cutout.png', false)
            ->assertSee('На головну');
    }

    public function test_stream_access_error_explains_ticket_reconnection_without_a_login_link(): void
    {
        $this->withHeader('Accept-Language', 'uk-UA,uk;q=0.9,en;q=0.8')
            ->get('/festival-stream/watch/unavailable')
            ->assertForbidden()
            ->assertSee('Не вдалося відкрити трансляцію')
            ->assertSee('Дивитися трансляцію')
            ->assertSee('Вхід в акаунт і запрошення не потрібні')
            ->assertDontSee('попросіть власницю студії')
            ->assertDontSee('href="'.route('login').'"', false)
            ->assertDontSee('href="'.route('login.en').'"', false);
    }

    public function test_stream_bootstrap_error_respects_english_session_locale_and_links_to_main_site(): void
    {
        config(['app.url' => 'https://ladna.test']);
        $this->withSession(['locale' => 'en'])
            ->get('https://stream.ladna.test/festival-stream/bootstrap?token=expired')
            ->assertForbidden()
            ->assertSee('We could not open the live stream')
            ->assertSee('paid order')
            ->assertSee('href="https://ladna.test/en"', false)
            ->assertDontSee('ask the studio owner')
            ->assertDontSee('href="https://stream.ladna.test/login', false);
    }

    public function test_server_error_page_renders_branding_when_debug_is_disabled(): void
    {
        config(['app.debug' => false]);

        $this->withSession(['locale' => 'en'])
            ->get('/_test/errors/500')
            ->assertStatus(500)
            ->assertSee('Something needs a quick repair')
            ->assertSee('assets/brand/errors/500-server-error-cutout.png', false)
            ->assertSee('Back to home');
    }
}
