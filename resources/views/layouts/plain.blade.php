{{-- Full-width page without the sidebar or header, for views opened in their own browser tab --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('partials.head')
</head>
<body>
    <main class="p-6">
        {{ $slot }}
    </main>

    <flux:toast />

    @livewireScripts
    @fluxScripts
</body>
</html>
