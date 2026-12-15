@php
    $page = $page ?? 1;
    $of = $of ?? 1;
    $continued = $page > 1;
@endphp
<div class="module-intro">
    <h2 class="section-header">{{ $continued ? $heading.' (continued)' : $heading }}@if ($of > 1) <span class="section-page-count">{{ $page }} of {{ $of }}</span>@endif</h2>
</div>
