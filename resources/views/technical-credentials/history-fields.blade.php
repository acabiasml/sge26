<div class="form-group">
    <label for="transcript-module">{{ __('Abrangência do histórico técnico') }}</label>
    <select class="form-control" id="transcript-module" name="module_key">
        <option value="">{{ __('Curso completo') }}</option>
        @foreach($technicalModules as $module)
            <option value="{{ $module['key'] }}" @selected(old('module_key') === $module['key'])>{{ $module['qualification'] }}</option>
        @endforeach
    </select>
</div>
