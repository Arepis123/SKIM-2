{{-- An approval request's chain (ApprovalRequest::chain): whoever asked, each step's person and the CEO, joined by
     arrows. Waiting is amber, still to come (or never reached) grey, rejected or returned red; when each acted, and what
     they noted, on hover. A third line marks a decision made for the step's approver, or by someone who also sent it or
     did another step. --}}
@props(['request'])

@php
    $suffix = ['waiting' => ' · waiting', 'upcoming' => ' · not yet', 'returned' => ' · returned', 'rejected' => ' · rejected', 'withdrawn' => ' · withdrawn', 'taken_back' => ' · taken back'];
@endphp

<ol class="chain-links">
    @foreach ($request->chain() as $link)
        @php $mark = $link['mark'] ?? null; @endphp
        @php $when = implode(' · ', array_filter([$link['at']?->format($link['at']->isStartOfDay() ? 'd M Y' : 'd M Y, g:i a'), $link['note']])); @endphp
        <li class="chain-link is-{{ $link['state'] }}" wire:key="chain-{{ $request->id }}-{{ $loop->index }}">
            @unless ($loop->first)
                <flux:icon name="arrow-right" variant="micro" class="chain-arrow" />
            @endunless
            @if ($when)
                <flux:tooltip :content="$when">
                    <div class="chain-person" tabindex="0">
                        <span class="chain-name">{{ $link['name'] }}</span>
                        <span class="chain-role">{{ $link['role'] }}{{ $suffix[$link['state']] ?? '' }}</span>
                        @if ($mark)
                            <span class="chain-mark">{{ $mark }}</span>
                        @endif
                    </div>
                </flux:tooltip>
            @else
                <div class="chain-person">
                    <span class="chain-name">{{ $link['name'] }}</span>
                    <span class="chain-role">{{ $link['role'] }}{{ $suffix[$link['state']] ?? '' }}</span>
                    @if ($mark)
                        <span class="chain-mark">{{ $mark }}</span>
                    @endif
                </div>
            @endif
        </li>
    @endforeach
</ol>
