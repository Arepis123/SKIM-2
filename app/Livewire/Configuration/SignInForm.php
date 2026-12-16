<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\Setting;
use Flux\Flux;
use Livewire\Component;

/**
 * Configuration > Sign-in page > Sign-in form: how the form's side of the sign-in page looks. For now, whether the
 * flowing backdrop (resources/js/shader-art.js) moves behind it, or the form sits on a plain background.
 */
class SignInForm extends Component
{
    use SuperAdminOnly;

    public bool $backdrop = true;

    public function mount(): void
    {
        $this->backdrop = (bool) Setting::valueOf(Setting::SIGN_IN_BACKDROP);
    }

    public function updatedBackdrop(): void
    {
        Setting::put(Setting::SIGN_IN_BACKDROP, $this->backdrop);

        Flux::toast(variant: 'success', text: $this->backdrop ? 'The flowing backdrop is on.' : 'The flowing backdrop is off: a plain background.');
    }

    public function render()
    {
        return view('livewire.configuration.sign-in-form');
    }
}
