{{--
    The "page not found" screen, on an old television that fills the page beside the menu (resources/js/crt-404.js).
    The pyramid is the link home; clicking the screen shows the next message.

    The picture's own font draws A–Z, 0–9 and simple punctuation, in capitals: messages up to 23 characters,
    the eyebrow up to 24, the pyramid's label up to 18.

    <x-crt-404 :messages="['G1G3 is not ready yet', 'Or head back home']" />
--}}
@props([
    'code' => '404',
    'eyebrow' => 'Page not found',
    'messages' => ['Signal lost', 'This page drifted off', 'Try another channel', 'Or head back home'],
    'homeLabel' => 'Take me home',
    'hint' => 'Click the screen to change the channel',
])

<section
    {{ $attributes->class('crt') }}
    data-crt-404 data-power="on" data-code="{{ $code }}" data-eyebrow="{{ $eyebrow }}" data-home-label="{{ $homeLabel }}" data-messages="{{ json_encode($messages) }}"
    aria-labelledby="crt-title"
>
    <h1 id="crt-title" class="sr-only">Error {{ $code }}: {{ $eyebrow }}</h1>
    <p class="crt-status sr-only" aria-live="polite">{{ $messages[0] }}</p>

    <div class="crt-picture">
        <div class="crt-fit">
            <canvas class="crt-dots" aria-hidden="true"></canvas>
            <canvas class="crt-bloom" aria-hidden="true"></canvas>
            <a href="{{ route('home') }}" wire:navigate class="crt-link"><span class="sr-only">{{ $homeLabel }}</span></a>
        </div>
    </div>

    {{-- The dot left when the screen is switched off, then the glass over the picture --}}
    <div class="crt-afterglow" aria-hidden="true"></div>
    <div class="crt-glass" aria-hidden="true"></div>

    <div class="crt-controls">
        <span class="crt-hint">{{ $hint }}</span>
        <span class="crt-led" aria-hidden="true"></span>
        <button type="button" class="crt-power" aria-label="Turn the screen off">
            <flux:icon.power variant="micro" />
        </button>
    </div>
</section>
