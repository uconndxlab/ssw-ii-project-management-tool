@props(['frameClass' => null])

<div @class(['app-table-scroll-frame', $frameClass])>
    <div {{ $attributes->merge(['class' => 'table-responsive', 'tabindex' => '0', 'role' => 'region', 'aria-label' => 'Table results']) }}>
        {{ $slot }}
    </div>
</div>
