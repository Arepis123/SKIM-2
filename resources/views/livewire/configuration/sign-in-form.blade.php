{{-- Configuration > Sign-in page > Sign-in form: the form's side of the sign-in page --}}
<div class="config-section">
    <div>
        <flux:heading size="lg">Sign-in form</flux:heading>
        <flux:text>The side of the sign-in page where staff sign in. A change shows the next time the page opens.</flux:text>
    </div>

    <flux:card>
        <flux:switch
            wire:model.live="backdrop"
            label="Flowing backdrop"
            description="A slow teal pattern moves behind the form. Off, the form sits on plain white (near black in dark mode). It always holds still for staff whose computer asks for less motion."
        />
    </flux:card>
</div>
