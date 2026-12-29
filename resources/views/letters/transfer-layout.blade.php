{{--
    The frame shared by a local transfer's letters to the receiving contractor (letters/transfer-*.blade.php), print-ready
    (A4): the screen-only toolbar, and room at the top for the letterhead of the paper CLAB prints them on. They say what
    legacy's official letters say, in UK English.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    @include('partials.head', ['title' => $letter['label'].' '.$transfer->reference_no])
</head>
<body class="letter-body">
    {{-- Screen-only toolbar --}}
    <div class="letter-toolbar">
        <flux:text>{{ $letter['label'] }} for local transfer {{ $transfer->reference_no }}</flux:text>
        <div class="letter-toolbar-actions">
            <flux:button size="sm" variant="filled" x-data x-on:click="window.close()">Close</flux:button>
            <flux:button size="sm" variant="primary" x-data x-on:click="window.print()">Print</flux:button>
        </div>
    </div>

    <article class="letter transfer-letter is-one-page @yield('fit')">
        {{-- Its words are on screen only: blank on paper --}}
        <div class="letterhead-space"><span>Left blank for CLAB's letterhead paper</span></div>

        @yield('body')
    </article>

    @fluxScripts
    <script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script>
</body>
</html>
