<x-report-editor-group title="Page layout" key="layout">
    <x-form-field group label="Orientation" name="config.orientation">
        <div class="d-flex flex-wrap gap-3">
            <div class="form-check">
                <input class="form-check-input" type="radio" id="{{ $block['id'] }}-orientation-portrait" name="config[orientation]" value="portrait" @checked(($block['layout']['orientation'] ?? '') === 'portrait')>
                <label class="form-check-label" for="{{ $block['id'] }}-orientation-portrait">Portrait</label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="radio" id="{{ $block['id'] }}-orientation-landscape" name="config[orientation]" value="landscape" @checked(($block['layout']['orientation'] ?? '') === 'landscape')>
                <label class="form-check-label" for="{{ $block['id'] }}-orientation-landscape">Landscape</label>
            </div>
        </div>
    </x-form-field>
    <x-form-switch
        name="config[share_page]"
        :id="$block['id'].'-share-page'"
        label="Share page with previous section"
        help="Starts right below the previous section when there's room. Portrait and landscape sections never share a page."
        :checked="$block['layout']['share_page']"
        class="mb-0"
    />
</x-report-editor-group>
