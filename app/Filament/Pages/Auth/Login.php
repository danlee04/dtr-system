<?php

namespace App\Filament\Pages\Auth;

use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;

/**
 * The sign-in page after HR's reference (2026-12-01): Filament's form, its fields
 * with an icon inside at the front, beside the navy welcome panel
 * (filament.auth.login-aside, added by AdminPanelProvider).
 */
class Login extends BaseLogin
{
    protected function getEmailFormComponent(): Component
    {
        /** @var TextInput $email */
        $email = parent::getEmailFormComponent();

        return $email->prefixIcon(Heroicon::OutlinedEnvelope)->inlinePrefix();
    }

    protected function getPasswordFormComponent(): Component
    {
        /** @var TextInput $password */
        $password = parent::getPasswordFormComponent();

        return $password->prefixIcon(Heroicon::OutlinedLockClosed)->inlinePrefix()->inlineSuffix();
    }
}
