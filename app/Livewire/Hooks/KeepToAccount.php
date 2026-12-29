<?php

namespace App\Livewire\Hooks;

use Livewire\ComponentHook;

/**
 * Keeps each page to the account it was opened as. Two accounts can be signed in on one browser (SignedInAccounts), and
 * every tab shares the one in use: a tab still showing the CEO's page would otherwise act as whoever was switched to
 * since. Its next action is refused as "This page has expired", which offers to load it again as the account in use.
 */
class KeepToAccount extends ComponentHook
{
    /** @param  array<string, mixed>  $memo  signed with the page, so it can't be changed in the browser */
    public function hydrate($memo)
    {
        abort_if(auth()->check() && array_key_exists('account', $memo) && $memo['account'] !== auth()->id(), 419);
    }

    public function dehydrate($context)
    {
        $context->addMemo('account', auth()->id());
    }
}
