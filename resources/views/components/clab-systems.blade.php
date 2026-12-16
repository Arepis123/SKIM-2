{{-- Beside the sign-in form (layouts.auth): CLAB's systems, one slide each (App\Support\ClabSystems, kept in Configuration), introduced to staff.
     Each slide shows the system's sign-in page over a blurred copy of it; SKIM's shows its Home boxes. The slides move on
     every 7 seconds, not while the pointer or focus is on them, nor when the person asked for less motion; a dot for each
     system goes straight to it. A slide's pictures load when it is next, so the page opens with two. Hidden on narrow
     screens. --}}
@php
    $systems = \App\Support\ClabSystems::all();
    $count = count($systems);
@endphp

@if ($count)
<section
    class="systems"
    aria-roledescription="carousel"
    aria-label="CLAB systems"
    x-data="{
        count: {{ $count }},
        current: 0,
        loaded: [0, 1],
        playing: ! window.matchMedia('(prefers-reduced-motion: reduce)').matches,
        held: false,
        timer: null,
        init() { this.schedule() },
        destroy() { clearTimeout(this.timer) },
        schedule() {
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.playing && ! this.held && ! document.hidden ? this.go(this.current + 1) : this.schedule(), 7000);
        },
        go(index) {
            this.current = (index + this.count) % this.count;
            [this.current, (this.current + 1) % this.count].forEach((n) => this.loaded.includes(n) || this.loaded.push(n));
            this.schedule();
        },
    }"
    x-on:mouseenter="held = true"
    x-on:mouseleave="held = false"
    x-on:focusin="held = true"
    x-on:focusout="held = $el.contains($event.relatedTarget)"
    x-on:keydown.left="go(current - 1)"
    x-on:keydown.right="go(current + 1)"
>
    <div class="systems-brand">
        <span class="systems-brand-icon"><img src="{{ asset('images/clab-icon.png') }}" alt=""></span>
        CLAB systems
    </div>

    <div class="systems-slides" x-bind:aria-live="playing ? 'off' : 'polite'">
        @foreach ($systems as $i => $system)
            <div
                class="systems-slide @if ($i === 0) is-current @endif"
                role="group"
                aria-roledescription="slide"
                aria-label="{{ $system['number'] }} of {{ $count }}: {{ $system['name'] }}"
                x-bind:class="{ 'is-current': current === {{ $i }} }"
                x-bind:aria-hidden="(current !== {{ $i }}).toString()"
            >
                @if ($system['is_skim'])
                    {{-- SKIM: this system, as its Home boxes show it --}}
                    <div class="systems-backdrop systems-backdrop-skim" aria-hidden="true"></div>

                    <figure class="systems-shot">
                        <div class="systems-shot-bar" aria-hidden="true"><span></span><span></span><span></span></div>
                        <div class="skim-preview" role="img" aria-label="SKIM's Home: a box for each module">
                            <div class="skim-preview-header">
                                <img src="{{ asset('images/clab-icon.png') }}" alt="">
                                Sistem SKIM
                            </div>
                            <div class="skim-preview-grid">
                                @foreach (\App\Support\ClabSystems::skimBoxes() as $box)
                                    <div
                                        class="skim-preview-box" data-size="{{ $box['size'] }}"
                                        @if ($box['photo']) style="--box-photo: url('{{ $box['photo']['url'] }}'); --box-focus: {{ $box['photo']['focus'] }}" @endif
                                    >
                                        <flux:icon :icon="$box['icon']" class="skim-preview-icon" />
                                        <span>{{ $box['label'] }}</span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </figure>
                @elseif ($system['image'])
                    <img
                        class="systems-backdrop" alt="" aria-hidden="true"
                        @if ($i < 2) src="{{ $system['image'] }}" @else x-bind:src="loaded.includes({{ $i }}) ? @js($system['image']) : null" @endif
                    >

                    <figure class="systems-shot">
                        <div class="systems-shot-bar" aria-hidden="true"><span></span><span></span><span></span></div>
                        <img
                            alt="{{ $system['name'] }} sign-in page" decoding="async"
                            @if ($i < 2) src="{{ $system['image'] }}" @else x-bind:src="loaded.includes({{ $i }}) ? @js($system['image']) : null" @endif
                        >
                    </figure>
                @else
                    <div class="systems-backdrop systems-backdrop-skim" aria-hidden="true"></div>
                @endif

                <div class="systems-caption">
                    <p class="systems-number">System {{ $system['number'] }} of {{ $count }}</p>
                    <h2 class="systems-name">{{ $system['name'] }}</h2>
                    <p class="systems-description">{{ $system['description'] }}</p>
                    @if ($system['url'])
                        <a href="{{ $system['url'] }}" target="_blank" rel="noopener" class="systems-open">
                            Go to {{ $system['name'] }}
                            <flux:icon.arrow-up-right variant="micro" />
                            <span class="sr-only">(opens in a new tab)</span>
                        </a>
                    @endif
                </div>
            </div>
        @endforeach
    </div>

    <div class="systems-footer">
        <p>&copy; {{ now()->year }} CLAB. All rights reserved.</p>

        <div class="systems-dots">
            @foreach ($systems as $i => $system)
                <button
                    type="button" class="systems-dot @if ($i === 0) is-current @endif"
                    aria-label="Show {{ $system['name'] }}"
                    x-bind:class="{ 'is-current': current === {{ $i }} }"
                    x-bind:aria-current="current === {{ $i }} ? 'true' : null"
                    x-on:click="go({{ $i }})"
                ></button>
            @endforeach
        </div>
    </div>
</section>
@endif
