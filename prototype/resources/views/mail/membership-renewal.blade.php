<x-mail::message>
# CLAB membership renewal

Dear {{ $contractor->pic_name }},

@if ($contractor->membership_expires_at->isPast())
The CLAB membership of **{{ $contractor->name }}** ({{ $contractor->clab_id }}) expired on **{{ $contractor->membership_expires_at->format('d M Y') }}**. Please renew it to keep your membership active.
@else
The CLAB membership of **{{ $contractor->name }}** ({{ $contractor->clab_id }}) expires on **{{ $contractor->membership_expires_at->format('d M Y') }}**. Please renew it before then to avoid a lapse.
@endif

Membership no.: {{ $contractor->registration_no }}

You can renew for 1 to 12 years:

<x-mail::table>
| Term | Fee |
|:-----|----:|
@foreach ($terms as $years => $fee)
| {{ $years }} {{ Str::plural('year', $years) }} | RM {{ number_format($fee, 2) }} |
@endforeach
</x-mail::table>

If you have already renewed, please ignore this email.

Thank you,<br>
Construction Labour Exchange Centre Berhad (CLAB)
</x-mail::message>
