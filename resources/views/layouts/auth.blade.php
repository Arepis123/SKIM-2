<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('partials.head')
</head>
<body>
    <div class="auth-shell" data-shader-art data-speed="1" data-intensity="0.7" data-scale="1">
        <div class="auth-panel">
            {{ $slot }}
        </div>
    </div>

    @livewireScripts
    @fluxScripts
</body>
</html>
