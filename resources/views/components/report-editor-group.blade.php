@props(['title', 'key'])

<details class="report-editor-group" data-editor-group="{{ $key }}" open {{ $attributes }}>
    <summary class="report-editor-group-header">
        <span class="form-subsection-title">{{ $title }}</span>
        {{-- Shown while the group is closed; open, its fields carry their own marks. --}}
        <span class="report-editor-group-marks">
            <span class="report-unsaved" data-group-edited title="Unsaved changes" hidden><span class="visually-hidden">Unsaved changes.</span></span>
            <span class="report-issue" data-group-issues hidden></span>
        </span>
        <i class="bi bi-chevron-down report-editor-group-chevron" aria-hidden="true"></i>
    </summary>
    <div class="report-editor-group-body">
        {{ $slot }}
    </div>
</details>
