{{-- "Info" on what each biodata type means under a workorder. Needs $workorder. --}}
<x-info about="the biodata types">
    @foreach (\App\Support\VdrBiodata::SOURCES as $source)
        <p><strong>{{ $source['label'] }}</strong>: {{ $source['note'] }}</p>
    @endforeach
    @if ($workorder->isOutsource())
        <p><strong>Outsource</strong>: the worker's salary is paid through CLAB's eSalary. This workorder is for Outsource workers, so every type here is.</p>
    @endif
</x-info>
