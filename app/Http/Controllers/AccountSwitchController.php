<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\SignedInAccounts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The header's account switcher: to the other account signed in on this browser, or on test copies to a demo account
 * (SignedInAccounts). Each switch is logged as the account switched from.
 */
class AccountSwitchController extends Controller
{
    public function __invoke(Request $request, User $user): RedirectResponse
    {
        // Switched to already, in another tab
        if (! $user->is($request->user())) {
            $user->is(SignedInAccounts::other()) ? SignedInAccounts::switch() : SignedInAccounts::becomeDemo($user);
        }

        return redirect()->route($user->homeRoute());
    }
}
