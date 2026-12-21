@php
    $continued = $continued ?? false;
@endphp
<div class="module-intro" data-keep-with-next>
    <h2 class="section-header">{{ $heading }}{{ $continued ? ' (continued)' : '' }} <span class="section-page-count is-pending" data-page-count>00 of 00</span></h2>
</div>
