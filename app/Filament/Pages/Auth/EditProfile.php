<?php

namespace App\Filament\Pages\Auth;

use Filament\Actions\Action;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Notifications\Notification;

class EditProfile extends BaseEditProfile
{
    protected function getFormActions(): array
    {
        return [...parent::getFormActions(), $this->createMcpTokenAction()];
    }

    // One token per user: creating a new one revokes the old, so a leaked token is one click from dead.
    protected function createMcpTokenAction(): Action
    {
        return Action::make('createMcpToken')
            ->label(__('profile.mcp.create'))
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(__('profile.mcp.confirm'))
            ->action(function (): void {
                $user = auth()->user();
                $user->tokens()->where('name', 'mcp')->delete();

                Notification::make()
                    ->title(__('profile.mcp.created'))
                    ->body(__('profile.mcp.instructions', [
                        'url' => url('/mcp'),
                        'token' => $user->createToken('mcp')->plainTextToken,
                    ]))
                    ->persistent()
                    ->success()
                    ->send();
            });
    }
}
