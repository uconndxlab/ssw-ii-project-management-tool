@if ($blocks === [])
    <p class="text-muted small mb-0" data-outline-empty>No sections yet.</p>
@else
    <ol class="report-outline" data-outline-list>
        @foreach ($blocks as $block)
            <li class="report-outline-item" data-outline-item="{{ $block['id'] }}" data-block-type="{{ $block['type'] }}" data-block-label="{{ $block['module']->label() }}">
                <button type="button" class="report-outline-handle" data-drag-handle aria-label="Reorder {{ $block['module']->label() }}">
                    <i class="bi bi-grip-vertical" aria-hidden="true"></i>
                </button>
                <button type="button" class="report-outline-jump" data-outline-jump="{{ $block['id'] }}">
                    <span class="report-outline-label">{{ $block['module']->label() }}</span>
                    @if (filled($block['subtitle']))
                        <span class="report-outline-subtitle">{{ $block['subtitle'] }}</span>
                    @endif
                </button>
                <span class="report-outline-actions">
                    <button type="button" class="report-outline-icon" data-move-up="{{ $block['id'] }}" @disabled($loop->first) aria-label="Move {{ $block['module']->label() }} up">
                        <i class="bi bi-arrow-up" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="report-outline-icon" data-move-down="{{ $block['id'] }}" @disabled($loop->last) aria-label="Move {{ $block['module']->label() }} down">
                        <i class="bi bi-arrow-down" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="report-outline-icon" data-edit-block="{{ $block['id'] }}" aria-label="Edit {{ $block['module']->label() }}">
                        <i class="bi bi-pencil" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="report-outline-icon report-outline-icon-danger" data-remove-block="{{ $block['id'] }}" aria-label="Remove {{ $block['module']->label() }}">
                        <i class="bi bi-trash" aria-hidden="true"></i>
                    </button>
                </span>
            </li>
        @endforeach
    </ol>
@endif
