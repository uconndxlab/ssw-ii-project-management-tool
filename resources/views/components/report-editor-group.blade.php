@props(['title', 'key'])

<details class="report-editor-group" data-editor-group="{{ $key }}" open {{ $attributes }}>
    <summary class="report-editor-group-header">
        <span class="form-subsection-title">{{ $title }}</span>
        <i class="bi bi-chevron-down report-editor-group-chevron" aria-hidden="true"></i>
    </summary>
    <div class="report-editor-group-body">
        {{ $slot }}
    </div>
</details>
