<hr class="my-3">
<form action="{{ route('admin.banners.exclusive-collection.update') }}" method="POST">
    @csrf
    @method('PUT')
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
        <div>
            <h3 class="h6 mb-1">Conteúdo da coleção exclusiva</h3>
            <p class="small text-muted mb-0">Configure os três idiomas. A imagem e o botão usam o mesmo destino.</p>
        </div>
        <label class="form-check form-switch mb-0">
            <input type="hidden" name="enabled" value="0">
            <input class="form-check-input" type="checkbox" name="enabled" value="1" @checked(old('enabled', $exclusiveSection['enabled']))>
            <span class="form-check-label">Exibir seção no site</span>
        </label>
    </div>
    <div class="row g-3">
        @foreach(['pt' => 'Português', 'es' => 'Español', 'en' => 'English'] as $language => $languageLabel)
            @php
                $content = $exclusiveSection['content'][$language];
                $locale = $language === 'pt' ? 'pt_BR' : $language;
                $fields = [
                    'eyebrow' => ['Etiqueta superior (opcional)', 100, $content['eyebrow'] ?? __('messages.curadoria_sax', [], $locale)],
                    'title' => ['Título', 160, $content['title']],
                    'description' => ['Descrição breve', 600, $content['description']],
                    'button_text' => ['Texto do botão', 80, $content['button_text'] ?? __('messages.explorar_colecao', [], $locale)],
                ];
            @endphp
            <fieldset class="col-lg-4">
                <legend class="h6">{{ $languageLabel }}</legend>
                @foreach($fields as $field => [$label, $limit, $value])
                    <div class="mb-3">
                        <label for="exclusive-{{ $language }}-{{ $field }}" class="form-label small">{{ $label }}</label>
                        @if($field === 'description')
                            <textarea class="form-control" id="exclusive-{{ $language }}-{{ $field }}" name="content[{{ $language }}][{{ $field }}]" rows="3" maxlength="{{ $limit }}">{{ old("content.$language.$field", $value) }}</textarea>
                        @else
                            <input class="form-control" type="text" id="exclusive-{{ $language }}-{{ $field }}" name="content[{{ $language }}][{{ $field }}]" maxlength="{{ $limit }}" value="{{ old("content.$language.$field", $value) }}">
                        @endif
                        @error("content.$language.$field")<span class="text-danger small">{{ $message }}</span>@enderror
                    </div>
                @endforeach
            </fieldset>
        @endforeach
    </div>
    <label for="exclusive-button-url" class="form-label small">URL do botão e da imagem</label>
    <div class="input-group">
        <input class="form-control" type="text" id="exclusive-button-url" name="banner9_link" maxlength="2048" placeholder="https://... ou /categorias/..." value="{{ old('banner9_link', $img['link'] ?? (isset($exclusiveSection['content']['pt']['button_text']) ? '' : route('categories.index'))) }}">
        <button type="button" class="btn btn-outline-dark" data-save-exclusive-link>Salvar link</button>
    </div>
    <div class="small mt-1" role="status" data-exclusive-link-status></div>
    @error('banner9_link')<span class="text-danger small">{{ $message }}</span>@enderror
    <p class="small text-muted mt-2">Sem texto ou URL, o botão não será exibido. Deixe a etiqueta vazia para ocultá-la.</p>
    <button type="submit" class="btn btn-dark mt-2">{{ __('messages.guardar_configuracao_btn') }}</button>
</form>
