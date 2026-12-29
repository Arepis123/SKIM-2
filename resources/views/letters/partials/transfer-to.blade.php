{{-- Who a local transfer's letter is to: the receiving contractor, in capitals as legacy's. $contact adds its phone and the Attn line. --}}
@php $contractor = $transfer->toContractor; @endphp
<address class="letter-to">
    <strong>{{ mb_strtoupper($contractor->name) }}@if ($contractor->ssm_no) ({{ $contractor->ssm_no }})@endif</strong><br>
    @foreach ($contractor->hqAddressLines() as $line)
        {{ mb_strtoupper($line) }}<br>
    @endforeach
    @if ($contact ?? false)
        Tel: {{ $contractor->phone }}
    @endif
</address>

@if ($contact ?? false)
    {{-- SKIM keeps no fax number: blank, as on legacy's --}}
    <p class="transfer-attn"><strong>(Attn: {{ mb_strtoupper($contractor->pic_name) }})</strong><span>Fax:</span></p>
@endif
