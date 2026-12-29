@extends('layout.dashboard')

@section('content')
<div class="sax-edit-wrapper">
    <div class="dashboard-header mb-5">
        <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-end gap-3">
            <div>
                <h2 class="sax-title text-uppercase letter-spacing-2 mb-2">{{ __('messages.actualizar_registro') }}</h2>
                <p class="text-muted mb-0">Mantenha seus dados atualizados para agilizar pedidos e entregas.</p>
            </div>
            <a href="{{ route('user.dashboard') }}" class="btn-back-minimal">
                <i class="fas fa-chevron-left me-1"></i> {{ __('messages.voltar') }}
            </a>
        </div>
        <div class="sax-divider-dark"></div>
    </div>

    @if ($errors->any())
        <div class="alert alert-danger shadow-sm mb-4">
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (session('success'))
        <div class="alert alert-success shadow-sm mb-4">
            {{ session('success') }}
        </div>
    @endif

    <form action="{{ route('user.profile.update') }}" method="POST" enctype="multipart/form-data" class="sax-premium-form card border-0 shadow-sm rounded-4 p-4 p-md-5" data-address-form>
        @csrf
        @method('PUT')

        <div class="row g-4">
            <div class="col-12">
                <div class="d-flex flex-column flex-sm-row align-items-sm-center gap-4 border rounded-3 p-3 bg-light">
                    <x-user-avatar :user="$user" :size="96" />
                    <div class="flex-grow-1">
                        <label for="profile_photo" class="sax-label mb-1">Foto de perfil</label>
                        <input id="profile_photo" type="file" name="profile_photo" class="form-control sax-input" accept="image/jpeg,image/png,image/webp">
                        <small class="text-muted d-block mt-1">JPG, PNG ou WebP de até 5 MB. A foto será centralizada, recortada em 1:1 e otimizada automaticamente.</small>
                        @if($user->profile_photo_path)
                            <label class="form-check mt-2 mb-0">
                                <input class="form-check-input" type="checkbox" name="remove_profile_photo" value="1">
                                <span class="form-check-label small">Remover a foto atual</span>
                            </label>
                        @endif
                    </div>
                </div>
            </div>

            <div class="col-md-6 mb-3">
                <label class="sax-label">{{ __('messages.nome_completo') }}</label>
                <input type="text" name="name" class="form-control sax-input" value="{{ old('name', auth()->user()->name) }}" required>
            </div>

            <div class="col-md-6 mb-3">
                <label class="sax-label">{{ __('messages.email') }}</label>
                <input type="email" name="email" class="form-control sax-input" value="{{ old('email', auth()->user()->email) }}" required>
            </div>

            <div class="col-md-6 mb-3">
                <label for="profile_birth_date" class="sax-label"><x-birth-date-label /></label>
                <input id="profile_birth_date" type="date" name="birth_date" class="form-control sax-input" value="{{ old('birth_date', $user->birth_date?->format('Y-m-d')) }}" max="{{ now()->toDateString() }}" autocomplete="bday">
                @error('birth_date') <small class="text-danger">{{ $message }}</small> @enderror
            </div>

            <div class="col-md-12 mb-3">
                <label class="sax-label">{{ __('messages.telefone') }}</label>
                <div class="d-flex gap-2 sax-user-phone-row">
                    <select name="phone_country" class="form-select sax-input w-auto" data-world-phone-country data-selected="{{ old('phone_country', auth()->user()->phone_country) }}">
                        <option value="55" {{ auth()->user()->phone_country == '55' ? 'selected' : '' }}>BRA (+55)</option>
                        <option value="595" {{ auth()->user()->phone_country == '595' ? 'selected' : '' }}>PRY (+595)</option>
                    </select>
                    <input type="text" name="phone_number" class="form-control sax-input flex-grow-1" value="{{ old('phone_number', auth()->user()->phone_number) }}">
                </div>
            </div>

            <div class="col-12">
                <label class="sax-label mb-3">{{ __('messages.localizacao_endereco') }}</label>
                <div class="row g-3 p-3 rounded-3 border" style="background: #fbfbfb;">
                    <div class="col-md-12">
                        <label class="small text-muted text-uppercase fw-bold">País</label>
                        <select name="country" id="country" class="form-select sax-input" data-address-country>
                            <x-country-options :selected="old('country', auth()->user()->country ?: 'brasil')" />
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="small text-muted text-uppercase fw-bold" id="label-postal" data-address-postal-label>CEP</label>
                        <input type="text" name="postal_code" id="postal_code" class="form-control sax-input" value="{{ old('cep', auth()->user()->cep) }}" placeholder="00000-000" data-address-postal-code>
                        <div class="form-text" data-address-postal-hint>Informe o código postal exato do endereço.</div>
                    </div>

                    <div class="col-md-4">
                        <label class="small text-muted text-uppercase fw-bold" id="label-state" data-address-state-label>Estado</label>
                        <select id="state-select" name="state" class="form-select sax-input" data-selected="{{ old('state', auth()->user()->state) }}" data-address-state>
                            <option value="">Selecione...</option>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="small text-muted text-uppercase fw-bold">Cidade</label>
                        <select id="city-select" name="city" class="form-select sax-input" data-selected="{{ old('city', auth()->user()->city) }}" disabled data-address-city>
                            <option value="">Selecione o estado...</option>
                        </select>
                    </div>

                    <div class="col-md-8">
                        <label class="small text-muted text-uppercase fw-bold">Rua / Endereço</label>
                        <input type="text" name="address" class="form-control sax-input" value="{{ old('address', auth()->user()->address) }}" data-address-street>
                    </div>

                    <div class="col-md-4">
                        <label class="small text-muted text-uppercase fw-bold">Número</label>
                        <input type="text" name="number" class="form-control sax-input" value="{{ old('number', auth()->user()->number) }}">
                    </div>

                    <div class="col-md-6">
                        <label class="small text-muted text-uppercase fw-bold">Bairro</label>
                        <input type="text" name="district" class="form-control sax-input" value="{{ old('district', auth()->user()->district) }}" data-address-district>
                    </div>

                    <div class="col-md-6">
                        <label class="small text-muted text-uppercase fw-bold">Complemento</label>
                        <input type="text" name="complement" class="form-control sax-input" value="{{ old('complement', auth()->user()->complement) }}">
                    </div>
                </div>
            </div>

            @php
                $profileDocumentType = old('document_type', auth()->user()->document_type
                    ?: \App\Support\CustomerDocument::inferType(null, auth()->user()->document, auth()->user()->phone_country));
                $profileDocument = \App\Support\CustomerDocument::format(
                    old('document', auth()->user()->document),
                    $profileDocumentType
                );
            @endphp
            <div class="col-md-6 mb-3 mt-4" data-document-group>
                <label class="sax-label">{{ __('messages.num_documento') }}</label>
                <div class="d-flex gap-2 sax-user-document-row">
                    <select name="document_type" class="form-select sax-input flex-shrink-0" style="width: 145px;" data-document-type required>
                        <option value="cpf" {{ $profileDocumentType === 'cpf' ? 'selected' : '' }}>{{ __('messages.document_type_cpf_br') }}</option>
                        <option value="rg_br" {{ $profileDocumentType === 'rg_br' ? 'selected' : '' }}>{{ __('messages.document_type_rg_br') }}</option>
                        <option value="ci_py" {{ $profileDocumentType === 'ci_py' ? 'selected' : '' }}>{{ __('messages.document_type_ci_py') }}</option>
                        <option value="ruc_py" {{ $profileDocumentType === 'ruc_py' ? 'selected' : '' }}>{{ __('messages.document_type_ruc_py') }}</option>
                        <option value="foreign" {{ $profileDocumentType === 'foreign' ? 'selected' : '' }}>Passaporte / documento internacional</option>
                    </select>
                    <input type="text" name="document" class="form-control sax-input flex-grow-1" style="min-width: 0;"
                        value="{{ $profileDocument }}" autocomplete="off" data-document-input required>
                </div>
                <small class="text-muted d-block mt-1">{{ __('messages.document_format_automatic') }}</small>
                <small class="text-danger mt-1" data-document-feedback style="display:none;"></small>
                @error('document')
                    <small class="text-danger mt-1 d-block">{{ $message }}</small>
                @enderror
            </div>

            <div class="col-md-6 mb-3 mt-4">
                <label class="sax-label">{{ __('messages.ja_possui_registro') }}</label>
                <select name="already_registered" id="already_registered" class="form-select sax-input">
                    <option value="1" {{ auth()->user()->already_registered ? 'selected' : '' }}>{{ __('messages.sim') }}</option>
                    <option value="0" {{ !auth()->user()->already_registered ? 'selected' : '' }}>{{ __('messages.nao') }}</option>
                </select>
            </div>

            <div class="col-md-12 mb-3" id="sax_number_field" style="display: {{ auth()->user()->already_registered ? 'block' : 'none' }};">
                <label class="sax-label">{{ __('messages.num_registro_interno') }}</label>
                <input type="text" name="additional_info" class="form-control sax-input" value="{{ old('additional_info', auth()->user()->additional_info ?? '') }}">
            </div>
        </div>

        <div class="d-flex justify-content-end mt-5">
            <button type="submit" class="btn btn-dark btn-sax-submit px-5 py-3 text-uppercase fw-bold letter-spacing-1">
                {{ __('messages.atualizar_dados_btn') }}
            </button>
        </div>
    </form>
</div>

<script>
    document.getElementById('already_registered').addEventListener('change', function() {
        const field = document.getElementById('sax_number_field');
        field.style.display = (this.value == '1') ? 'block' : 'none';
    });
</script>

@endsection

@push('scripts')
    <script src="{{ asset('js/user-addresses.js') }}?v={{ filemtime(public_path('js/user-addresses.js')) }}"></script>
@endpush
