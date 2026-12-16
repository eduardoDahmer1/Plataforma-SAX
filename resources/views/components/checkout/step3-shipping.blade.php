<div class="step" id="step3">
    @php
        $u = auth()->user();
        $selectedShipping = (int) old('shipping', $addresses->isNotEmpty() ? 1 : 2);
        $selectedCountry = old('country', 'brasil');
        $selectedStore = old('store', 1);
        $defaultAddress = $addresses->firstWhere('is_default', true) ?? $addresses->first();
        $selectedAddressId = (int) old('shipping_address_id', $defaultAddress?->id);
        $selectedAddress = $addresses->firstWhere('id', $selectedAddressId) ?? $defaultAddress;
        $manualShippingCopy = match (app()->getLocale()) {
            'es' => [
                'title' => 'Envío a coordinar',
                'short' => 'A coordinar',
                'description' => 'Finaliza la compra normalmente. El envío no se cobrará ahora; el equipo de SAX se comunicará contigo para organizarlo e informar su costo.',
            ],
            'en' => [
                'title' => 'Shipping to be arranged',
                'short' => 'To be arranged',
                'description' => 'Complete your purchase normally. Shipping will not be charged now; the SAX team will contact you to arrange delivery and confirm its cost.',
            ],
            default => [
                'title' => 'Envio a combinar',
                'short' => 'A combinar',
                'description' => 'Conclua a compra normalmente. O frete não será cobrado agora; a equipe SAX entrará em contato para organizar o envio e informar o custo.',
            ],
        };
    @endphp
    
    <div class="sax-checkout-box">
        <h4 class="sax-step-title">
            <span class="step-number">03</span> {{ __('messages.passo_metodo_entrega') }}
        </h4>

        <p class="sax-step-helper">Escolha a forma de entrega e confirme o destino do pedido.</p>

        <input type="hidden" name="frete_valor" id="frete_valor" value="0">
        <input type="hidden" id="dhl_quote_reference" value="">
        <input type="hidden" id="dhl_checkout_enabled" value="{{ $dhlEnabled ? '1' : '0' }}"
               data-manual-title="{{ $manualShippingCopy['title'] }}"
               data-manual-short="{{ $manualShippingCopy['short'] }}"
               data-manual-description="{{ $manualShippingCopy['description'] }}">

        <div class="sax-shipping-grid mb-4">
            <label class="sax-method-card {{ $selectedShipping === 1 ? 'active' : '' }}" id="label-ship-1">
                <input type="radio" name="shipping" value="1" {{ $selectedShipping === 1 ? 'checked' : '' }}>
                <div class="method-icon"><i class="fa fa-home"></i></div>
                <div class="method-text">Meus endereços</div>
            </label>

            <label class="sax-method-card {{ $selectedShipping === 2 ? 'active' : '' }}" id="label-ship-2">
                <input type="radio" name="shipping" value="2" {{ $selectedShipping === 2 ? 'checked' : '' }}>
                <div class="method-icon"><i class="fa fa-map-marker-alt"></i></div>
                <div class="method-text">{{ __('messages.novo_endereco') }}</div>
            </label>

            <label class="sax-method-card {{ $selectedShipping === 3 ? 'active' : '' }}" id="label-ship-3">
                <input type="radio" name="shipping" value="3" {{ $selectedShipping === 3 ? 'checked' : '' }}>
                <div class="method-icon"><i class="fa fa-store"></i></div>
                <div class="method-text">{{ __('messages.retirar_na_loja') }}</div>
            </label>
        </div>

        <div id="shipping-info-box" class="mb-4" style="display:none;">
            <div class="sax-shipping-info-wrap">
                <div class="d-flex align-items-center">
                    <i class="fa fa-info-circle me-3 text-dark"></i>
                    <div id="shipping-info-content" class="small text-dark"></div>
                </div>
                <div id="dhl-packaging-summary" class="small mt-3 pt-3 border-top" style="display:none;"></div>
            </div>
        </div>

        <div id="shipping_registered" class="sax-address-preview p-3 mb-3" style="{{ $selectedShipping === 1 ? '' : 'display:none;' }}">
            @if ($addresses->isNotEmpty())
                <label class="sax-label" for="shipping_address_id">Escolha onde deseja receber</label>
                <select name="shipping_address_id" id="shipping_address_id" class="sax-form-control mb-3">
                    @foreach ($addresses as $address)
                        <option value="{{ $address->id }}"
                                data-label="{{ $address->label }}"
                                data-country="{{ \App\Support\CountrySupport::normalizeForStorage($address->country) }}"
                                data-country-name="{{ \App\Support\CountrySupport::name($address->country) }}"
                                data-state="{{ $address->state }}"
                                data-city="{{ $address->city }}"
                                data-street="{{ $address->street }}"
                                data-number="{{ $address->number }}"
                                data-district="{{ $address->district }}"
                                data-complement="{{ $address->complement }}"
                                data-postal-code="{{ $address->postal_code }}"
                                {{ $selectedAddressId === $address->id ? 'selected' : '' }}>
                            {{ $address->label }}{{ $address->is_default ? ' — Padrão' : '' }}
                        </option>
                    @endforeach
                </select>
                <input type="hidden" id="user_country_data" value="{{ \App\Support\CountrySupport::normalizeForStorage($selectedAddress?->country) }}">
                <input type="hidden" id="user_city_data" value="{{ $selectedAddress?->city }}">

                <div class="sax-selected-address">
                    <div class="sax-selected-address__heading">
                        <span class="sax-selected-address__icon"><i class="fa-solid fa-location-dot"></i></span>
                        <div>
                            <span class="sax-selected-address__eyebrow">{{ __('messages.enviar_para') }}</span>
                            <strong data-address-selected-label>{{ $selectedAddress?->label }}</strong>
                        </div>
                    </div>
                    <div class="sax-selected-address__grid" id="selected-address-preview">
                        <div class="sax-selected-address__field">
                            <span>País</span><strong data-address-field="country">{{ $selectedAddress ? \App\Support\CountrySupport::name($selectedAddress->country) : 'Não informado' }}</strong>
                        </div>
                        <div class="sax-selected-address__field">
                            <span>Estado / Departamento</span><strong data-address-field="state">{{ $selectedAddress?->state ?: 'Não informado' }}</strong>
                        </div>
                        <div class="sax-selected-address__field">
                            <span>Cidade</span><strong data-address-field="city">{{ $selectedAddress?->city ?: 'Não informada' }}</strong>
                        </div>
                        <div class="sax-selected-address__field sax-selected-address__field--wide">
                            <span>Rua / Endereço</span><strong data-address-field="street">{{ $selectedAddress?->street }}</strong>
                        </div>
                        <div class="sax-selected-address__field">
                            <span>Número</span><strong data-address-field="number">{{ $selectedAddress?->number }}</strong>
                        </div>
                        <div class="sax-selected-address__field">
                            <span>Bairro</span><strong data-address-field="district">{{ $selectedAddress?->district }}</strong>
                        </div>
                        <div class="sax-selected-address__field">
                            <span>Complemento</span><strong data-address-field="complement">{{ $selectedAddress?->complement ?: 'Não informado' }}</strong>
                        </div>
                        <div class="sax-selected-address__field">
                            <span>CEP / Código postal</span><strong data-address-field="postalCode">{{ $selectedAddress?->postal_code ?: 'Não informado' }}</strong>
                        </div>
                    </div>
                    <a href="{{ route('user.addresses.index') }}" class="sax-selected-address__manage">
                        <i class="fa-solid fa-pen-to-square"></i> Gerenciar meus endereços
                    </a>
                </div>
            @else
                <p class="mb-0">Você ainda não possui endereços salvos. Escolha <strong>Novo endereço</strong> para cadastrar.</p>
            @endif
        </div>

        <div id="shipping_alternative" class="mt-4 sax-shipping-alt" style="{{ $selectedShipping === 2 ? '' : 'display:none;' }}">
            <input type="hidden" name="save_address" id="save_address" value="0">
            <div class="row g-3">
                <div class="col-12">
                    <label class="sax-label">Identificação do endereço</label>
                    <input type="text" name="address_label" class="sax-form-control" maxlength="80"
                           placeholder="Ex.: Casa, Trabalho, Casa dos pais" value="{{ old('address_label', 'Casa') }}">
                </div>
                <div class="col-12">
                    <label class="sax-label">{{ __('messages.escolha_o_pais') }}</label>
                    <select name="country" id="country" class="sax-form-control" data-address-country>
                        <x-country-options :selected="$selectedCountry" />
                    </select>
                </div>

                <div id="dynamic_address_section" class="row g-3 mx-0 px-0">
                    <div class="col-md-4" id="cep_container">
                        <label class="sax-label" id="label-postal" for="postal_code">CEP do endereço de entrega</label>
                        <input type="text" id="postal_code" name="cep" class="sax-form-control" placeholder="00000-000" value="{{ old('cep') }}" list="checkout-postal-options" autocomplete="postal-code" aria-describedby="postal-format-hint">
                        <datalist id="checkout-postal-options"></datalist>
                        <div class="form-text" id="postal-format-hint">Use o CEP exato do imóvel. A DHL valida esse dado para confirmar que atende o endereço e calcular o frete; um CEP aproximado pode impedir a compra.</div>
                    </div>
                    <div class="col-md-4">
                        <label class="sax-label" id="label-state">Estado</label>
                        <select id="state-select" name="state" class="sax-form-control" data-selected="{{ old('state') }}"><option value="">Selecione...</option></select>
                    </div>
                    <div class="col-md-4">
                        <label class="sax-label">Cidade</label>
                        <select id="city-select" name="city" class="sax-form-control" data-selected="{{ old('city') }}" disabled><option value="">Selecione o estado primeiro...</option></select>
                    </div>
                    <div class="col-md-9">
                        <label class="sax-label">{{ __('messages.rua') }}</label>
                        <input type="text" name="street" class="sax-form-control" value="{{ old('street') }}">
                    </div>
                    <div class="col-md-3">
                        <label class="sax-label">{{ __('messages.numero_casa') }}</label>
                        <input type="text" name="number" class="sax-form-control" value="{{ old('number') }}">
                    </div>
                    <div class="col-md-6">
                        <label class="sax-label">{{ __('messages.bairro') ?? 'Bairro' }}</label>
                        <input type="text" name="district" class="sax-form-control" value="{{ old('district') }}" data-address-district>
                    </div>
                    <div class="col-md-6">
                        <label class="sax-label">{{ __('messages.complemento') ?? 'Complemento' }}</label>
                        <input type="text" name="complement" class="sax-form-control" value="{{ old('complement') }}">
                    </div>
                    <div class="col-12">
                        <label class="d-flex align-items-center gap-2">
                            <input type="checkbox" name="make_default_address" value="1" {{ old('make_default_address', $addresses->isEmpty()) ? 'checked' : '' }}>
                            <span>Definir este como meu endereço padrão</span>
                        </label>
                    </div>
                </div>
            </div>
        </div>

        <div id="shipping_store" class="mt-4" style="{{ $selectedShipping === 3 ? '' : 'display:none;' }}">
            <label class="sax-label">{{ __('messages.escolha_loja_retirada') }}</label>
            <select name="store" id="storeSelect" class="sax-form-control mb-3">
                <option value="1" {{ (string) $selectedStore === '1' ? 'selected' : '' }}>SAX Ciudad del Este</option>
                <option value="2" {{ (string) $selectedStore === '2' ? 'selected' : '' }}>SAX Assunção</option>
                <option value="3" {{ (string) $selectedStore === '3' ? 'selected' : '' }}>SAX Pedro Juan</option>
            </select>
            <div id="storeMaps" class="sax-map-container rounded overflow-hidden">
                <div class="store-map" id="map-1"><iframe src="https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d3258.616280422656!2d-54.60985242460801!3d-25.508774677511763!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x94f69aaaec5ef03d%3A0xff12a8b090a63ebd!2sSAX%20Department%20Store!5e1!3m2!1spt-BR!2spy!4v1776287352177!5m2!1spt-BR!2spy" width="100%" height="250" class="sax-map-frame" allowfullscreen=""></iframe></div>
                <div class="store-map" id="map-2" style="display:none;"><iframe src="https://www.google.com/maps/embed?pb=!1m14!1m8!1m3!1d104484.94404298229!2d-57.59599500000001!3d-25.266778!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x945da76681b0d661%3A0x2e9754f73b54e3a5!2sSAX%20Department%20Store%20-%20Asunci%C3%B3n!5e1!3m2!1spt-BR!2spy!4v1776287413217!5m2!1spt-BR!2spy" width="100%" height="250" class="sax-map-frame" allowfullscreen=""></iframe></div>
                <div class="store-map" id="map-3" style="display:none;"><iframe src="https://www.google.com/maps/embed?pb=!1m14!1m8!1m3!1d213394.1864020946!2d-55.713620000000006!3d-22.560248!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x94626f0079a38969%3A0xc5b346bd463b3b48!2sSAX%20Department%20Store%20-%20Pedro%20Juan%20Caballero!5e1!3m2!1spt-BR!2spy!4v1776287454037!5m2!1spt-BR!2spy" width="100%" height="250" class="sax-map-frame" allowfullscreen=""></iframe></div>
            </div>
        </div>

        <div class="mt-4">
            <label class="sax-label">{{ __('messages.observacoes_entrega') }}</label>
            <textarea id="observations" name="observations" class="sax-form-control" rows="2">{{ old('observations') ?? $u->observations }}</textarea>
        </div>
    </div>

    <div class="d-flex justify-content-between mt-4">
        <button type="button" class="sax-btn-prev" onclick="prevStep(2)">
            <i class="fa fa-arrow-left me-2"></i> {{ __('messages.voltar') }}
        </button>
        <button type="button" class="sax-btn-next" onclick="nextStep(3)">
            {{ __('messages.continuar_pagamento') }} <i class="fa fa-arrow-right ms-2"></i>
        </button>
    </div>
</div>

<div class="modal fade" id="saveAddressModal" tabindex="-1" aria-labelledby="saveAddressModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4">
            <div class="modal-body p-4 p-md-5 text-center">
                <i class="fa-solid fa-location-dot fs-2 mb-3"></i>
                <h5 id="saveAddressModalTitle" class="fw-bold">Salvar este endereço?</h5>
                <p class="text-muted">Você pode salvar este endereço para as próximas compras ou utilizá-lo somente neste pedido.</p>
                <div class="d-flex flex-wrap gap-2 justify-content-center mt-4">
                    <button type="button" class="btn btn-outline-dark px-4" data-bs-dismiss="modal">Revisar</button>
                    <button type="button" class="btn btn-outline-dark px-4" id="continueWithoutSavingAddress">Continuar sem salvar</button>
                    <button type="button" class="btn btn-dark px-4" id="confirmSaveAddress">Sim, salvar e continuar</button>
                </div>
            </div>
        </div>
    </div>
</div>
