<?php

namespace App\Livewire\Concerns;

use App\Models\User;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Throwable;

/**
 * "Sign out everywhere", on Super Admin > Users and a user's page: for a lost phone or laptop, or a password someone else
 * may know (User::signOutEverywhere). Super Admin never sign themselves out here. The modal is
 * livewire.users.partials.sign-out-modal.
 */
trait SignsUsersOut
{
    /** The user asked about. */
    public ?int $signingOutId = null;

    /** Also make them set a new password: theirs stops working, and they are emailed a link. */
    public bool $newPassword = false;

    public function confirmSignOut(int $id): void
    {
        $this->signingOutId = $this->userToSignOut($id)->id;
        $this->newPassword = false;
        unset($this->signingOut);

        Flux::modal('sign-out-user')->show();
    }

    #[Computed]
    public function signingOut(): ?User
    {
        return $this->signingOutId ? User::find($this->signingOutId) : null;
    }

    public function signOutEverywhere(): void
    {
        $user = $this->userToSignOut((int) $this->signingOutId);

        try {
            $user->signOutEverywhere(auth()->user(), $this->newPassword);
            Flux::toast(variant: 'success', text: $this->newPassword
                ? "{$user->name} is signed out everywhere, and has been emailed a link to set a new password."
                : "{$user->name} is signed out everywhere: they'll be asked to sign in again.");
        } catch (Throwable $e) {
            report($e);
            Flux::toast(variant: 'warning', text: "{$user->name} is signed out everywhere, but the email couldn't be sent: check SKIM's mail settings, then use \"Email a link to set a new password\".");
        }

        Flux::modal('sign-out-user')->close();
        $this->reset('signingOutId', 'newPassword');
        unset($this->signingOut);
    }

    /** Another user, active and with a password set: one who has never signed in has nothing to end. */
    private function userToSignOut(int $id): User
    {
        $user = User::findOrFail($id);

        abort_if($user->is(auth()->user()), 403, "You can't sign yourself out everywhere.");
        abort_if($user->isDeactivated() || $user->isInvited(), 400);

        return $user;
    }
}
