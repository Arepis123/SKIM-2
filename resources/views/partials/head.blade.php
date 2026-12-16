<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">

<link rel="icon" href="{{ asset('favicon.ico') }}" sizes="32x32">
<link rel="icon" href="{{ asset('favicon.png') }}" type="image/png">
<link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">

<title>{{ isset($title) ? $title.' · ' : '' }}{{ config('app.name') }}</title>

<link rel="preconnect" href="https://fonts.bunny.net">
<link href="https://fonts.bunny.net/css?family=geist:400,500,600,700&display=swap" rel="stylesheet" />

{{-- Text size preference (Settings page), applied before first paint to avoid a jump. Moving to another page (wire:navigate)
     copies that page's <html> attributes over these, which drops it, so it is applied again on the swap, before the paint. --}}
<script>
    window.SkimTextSize = {
        key: 'skim.textSize',
        get() { return localStorage.getItem(this.key) || 'default'; },
        apply(size) {
            if (size === 'small' || size === 'large') document.documentElement.dataset.textSize = size;
            else delete document.documentElement.dataset.textSize;
        },
        set(size) { localStorage.setItem(this.key, size); this.apply(size); },
    };
    window.SkimTextSize.apply(window.SkimTextSize.get());
    document.addEventListener('livewire:navigating', (event) => event.detail.onSwap(() => window.SkimTextSize.apply(window.SkimTextSize.get())));
</script>

@vite(['resources/css/app.css', 'resources/js/app.js'])
@fluxAppearance
