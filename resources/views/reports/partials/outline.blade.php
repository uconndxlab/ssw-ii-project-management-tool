@if ($blocks === [])
    <p class="text-muted text-center small py-3 mb-0" data-outline-empty>No sections yet.</p>
@else
    <ol class="report-outline" data-outline-list>
        @foreach ($blocks as $block)
            @php
                $label = $block['module']->label();
                $name = filled($block['subtitle']) && $block['subtitle'] !== $label ? $block['subtitle'] : null;
                $accessibleName = $name ? $label.', '.$name : $label;
            @endphp
            <li class="report-outline-item" data-outline-item="{{ $block['id'] }}" data-block-type="{{ $block['type'] }}" data-block-label="{{ $label }}" data-block-subtitle="{{ $name }}">
                <div class="report-outline-row">
                    <span class="report-outline-grip" aria-hidden="true"><i class="bi bi-grip-vertical"></i></span>
                    <span class="report-outline-index">{{ $loop->iteration }}</span>
                    <button type="button" class="report-outline-jump" data-outline-jump="{{ $block['id'] }}" aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown">
                        <span class="report-outline-name">{{ $name ?? $label }}</span>
                        @if ($name)
                            <span class="report-outline-type">{{ $label }}</span>
                        @endif
                    </button>
                    <div class="dropend report-outline-more">
                        <button type="button" class="btn btn-sm btn-link app-row-actions-toggle" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="Section actions for {{ $accessibleName }}">
                            <i class="bi bi-three-dots" aria-hidden="true"></i>
                        </button>
                        <div class="dropdown-menu">
                            @if ($block['module']->allowsMultiple())
                                <button type="button" class="dropdown-item" data-duplicate-block="{{ $block['id'] }}" aria-label="Duplicate {{ $accessibleName }}">
                                    <i class="bi bi-copy me-2" aria-hidden="true"></i>Duplicate
                                </button>
                                <hr class="dropdown-divider">
                            @endif
                            <button type="button" class="dropdown-item text-danger" data-remove-block="{{ $block['id'] }}" aria-label="Remove {{ $accessibleName }}">
                                <i class="bi bi-trash3 me-2" aria-hidden="true"></i>Remove
                            </button>
                        </div>
                    </div>
                </div>
                @unless ($loop->last)
                    {{-- The whole line is the button, so anywhere it shows can be clicked. --}}
                    <button type="button" class="report-outline-insert" data-add-toggle data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="Insert after {{ $accessibleName }}" tabindex="-1">
                        <span class="report-outline-insert-plus"><i class="bi bi-plus" aria-hidden="true"></i></span>
                    </button>
                @endunless
            </li>
        @endforeach
    </ol>
@endif
