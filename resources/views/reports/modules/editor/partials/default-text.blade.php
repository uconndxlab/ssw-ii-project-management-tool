<x-form-field :label="$label" :for="$uid.'-'.$field" :name="'config.'.$field" data-default-group>
    <input id="{{ $uid }}-{{ $field }}" class="form-control" type="text" name="config[{{ $field }}]" value="{{ $config[$field] }}" placeholder="{{ $default }}" data-text-default aria-describedby="{{ $uid }}-{{ $field }}-help">
    <div class="form-text" id="{{ $uid }}-{{ $field }}-help" data-reset-note hidden>
        Default: <span data-default-label>{{ $default }}</span> · <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-reset-default>Reset</button>
    </div>
</x-form-field>
