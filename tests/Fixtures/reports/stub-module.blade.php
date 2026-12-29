@php
    $lines = preg_split("/\r\n|\n|\r/", (string) ($block['data']['body'] ?? ''));
@endphp
@foreach ($lines === false ? [] : $lines as $line)
    <p class="stub-body">{{ $line }}</p>
@endforeach
