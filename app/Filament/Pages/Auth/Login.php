<?php

namespace App\Filament\Pages\Auth;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Cookie;

/**
 * The sign-in page after HR's reference (2026-12-01): Filament's form, its fields
 * with an icon inside at the front, beside the navy welcome panel
 * (filament.auth.login-aside, added by AdminPanelProvider).
 *
 * Remember me also keeps the email in this browser (HR, 2026-12-01), so the form
 * has it, with Remember me ticked, after signing out; never the password. Signing in
 * without Remember me forgets it, so a shared PC keeps no one's email by default.
 */
class Login extends BaseLogin
{
    /** The browser's cookie for the email; encrypted, like every cookie of the app. */
    public const string EMAIL_COOKIE = 'dtr_sign_in_email';

    public function mount(): void
    {
        parent::mount();

        $email = $this->rememberedEmail();

        if ($email !== null) {
            $this->form->fill(['email' => $email, 'remember' => true]);
        }
    }

    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();

        if ($response !== null) {
            Cookie::queue(($this->data['remember'] ?? false)
                ? Cookie::forever(self::EMAIL_COOKIE, (string) $this->data['email'])
                : Cookie::forget(self::EMAIL_COOKIE));
        }

        return $response;
    }

    protected function getEmailFormComponent(): Component
    {
        /** @var TextInput $email */
        $email = parent::getEmailFormComponent();

        return $email->prefixIcon(Heroicon::OutlinedEnvelope)->inlinePrefix()
            ->autofocus(fn (): bool => $this->rememberedEmail() === null);
    }

    protected function getPasswordFormComponent(): Component
    {
        /** @var TextInput $password */
        $password = parent::getPasswordFormComponent();

        // With the email already there, the cursor starts in the password.
        return $password->prefixIcon(Heroicon::OutlinedLockClosed)->inlinePrefix()->inlineSuffix()
            ->autofocus(fn (): bool => $this->rememberedEmail() !== null);
    }

    /** The email Remember me kept, if it still reads as one. */
    private function rememberedEmail(): ?string
    {
        $email = request()->cookie(self::EMAIL_COOKIE);

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }
}
