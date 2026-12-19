{{-- The colours the user tagged a record with for themselves (App\Models\Tag), as overlapping dots beside its number, as in the Mac's Finder --}}
@props(['tags' => null])

@if ($tags)
    <span {{ $attributes->class('tag-dots') }} role="img" aria-label="Your tags: {{ \App\Models\Tag::names($tags) }}" title="{{ \App\Models\Tag::names($tags) }}">
        @foreach ($tags as $tag)
            <span class="tag-dot tag-{{ $tag }}"></span>
        @endforeach
    </span>
@endif
