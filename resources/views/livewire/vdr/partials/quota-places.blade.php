{{-- The places a workorder's quota has left for the workers of a batch. Needs $workorder. --}}
@php
    $left = $workorder->quotaLeft();
    $approved = $workorder->quotaApproved();
@endphp

@if ($problem = $workorder->quotaProblem())
    <flux:callout variant="danger" icon="ticket" :heading="$problem" />
@else
    <flux:callout color="sky" icon="ticket" :heading="$left.' of '.$approved.' '.str('place')->plural($approved).' left in the quota'"
        :text="'Each worker in the batch uses one. '.($approved - $left).' applied for so far.'" />
@endif
