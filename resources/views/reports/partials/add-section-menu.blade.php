@php
    $counts = array_count_values(array_column($blocks, 'type'));
@endphp

<div class="dropdown-menu report-add-menu report-scroll-frame">
    <div class="report-add-scroll report-scroll" data-add-menu>
        <div data-add-available>
            {{-- The custom deliverable table is added from the Deliverable Progress flyout, so it has no entry of its own. --}}
            @foreach ($modules->except('custom_deliverable') as $module)
                @php
                    $flyout = $module->key() === 'deliverable';
                    $count = $flyout
                        ? ($counts['deliverable'] ?? 0) + ($counts['custom_deliverable'] ?? 0)
                        : ($counts[$module->key()] ?? 0);
                @endphp
                <button
                    type="button"
                    class="dropdown-item report-add-option"
                    data-add-block-type="{{ $module->key() }}"
                    data-add-order="{{ $loop->index }}"
                    data-allows-multiple="{{ $module->allowsMultiple() ? '1' : '0' }}"
                    @if ($flyout) data-add-flyout aria-haspopup="true" aria-expanded="false" @endif
                    @disabled(! $module->allowsMultiple() && isset($counts[$module->key()]))
                >
                    <i class="bi {{ $module->icon() }}" aria-hidden="true"></i>
                    <span class="report-add-option-copy">
                        <span class="report-add-option-label">
                            <span class="report-add-option-name text-truncate">{{ $module->label() }}</span>
                            @if ($module->allowsMultiple() && $count > 0)
                                <span class="report-add-option-count" data-add-count> · {{ $count }} in report</span>
                            @endif
                        </span>
                        <span class="report-add-option-description text-truncate">{{ $flyout ? 'One deliverable, or a custom table of several.' : $module->description() }}</span>
                    </span>
                    @if ($flyout)
                        <i class="bi bi-chevron-right report-add-flyout-icon" aria-hidden="true"></i>
                    @endif
                </button>
            @endforeach
        </div>
        <div data-add-already hidden>
            <h6 class="dropdown-header">Already in report</h6>
            <div data-add-already-list></div>
        </div>
    </div>
</div>
