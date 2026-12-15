@php
    $counts = array_count_values(array_column($blocks, 'type'));
@endphp

<div class="dropdown-menu report-add-menu report-scroll-frame">
    <div class="report-add-scroll report-scroll" data-add-menu>
        <div data-add-available>
            @foreach ($modules as $module)
                @php
                    $count = $counts[$module->key()] ?? 0;
                @endphp
                <button
                    type="button"
                    class="dropdown-item report-add-option"
                    data-add-block-type="{{ $module->key() }}"
                    data-add-order="{{ $loop->index }}"
                    data-allows-multiple="{{ $module->allowsMultiple() ? '1' : '0' }}"
                    @disabled(! $module->allowsMultiple() && $count > 0)
                >
                    <i class="bi {{ $module->icon() }}" aria-hidden="true"></i>
                    <span class="report-add-option-copy">
                        <span class="report-add-option-label">
                            <span class="report-add-option-name text-truncate">{{ $module->label() }}</span>
                            @if ($module->allowsMultiple() && $count > 0)
                                <span class="report-add-option-count" data-add-count> · {{ $count }} in report</span>
                            @endif
                        </span>
                        <span class="report-add-option-description text-truncate">{{ $module->description() }}</span>
                    </span>
                </button>
            @endforeach
        </div>
        <div data-add-already hidden>
            <h6 class="dropdown-header">Already in report</h6>
            <div data-add-already-list></div>
        </div>
    </div>
</div>
