@php $issue = $row['issue']; @endphp
<div class="report-check-row" @if ($kind === 'fix') data-check-fix @endif>
    <div class="report-check-text">
        <strong>{{ $row['name'] }}</strong>
        <span>{{ $issue->title }}. {{ $issue->detail }}</span>
    </div>
    <div class="report-check-actions">
        @if ($kind !== 'fix')
            <button type="button" class="btn btn-outline-secondary btn-sm" data-ignore-warning="{{ $row['key'] }}" data-ignored="{{ $kind === 'warning' ? 1 : 0 }}" aria-label="{{ $kind === 'warning' ? 'Ignore' : 'Restore' }}: {{ $row['name'] }}, {{ $issue->title }}">{{ $kind === 'warning' ? 'Ignore' : 'Restore' }}</button>
        @endif
        @if ($kind !== 'ignored')
            @if ($row['block_id'] === null)
                <button type="button" class="btn btn-outline-secondary btn-sm" data-check-settings>Open settings</button>
            @else
                <button type="button" class="btn btn-outline-secondary btn-sm" data-check-section="{{ $row['block_id'] }}" data-check-field="{{ $issue->field }}" aria-label="Go to section {{ $row['name'] }}">Go to section</button>
            @endif
        @endif
    </div>
</div>
