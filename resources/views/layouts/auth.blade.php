<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('partials.head')
</head>
<body>
    {{-- As CLAB's other systems sign in (e-Tuntutan): its systems on the left, the form on the right, over the flowing
         backdrop unless Super Admin turned it off (Configuration > Sign-in page > Sign-in form) --}}
    <div class="auth-split">
        <x-clab-systems />

        <main class="auth-side" @if (\App\Models\Setting::valueOf(\App\Models\Setting::SIGN_IN_BACKDROP)) data-shader-art data-speed="1" data-intensity="0.7" data-scale="1" @endif>
            <div class="auth-panel">
                {{ $slot }}
            </div>
        </main>
    </div>

    @livewireScripts
    @fluxScripts
</body>
</html>
