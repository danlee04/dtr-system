<?php

namespace Tests\Feature\Auth;

use App\Filament\Pages\Auth\Login;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cookie;
use Livewire\Livewire;
use Tests\TestCase;

class LoginPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sign_in_form_sits_beside_the_welcome_panel(): void
    {
        // HR's reference (2026-12-01): the form on the left, a navy panel with the seal on the right.
        $this->get('/login')
            ->assertOk()
            ->assertSeeInOrder(['Sign in', 'Email address', 'Password', 'Remember me', 'Welcome to DTR System', 'Your DTR and leave, in one place'])
            ->assertSeeHtml('class="dtr-login-aside"');
    }

    public function test_remember_me_keeps_the_browser_signed_in_after_the_session_ends(): void
    {
        $user = User::factory()->create(['email' => 'ana@dtrc.test', 'password' => 'secret-pass-1', 'remember_token' => null]);

        Livewire::test(Login::class)
            ->fillForm(['email' => 'ana@dtrc.test', 'password' => 'secret-pass-1', 'remember' => true])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $token = $user->fresh()->getRememberToken();
        $this->assertNotEmpty($token);

        // A browser back after its 2-hour session ran out, with only the remember-me cookie.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $recaller = auth()->guard('web')->getRecallerName();

        $this->withCookie($recaller, $user->id.'|'.$token.'|'.$user->getAuthPassword())
            ->get('/')
            ->assertOk();

        $this->assertAuthenticatedAs($user);
        $this->assertTrue(auth()->viaRemember());
    }

    public function test_without_remember_me_no_token_is_kept(): void
    {
        $user = User::factory()->create(['email' => 'ana@dtrc.test', 'password' => 'secret-pass-1', 'remember_token' => null]);

        Livewire::test(Login::class)
            ->fillForm(['email' => 'ana@dtrc.test', 'password' => 'secret-pass-1'])
            ->call('authenticate');

        $this->assertAuthenticatedAs($user);
        $this->assertEmpty($user->fresh()->getRememberToken());
    }

    public function test_remember_me_also_keeps_the_email_for_the_next_sign_in(): void
    {
        // Back on the sign-in page after signing out, the email is there and Remember me ticked (HR, 2026-12-01).
        User::factory()->create(['email' => 'ana@dtrc.test', 'password' => 'secret-pass-1']);

        Livewire::test(Login::class)
            ->fillForm(['email' => 'ana@dtrc.test', 'password' => 'secret-pass-1', 'remember' => true])
            ->call('authenticate');

        $this->assertSame('ana@dtrc.test', Cookie::queued(Login::EMAIL_COOKIE)?->getValue());

        auth()->logout();

        Livewire::withCookie(Login::EMAIL_COOKIE, 'ana@dtrc.test')
            ->test(Login::class)
            ->assertSchemaStateSet(['email' => 'ana@dtrc.test', 'password' => null, 'remember' => true], 'form');
    }

    public function test_signing_in_without_remember_me_forgets_the_email(): void
    {
        User::factory()->create(['email' => 'ana@dtrc.test', 'password' => 'secret-pass-1']);

        Livewire::withCookie(Login::EMAIL_COOKIE, 'ana@dtrc.test')
            ->test(Login::class)
            ->fillForm(['email' => 'ana@dtrc.test', 'password' => 'secret-pass-1', 'remember' => false])
            ->call('authenticate');

        $this->assertTrue(Cookie::queued(Login::EMAIL_COOKIE)->isCleared());
    }

    public function test_signed_in_pages_sign_out_after_thirty_idle_minutes_with_a_warning(): void
    {
        // Everyone, Remember me or not, after a minute's warning (HR, 2026-12-02).
        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertSeeHtml('id="dtr-idle"')
            ->assertSee(['Stay signed in', 'const idleMs = 30 * 60 * 1000;', 'const warnMs = 60 * 1000;'])
            ->assertSee(filament()->getLogoutUrl(), false);
    }

    public function test_the_sign_in_page_starts_the_idle_clock_afresh(): void
    {
        // The last activity of a past session must not sign the next one out at once.
        $this->get('/login')
            ->assertDontSeeHtml('id="dtr-idle"')
            ->assertSee("localStorage.removeItem('dtr-last-activity')", false);
    }

    public function test_the_sign_in_page_says_why_after_an_idle_sign_out(): void
    {
        Livewire::withQueryParams(['idle' => 1])
            ->test(Login::class)
            ->assertNotified('Signed out after 30 minutes without activity');
    }

    public function test_the_sign_in_form_offers_nothing_the_app_does_not_have(): void
    {
        // One login, email and password (no sign up, no other accounts, no password reset by email).
        $this->get('/login')
            ->assertDontSee(['Sign up', 'Forgot password', 'Google', 'GitHub', 'Facebook']);
    }
}
