@php
    $continued = $continued ?? false;
    $meta = $continued ? [] : array_values(array_filter($meta ?? [], 'filled'));
@endphp
<div class="module-intro" data-keep-with-next>
    <h2 class="section-header">{{ $heading }}{{ $continued ? ' (continued)' : '' }} <span class="section-page-count is-pending" data-page-count>00 of 00</span></h2>
    @if ($meta !== [])
        <p class="section-meta">{!! collect($meta)->map(fn (string $item): string => e($item))->implode('<span class="section-meta__sep">&nbsp;&nbsp;|&nbsp;&nbsp;</span>') !!}</p>
    @endif
</div>
