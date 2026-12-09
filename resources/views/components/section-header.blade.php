{{-- Header for a tab or page section: title and description on the left, actions on the right. --}}
@props(['heading', 'description' => null])

<div {{ $attributes->class('section-header') }}>
    <div class="section-header-text">
        <flux:heading size="lg">{{ $heading }}</flux:heading>
        @if ($description || isset($meta))
            <flux:text class="section-header-description">{{ $description }}</flux:text>
        @endif
        @isset($meta)
            <flux:text size="sm" class="section-header-meta">{{ $meta }}</flux:text>
        @endisset
    </div>

    @isset($actions)
        <div class="section-header-actions">{{ $actions }}</div>
    @endisset
</div>
