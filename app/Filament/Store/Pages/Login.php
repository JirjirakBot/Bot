<?php

namespace App\Filament\Store\Pages;

use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * The shop console's login: a username, not an email address.
 *
 * Filament's own login page asks for an email, validates the input as one, and looks the account up
 * by `email`. A shop admin has no email here on purpose — they are identified by Telegram, and their
 * credentials are minted in the chat — so the stock page would reject the username they were handed
 * and then query a column this table does not have.
 *
 * Three overrides and nothing else. The rate limiting, the timing-attack box, the session
 * regeneration and the two-factor hooks are all Filament's; only the field, the credential key and
 * where a failure message lands are ours.
 */
class Login extends BaseLogin
{
    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('username')
            ->label('نام کاربری')
            ->placeholder('همان نام کاربری که ربات به شما داد')
            ->required()
            ->autocomplete('username')
            ->autofocus();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        return [
            'username' => $data['username'],
            'password' => $data['password'],
        ];
    }

    /**
     * A wrong password has to say so under the field the person typed in.
     *
     * The parent attaches the failure to `data.email`, which is not on this form any more — so the
     * message would be raised against a component that does not exist and the page would come back
     * looking as though nothing had happened at all.
     */
    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages([
            'data.username' => __('filament-panels::auth/pages/login.messages.failed'),
        ]);
    }
}
