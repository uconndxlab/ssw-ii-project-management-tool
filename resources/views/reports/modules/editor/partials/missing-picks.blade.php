{{-- Saved picks the agreement no longer offers, above the list of live options. Each stays until it's removed here. --}}
@if ($missing = array_find($block['issues'], fn ($issue) => $issue->field === $field && $issue->picks !== []))
    <div class="alert alert-danger small report-missing-picks" data-missing-picks data-names="{{ collect($missing->picks)->map(fn ($pick) => 'config['.$pick['field'].'][]')->unique()->implode(' ') }}">
        <div class="report-missing-pick">
            <strong>No longer on this agreement</strong>
            @if (count($missing->picks) > 1)
                <button type="button" class="btn btn-outline-secondary btn-sm" data-remove-missing="all">Remove all</button>
            @endif
        </div>
        <ul class="list-unstyled mb-0">
            @foreach ($missing->picks as $pick)
                <li class="report-missing-pick" data-missing-pick>
                    <input type="hidden" name="config[{{ $pick['field'] }}][]" value="{{ $pick['id'] }}">
                    <span>{{ $pick['name'] }}</span>
                    <button type="button" class="repeater-icon-btn repeater-icon-btn-danger" data-remove-missing="one" aria-label="Remove {{ $pick['name'] }}" title="Remove {{ $pick['name'] }}">
                        <i class="bi bi-trash" aria-hidden="true"></i>
                    </button>
                </li>
            @endforeach
        </ul>
    </div>
@endif
