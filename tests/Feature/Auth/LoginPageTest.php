<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_the_sign_in_form_offers_nothing_the_app_does_not_have(): void
    {
        // One login, email and password (no sign up, no other accounts, no password reset by email).
        $this->get('/login')
            ->assertDontSee(['Sign up', 'Forgot password', 'Google', 'GitHub', 'Facebook']);
    }
}
