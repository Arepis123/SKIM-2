<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Prototype account switcher: moves between the accounts listed in
 * config('prototype.linked_accounts'), which are assumed already signed in.
 */
class AccountSwitchController extends Controller
{
    public function __invoke(Request $request, User $user)
    {
        $linked = config('prototype.linked_accounts', []);

        abort_unless(
            in_array($user->email, $linked) && in_array($request->user()->email, $linked),
            403,
            'This account is not linked.'
        );

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route($user->homeRoute());
    }
}
