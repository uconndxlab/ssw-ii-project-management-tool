@if ($blocks === [])
    <p class="d-flex h-100 align-items-center justify-content-center text-muted text-center small py-5 mb-0" data-outline-empty>No sections yet.</p>
@else
    <ol class="report-outline" data-outline-list>
        @foreach ($blocks as $block)
            <li class="report-outline-item" data-outline-item="{{ $block['id'] }}" data-block-type="{{ $block['type'] }}" data-block-label="{{ $block['module']->label() }}">
                <span class="report-outline-grip" aria-hidden="true"><i class="bi bi-grip-vertical"></i></span>
                <span class="report-outline-index">{{ $loop->iteration }}</span>
                <button type="button" class="report-outline-jump" data-outline-jump="{{ $block['id'] }}">
                    <span class="report-outline-label">{{ $block['module']->label() }}</span>
                    @if (filled($block['subtitle']) && $block['subtitle'] !== $block['module']->label())
                        <span class="report-outline-subtitle">{{ $block['subtitle'] }}</span>
                    @endif
                </button>
                <div class="report-outline-actions">
                    <button type="button" class="report-outline-action" data-move-up="{{ $block['id'] }}" aria-label="Move {{ $block['module']->label() }} up" @disabled($loop->first)>
                        <i class="bi bi-arrow-up" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="report-outline-action" data-move-down="{{ $block['id'] }}" aria-label="Move {{ $block['module']->label() }} down" @disabled($loop->last)>
                        <i class="bi bi-arrow-down" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="report-outline-action" data-remove-block="{{ $block['id'] }}" aria-label="Remove {{ $block['module']->label() }}">
                        <i class="bi bi-trash3" aria-hidden="true"></i>
                    </button>
                </div>
            </li>
        @endforeach
    </ol>
@endif
