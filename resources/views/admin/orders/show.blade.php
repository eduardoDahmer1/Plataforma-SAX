@extends('layout.admin')

@push('styles')
<link href="{{ asset('css/admin-commerce.css') }}?v={{ file_exists(public_path('css/admin-commerce.css')) ? filemtime(public_path('css/admin-commerce.css')) : time() }}" rel="stylesheet">
@endpush

@section('content')

<div class="commerce-admin commerce-order-show">
<x-admin.card>
    <x-admin.alert />

    @php
        $orderStatusClass = match ($order->status) {
            'completed' => 'is-success',
            'canceled' => 'is-danger',
            'processing', 'shipped' => 'is-neutral',
            default => 'is-warning',
        };
        $paymentStatusClass = match ($order->payment_status) {
            'paid' => 'is-success',
            'failed' => 'is-danger',
            'refunded' => 'is-neutral',
            default => 'is-warning',
        };
        $orderActionTone = match ($order->status) {
            'completed' => 'commerce-btn--success',
            'canceled' => 'commerce-btn--danger',
            default => 'commerce-btn--dark',
        };
        $paymentActionTone = match ($order->payment_status) {
            'paid' => 'commerce-btn--success',
            'failed' => 'commerce-btn--danger',
            default => 'commerce-btn--dark',
        };
        $orderItemsCount = $order->items->sum('quantity');
        $financeMessage = sprintf(
            'Hola, ¿qué tal? Necesito que confirmen el pago del pedido #%s, por el valor de %s. Fecha del pedido: %s. Por favor, confirmen si el valor fue acreditado.',
            $order->order_number ?: $order->id,
            order_money($order, $order->total),
            $order->created_at->format('d/m/Y \a \l\a\s H:i')
        );
        $financeWhatsappUrl = 'https://wa.me/595993288327?text=' . rawurlencode($financeMessage);
    @endphp

    <a href="{{ route('admin.orders.index') }}" class="commerce-back-link">
        <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>{{ __('messages.voltar_pedidos_btn') }}
    </a>

    <header class="commerce-order-hero">
        <div class="commerce-order-hero__identity">
            <span class="commerce-eyebrow">Pedido</span>
            <h1>#{{ $order->order_number ?? $order->id }}</h1>
            <p><i class="fa-regular fa-calendar me-1"></i>{{ $order->created_at->format('d/m/Y H:i') }}</p>
        </div>
        <div class="commerce-order-hero__metric">
            <span>Cliente</span>
            <strong>{{ trim(($order->name ?? '').' '.($order->surname ?? '')) ?: ($order->user->name ?? '—') }}</strong>
            <small>{{ $order->email }}</small>
        </div>
        <div class="commerce-order-hero__metric">
            <span>Total do pedido</span>
            <strong class="commerce-order-hero__total">{{ order_money($order, $order->total) }}</strong>
            <small>{{ $orderItemsCount }} {{ $orderItemsCount === 1 ? 'item' : 'itens' }}</small>
        </div>
        <div class="commerce-order-hero__metric">
            <span>Status do pedido</span>
            <strong class="commerce-status {{ $orderStatusClass }}"><i class="fa-solid fa-circle" aria-hidden="true"></i>{{ __('messages.status_' . $order->status) }}</strong>
        </div>
        <div class="commerce-order-hero__metric">
            <span>Status do pagamento</span>
            <strong class="commerce-status {{ $paymentStatusClass }}"><i class="fa-solid fa-circle" aria-hidden="true"></i>{{ __('messages.payment_status_' . $order->payment_status) }}</strong>
        </div>
    </header>

    <div class="row g-4">
        {{-- Coluna Principal --}}
        <div class="col-lg-8 order-2 order-lg-1">
            
        <section class="commerce-panel commerce-order-products mb-4 bg-white p-3 p-lg-4">
            <h6 class="fw-bold text-uppercase tracking-wider mb-4 pb-2 border-bottom">
                <i class="fa fa-shopping-bag me-2"></i>{{ __('messages.produtos_seccao') }}
            </h6>
            
            @if ($order->items->count())
                <div class="table-responsive desktop-table">
                    <table class="table align-middle">
                        <thead class="x-small text-secondary text-uppercase">
                            <tr>
                                <th class="border-0 ps-0" style="width: 80px;"></th>
                                <th class="border-0">{{ __('messages.descricao_col') }}</th>
                                <th class="border-0 text-center">{{ __('messages.quantidade_col') }}</th>
                                <th class="border-0 text-end">Preço unitário</th>
                                <th class="border-0 text-end pe-0">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($order->items as $item)
                                @php $product = $item->product; @endphp
                                <tr class="border-bottom">
                                    <td class="py-3 ps-0">
                                        @if($product)
                                            <img src="{{ $product->photo_url }}" alt="{{ $item->name }}" class="img-thumbnail" style="width: 60px; height: 60px; object-fit: cover;">
                                        @else
                                            <div class="bg-light d-flex align-items-center justify-content-center" style="width: 60px; height: 60px;">
                                                <i class="fa fa-image text-muted"></i>
                                            </div>
                                        @endif
                                    </td>
                                    <td class="py-3">
                                        <span class="d-block fw-bold text-dark">{{ $item->name ?? ($product->name ?? 'Produto') }}</span>
                                        <span class="x-small text-muted">SKU: {{ $item->sku ?? ($product->sku ?? '-') }}</span>
                                        @if($product && $product->color) <span class="badge bg-secondary x-small ms-1">{{ $product->color }}</span> @endif
                                    </td>
                                    <td class="py-3 text-center text-secondary">{{ $item->quantity }}</td>
                                    <td class="py-3 text-end text-secondary">{{ order_money($order, $item->price) }}</td>
                                    <td class="py-3 text-end pe-0 fw-bold text-dark">
                                        {{ order_money($order, $item->quantity * $item->price) }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="mobile-view">
                    @foreach ($order->items as $item)
                        @php $product = $item->product; @endphp
                        <div class="mobile-card-item border-bottom pb-3 mb-3">
                            <div class="d-flex align-items-start gap-3">
                                @if($product)
                                    <img src="{{ $product->photo_url }}" class="rounded" style="width: 50px; height: 50px; object-fit: cover;">
                                @endif
                                <div class="flex-grow-1">
                                    <div class="d-flex justify-content-between">
                                        <span class="fw-bold text-dark">{{ $item->name ?? ($product->name ?? 'Produto') }}</span>
                                        <span class="fw-bold">{{ order_money($order, $item->quantity * $item->price) }}</span>
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center mt-1">
                                        <span class="x-small text-muted">Qtd: {{ $item->quantity }}</span>
                                        <span class="x-small text-muted">Unitário: {{ order_money($order, $item->price) }}</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @else
                <p class="text-muted small">{{ __('messages.sem_items_registrados') }}</p>
            @endif
        </section>

            {{-- Logística --}}
            <section class="commerce-panel bg-white p-3 p-lg-4">
                <h6 class="x-small fw-bold text-uppercase tracking-wider mb-4 pb-2 border-bottom">
                    <i class="fa fa-truck me-2"></i>{{ __('messages.logistica_entrega_seccao') }}
                </h6>
                <div class="row g-4">
                    <div class="col-md-7">
                        <label class="x-small text-secondary text-uppercase fw-bold d-block mb-2">{{ __('messages.destino_label') }}</label>
                        <div class="bg-light p-3 border-start border-dark border-3 rounded-end">
                            @if ($order->shipping == 3)
                                <p class="mb-0 small fw-bold text-uppercase"><i class="fa fa-store me-2 text-primary"></i>{{ __('messages.retiro_loja_label') }}</p>
                                <span class="x-small text-muted d-block mt-1">
                                    {{ $order->store == 1 ? 'SAX Ciudad del Este' : ($order->store == 2 ? 'SAX Asunción' : 'Loja ID: ' . $order->store) }}
                                </span>
                            @else
                                <div class="small">
                                    <p class="mb-1 fw-bold text-dark">{{ $order->street ?? '-' }}, {{ $order->number ?? '' }}</p>
                                    @if($order->complement)
                                        <p class="mb-1 text-secondary small italic">{{ $order->complement }}</p>
                                    @endif
                                    <p class="mb-1">{{ $order->district ?? '-' }}</p>
                                    <p class="mb-0 text-muted text-uppercase tracking-tighter" style="font-size: 10px;">
                                        {{ $order->city ?? '-' }} / {{ $order->state ?? '-' }} — {{ \App\Support\CountrySupport::name($order->country ?: 'PY') }}
                                    </p>
                                    <p class="mt-2 mb-0 badge bg-dark-subtle text-dark fw-normal">CEP: {{ $order->cep ?? '-' }}</p>
                                </div>
                            @endif
                        </div>
                    </div>
                    <div class="col-md-5">
                        <label class="x-small text-secondary text-uppercase fw-bold d-block mb-2">{{ __('messages.observacoes_label') }}</label>
                        <div class="p-3 bg-white border border-dashed text-muted italic small rounded">
                            {{ $order->observations ?: __('messages.sem_notas_adicionais') }}
                        </div>
                    </div>
                </div>
            </section>

            {{-- Atualizações publicadas pela equipe --}}
            <section class="commerce-panel mt-4 bg-white p-3 p-lg-4">
                <div class="d-flex flex-column flex-md-row justify-content-between gap-2 mb-4 pb-3 border-bottom">
                    <div>
                        <h6 class="fw-bold text-uppercase tracking-wider mb-1">
                            <i class="fa-regular fa-message me-2"></i>{{ __('messages.order_notes_admin_title') }}
                        </h6>
                        <p class="small text-secondary mb-0">{{ __('messages.order_notes_admin_subtitle') }}</p>
                    </div>
                    <span class="badge bg-dark align-self-start px-3 py-2">
                        {{ $order->orderNotes->count() }}
                    </span>
                </div>

                <form action="{{ route('admin.orders.notes.store', $order) }}" method="POST" id="order-note-form" class="mb-4">
                    @csrf
                    <div class="row g-3 align-items-end">
                        <div class="col-lg-8">
                            <label for="order-note-type" class="x-small text-secondary text-uppercase fw-bold mb-2 d-block">
                                {{ __('messages.order_notes_select_label') }}
                            </label>
                            <select id="order-note-type" name="note_type"
                                    class="form-select rounded-1 @error('note_type') is-invalid @enderror" required>
                                <option value="">{{ __('messages.order_notes_select_placeholder') }}</option>
                                @foreach ($orderNotePresets as $type => $label)
                                    <option value="{{ $type }}" @selected(old('note_type') === $type)>{{ $label }}</option>
                                @endforeach
                                <option value="other" @selected(old('note_type') === 'other')>{{ __('messages.order_notes_other') }}</option>
                            </select>
                            @error('note_type')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-lg-4">
                            <button type="submit" class="btn btn-dark w-100 rounded-1 text-uppercase fw-bold tracking-wider py-2">
                                <i class="fa-solid fa-paper-plane me-2"></i>{{ __('messages.order_notes_publish') }}
                            </button>
                        </div>
                        <div class="col-12" id="order-note-custom-wrapper" @if(old('note_type') !== 'other') hidden @endif>
                            <label for="order-note-custom" class="x-small text-secondary text-uppercase fw-bold mb-2 d-block">
                                {{ __('messages.order_notes_custom_label') }}
                            </label>
                            <textarea id="order-note-custom" name="note_custom" rows="4" maxlength="1000"
                                      class="form-control rounded-1 @error('note_custom') is-invalid @enderror"
                                      placeholder="{{ __('messages.order_notes_custom_placeholder') }}">{{ old('note_custom') }}</textarea>
                            @error('note_custom')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>
                </form>

                <h6 class="x-small fw-bold text-uppercase tracking-wider mb-3">{{ __('messages.order_notes_history') }}</h6>
                <div class="d-grid gap-2">
                    @forelse ($order->orderNotes as $note)
                        <article class="border-start border-dark border-3 bg-light px-3 py-3 rounded-end">
                            <p class="small text-dark mb-2" style="white-space: pre-line;">{{ $note->displayMessage() }}</p>
                            <div class="d-flex flex-wrap gap-2 text-secondary" style="font-size: 11px;">
                                <span><i class="fa-regular fa-user me-1"></i>{{ __('messages.order_notes_published_by', ['name' => $note->author?->name ?: 'SAX']) }}</span>
                                <span aria-hidden="true">•</span>
                                <time datetime="{{ $note->created_at->toIso8601String() }}">
                                    <i class="fa-regular fa-clock me-1"></i>{{ $note->created_at->format('d/m/Y H:i') }}
                                </time>
                            </div>
                        </article>
                    @empty
                        <div class="border border-dashed p-3 text-secondary small rounded-1">
                            {{ __('messages.order_notes_empty') }}
                        </div>
                    @endforelse
                </div>
            </section>
        </div>

        {{-- Coluna Lateral --}}
        <div class="col-lg-4 order-1 order-lg-2 commerce-action-rail">
            <div class="sticky-top" style="top: 20px;">
                
                {{-- Gestão de Status --}}
                @if($order->payment_status === 'failed' && $order->payment_response_message)
                    <div class="alert alert-danger mb-4">
                        <strong class="d-block mb-1"><i class="fa fa-circle-exclamation me-1"></i>Por que o pagamento falhou</strong>
                        {{ $order->payment_response_message }}
                        @if($order->payment_response_code)<small class="d-block mt-1">Retorno Bancard: {{ $order->payment_response_code }}</small>@endif
                    </div>
                @endif
                <div class="commerce-action-card mb-4">
                    <div class="commerce-action-card__heading">
                        <span><i class="fa-solid fa-bolt" aria-hidden="true"></i></span>
                        <div><h6>{{ __('messages.gestao_pedido_card') }}</h6><p>Atualize cada etapa com clareza.</p></div>
                    </div>
                    
                    {{-- Form 1: Status do Pedido --}}
                    <div class="commerce-action-card__forms">
                        <form action="{{ route('admin.orders.update', $order->id) }}" method="POST" class="commerce-status-form">
                            @csrf
                            @method('PUT')
                            <div class="commerce-status-form__fields">
                                <label class="x-small text-secondary text-uppercase fw-bold d-block">{{ __('messages.status_pedido_label') }}</label>
                                <select name="status" class="form-select" data-commerce-tone-select="order">
                                    @foreach (['pending', 'processing', 'shipped', 'completed', 'canceled'] as $statusKey)
                                        <option value="{{ $statusKey }}" {{ $order->status === $statusKey ? 'selected' : '' }}>
                                            {{ __('messages.status_' . $statusKey) }}
                                        </option>
                                    @endforeach
                                </select>
                                <button type="submit" class="btn commerce-btn {{ $orderActionTone }} w-100 text-uppercase fw-bold tracking-wider" data-commerce-tone-button="order">
                                    <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                                    {{ __('messages.actualizar_estado_btn') }}
                                </button>
                            </div>
                        </form>

                        {{-- Form 2: Status do Pagamento --}}
                        <form action="{{ route('admin.orders.update', $order->id) }}" method="POST" class="commerce-status-form">
                            @csrf
                            @method('PUT')
                            <div class="commerce-status-form__fields">
                                <label class="x-small text-secondary text-uppercase fw-bold d-block">{{ __('messages.status_pagamento_label') }}</label>
                                <select name="payment_status" class="form-select" data-commerce-tone-select="payment">
                                    @foreach (['pending', 'paid', 'failed', 'refunded'] as $payStatus)
                                        <option value="{{ $payStatus }}" {{ $order->payment_status === $payStatus ? 'selected' : '' }}>
                                            {{ __('messages.payment_status_' . $payStatus) }}
                                        </option>
                                    @endforeach
                                </select>
                                <button type="submit" class="btn commerce-btn {{ $paymentActionTone }} w-100 text-uppercase fw-bold tracking-wider" data-commerce-tone-button="payment">
                                    <i class="fa-regular fa-credit-card" aria-hidden="true"></i>
                                    {{ __('messages.actualizar_pagamento_btn') }}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                @if ($order->shipping_provider === 'dhl')
                    @php
                        $nextShippingDay = now()->addDay();
                        while ($nextShippingDay->isWeekend()) $nextShippingDay->addDay();
                        $dhlEnvironment = $dhlConfig['environment'] ?? 'sandbox';
                        $dhlStatusLabels = [
                            'created' => 'Guia criada / aguardando coleta',
                            'picked_up' => 'Coletado pela DHL',
                            'in_transit' => 'Em trânsito',
                            'out_for_delivery' => 'Saiu para entrega',
                            'delivered' => 'Entregue',
                            'exception' => 'Exceção no transporte',
                            'returned' => 'Em devolução',
                        ];
                        $dhlMissingCustoms = $order->items->filter(fn ($item) => blank($item->shipping_hs_code ?: $item->product?->shipping_hs_code)
                            || blank($item->shipping_customs_description ?: $item->product?->shipping_customs_description));
                        $dhlDangerous = $order->items->filter(fn ($item) => (bool) ($item->shipping_is_dangerous_goods ?: $item->product?->shipping_is_dangerous_goods));
                    @endphp
                    <div class="commerce-side-card mb-4 border border-warning">
                        <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                            <div>
                                <h6 class="x-small fw-bold text-uppercase tracking-wider mb-1"><i class="fa-solid fa-plane-departure me-1"></i>Expedição DHL</h6>
                                <p class="small text-secondary mb-0">Guia, etiqueta, fatura, packing list, coleta e rastreamento.</p>
                            </div>
                            <span class="badge {{ $dhlEnvironment === 'production' ? 'bg-danger' : 'bg-warning text-dark' }} text-uppercase">{{ $dhlEnvironment }}</span>
                        </div>

                        @if (! $order->hasDhlShipment())
                            @if (! $order->isPaid())
                                <div class="alert alert-secondary small py-2"><i class="fa-solid fa-lock me-1"></i>Confirme o pagamento para liberar a geração da guia.</div>
                            @endif
                            @if ($dhlMissingCustoms->isNotEmpty())
                                <div class="alert alert-warning small py-2">{{ $dhlMissingCustoms->count() }} item(ns) ainda sem código HS ou descrição aduaneira em inglês.</div>
                            @endif
                            @if ($dhlDangerous->isNotEmpty())
                                <div class="alert alert-danger small py-2">Há produto restrito/DG. A geração automática fica bloqueada até a DHL informar os códigos aplicáveis.</div>
                            @endif

                            <form action="{{ route('admin.orders.dhl.shipment.store', $order) }}" method="POST"
                                  onsubmit="if (!confirm('Esta ação criará uma guia no ambiente {{ $dhlEnvironment }} da DHL. Confirma?')) return false; this.querySelector('button[type=submit]').disabled = true; return true;">
                                @csrf
                                <div class="row g-2">
                                    <div class="col-4">
                                        <label class="x-small fw-bold text-uppercase" for="dhl-product-code">Produto</label>
                                        <input id="dhl-product-code" class="form-control form-control-sm text-uppercase" name="product_code" maxlength="3" value="{{ old('product_code', $order->shipping_service_code ?: 'P') }}" required>
                                    </div>
                                    <div class="col-5">
                                        <label class="x-small fw-bold text-uppercase" for="dhl-date">Data</label>
                                        <input id="dhl-date" type="date" class="form-control form-control-sm" name="planned_shipping_date" min="{{ now()->toDateString() }}" value="{{ old('planned_shipping_date', $nextShippingDay->toDateString()) }}" required>
                                    </div>
                                    <div class="col-3">
                                        <label class="x-small fw-bold text-uppercase" for="dhl-time">Hora</label>
                                        <input id="dhl-time" type="time" class="form-control form-control-sm" name="planned_shipping_time" value="{{ old('planned_shipping_time', '10:00') }}" required>
                                    </div>
                                    <div class="col-12">
                                        <div class="form-check form-switch">
                                            <input type="hidden" name="request_pickup" value="0">
                                            <input class="form-check-input" type="checkbox" name="request_pickup" value="1" id="dhl-pickup" @checked(old('request_pickup', '1'))>
                                            <label class="form-check-label small fw-bold" for="dhl-pickup">Solicitar coleta neste envio</label>
                                        </div>
                                    </div>
                                    <div class="col-4">
                                        <label class="x-small fw-bold text-uppercase" for="dhl-close-time">Fechamento</label>
                                        <input id="dhl-close-time" type="time" class="form-control form-control-sm" name="pickup_close_time" value="{{ old('pickup_close_time', '16:00') }}">
                                    </div>
                                    <div class="col-8">
                                        <label class="x-small fw-bold text-uppercase" for="dhl-location">Local da coleta</label>
                                        <input id="dhl-location" class="form-control form-control-sm" name="pickup_location" maxlength="80" value="{{ old('pickup_location', 'Recepção da SAX') }}">
                                    </div>
                                </div>
                                <button type="submit" class="btn btn-warning w-100 mt-3 text-uppercase fw-bold" @disabled(! $order->isPaid() || $dhlMissingCustoms->isNotEmpty() || $dhlDangerous->isNotEmpty())>
                                    <i class="fa-solid fa-barcode me-1"></i>Gerar guia, documentos e coleta
                                </button>
                                <small class="d-block text-secondary mt-2">A ação não tem repetição automática. Em caso de timeout, confira o MyDHL antes de tentar novamente.</small>
                            </form>
                        @else
                            <div class="p-3 bg-light border rounded mb-3">
                                <span class="x-small text-secondary text-uppercase d-block">AWB / código de rastreio</span>
                                <strong class="fs-5">{{ $order->dhl_tracking_number }}</strong>
                                <span class="badge bg-dark ms-1">{{ $dhlStatusLabels[$order->dhl_shipment_status] ?? $order->dhl_shipment_status }}</span>
                                @if($order->dhl_dispatch_confirmation_number)
                                    <small class="d-block text-secondary mt-1">Coleta: {{ $order->dhl_dispatch_confirmation_number }}</small>
                                @endif
                            </div>
                            @if(is_array($order->dhl_warnings) && $order->dhl_warnings !== [])
                                <div class="alert alert-warning small py-2" role="alert">
                                    <strong class="d-block mb-1"><i class="fa-solid fa-triangle-exclamation me-1"></i>Avisos da DHL</strong>
                                    @foreach($order->dhl_warnings as $warning)
                                        <span class="d-block">{{ $warning }}</span>
                                    @endforeach
                                </div>
                            @endif
                            <div class="d-grid gap-2 mb-3">
                                <form action="{{ route('admin.orders.dhl.track', $order) }}" method="POST">@csrf<button class="btn btn-outline-dark w-100" type="submit"><i class="fa-solid fa-rotate me-1"></i>Atualizar rastreamento</button></form>
                                @if($order->dhl_shipment_status === 'delivered')
                                    <form action="{{ route('admin.orders.dhl.proof-of-delivery', $order) }}" method="POST">@csrf<button class="btn btn-outline-dark w-100" type="submit"><i class="fa-solid fa-file-signature me-1"></i>Baixar comprovante de entrega</button></form>
                                @endif
                                @if($order->dhl_tracking_url)<a class="btn btn-outline-dark" target="_blank" rel="noopener" href="{{ $order->dhl_tracking_url }}"><i class="fa-solid fa-arrow-up-right-from-square me-1"></i>Abrir rastreio DHL</a>@endif
                                @if($order->dhl_odd_url)<a class="btn btn-outline-dark" target="_blank" rel="noopener" href="{{ $order->dhl_odd_url }}">Opções de entrega (ODD)</a>@endif
                            </div>
                            @if(is_array($order->dhl_documents) && $order->dhl_documents !== [])
                                <div class="list-group mb-3">
                                    @foreach($order->dhl_documents as $documentIndex => $document)
                                        <a class="list-group-item list-group-item-action d-flex justify-content-between" href="{{ route('admin.orders.dhl.documents.show', [$order, $documentIndex]) }}">
                                            <span><i class="fa-regular fa-file-pdf me-1"></i>{{ $document['name'] ?? 'Documento DHL' }}</span><small>{{ $document['format'] ?? '' }}</small>
                                        </a>
                                    @endforeach
                                </div>
                            @endif
                            @if(is_array($order->dhl_tracking_events) && $order->dhl_tracking_events !== [])
                                <div class="small">
                                    @foreach(array_slice($order->dhl_tracking_events, 0, 4) as $event)
                                        <div class="border-start border-2 ps-2 pb-2">
                                            <strong>{{ $event['description'] ?: $event['type_code'] }}</strong>
                                            <small class="d-block text-secondary">{{ $event['location'] }} @if($event['occurred_at'])· {{ \Carbon\Carbon::parse($event['occurred_at'])->setTimezone(config('app.timezone'))->format('d/m/Y H:i') }}@endif</small>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        @endif
                    </div>
                @endif

                <div class="commerce-side-card commerce-finance-confirmation mb-4 {{ $order->payment_status === 'paid' ? 'is-ready' : 'is-locked' }}">
                    <h6 class="x-small fw-bold text-uppercase tracking-wider mb-2">
                        <i class="fa-brands fa-whatsapp me-1"></i>Confirmação do financeiro
                    </h6>
                    <p class="small text-secondary mb-3">
                        @if ($order->payment_status === 'paid')
                            Envie ao Sax Financiero a data e o valor deste pedido para confirmar o crédito.
                        @else
                            Marque o pagamento como <strong>Pago</strong> e salve para liberar o envio ao financeiro.
                        @endif
                    </p>
                    @if ($order->payment_status === 'paid')
                        <a href="{{ $financeWhatsappUrl }}" target="_blank" rel="noopener" class="btn commerce-btn commerce-btn--success w-100 fw-bold text-uppercase">
                            <i class="fa-brands fa-whatsapp"></i> Enviar ao financeiro
                        </a>
                        <small class="d-block text-secondary mt-2 text-center">Sax Financiero · +595 993 288327</small>
                    @else
                        <button type="button" class="btn btn-secondary w-100 fw-bold text-uppercase" disabled aria-disabled="true">
                            <i class="fa-solid fa-lock"></i> Aguardando pagamento
                        </button>
                    @endif
                </div>

                @if(
                    request()->user()?->isMasterAdmin()
                    && $order->payment_method === 'rendix_pix'
                    && $order->payment_status === 'paid'
                    && $rendixRefundTransaction
                )
                    <div class="commerce-side-card commerce-side-card--danger mb-4">
                        @if ($order->refund_request_status === 'pending')
                            @php
                                $refundReasonLabels = [
                                    'changed_mind' => __('messages.rendix_refund_reason_changed_mind'),
                                    'duplicate' => __('messages.rendix_refund_reason_duplicate'),
                                    'wrong_data' => __('messages.rendix_refund_reason_wrong_data'),
                                    'delivery' => __('messages.rendix_refund_reason_delivery'),
                                    'other' => __('messages.rendix_refund_reason_other'),
                                ];
                            @endphp
                            <div class="alert alert-warning rounded-1 mb-3">
                                <strong class="d-block mb-1"><i class="fa-solid fa-bell me-1"></i>{{ __('messages.rendix_refund_request_admin_pending') }}</strong>
                                <span class="d-block small">
                                    {{ __('messages.rendix_refund_request_reason') }}:
                                    {{ $refundReasonLabels[$order->refund_request_reason] ?? $order->refund_request_reason }}
                                </span>
                                @if ($order->refund_requested_at)
                                    <span class="d-block x-small text-secondary mt-1">{{ __('messages.rendix_refund_request_requested_at') }} {{ $order->refund_requested_at->format('d/m/Y H:i') }}</span>
                                @endif
                                @if ($order->refund_request_details)
                                    <p class="small mb-0 mt-2" style="white-space:pre-line">{{ $order->refund_request_details }}</p>
                                @endif
                            </div>
                        @endif
                        <h6 class="x-small fw-bold text-uppercase tracking-wider mb-2 text-danger">
                            <i class="fa-solid fa-rotate-left me-1"></i>{{ __('messages.rendix_refund_card_title') }}
                        </h6>
                        <p class="small text-secondary mb-2">{{ __('messages.rendix_refund_card_description') }}</p>
                        <div class="d-flex justify-content-between small border-top border-bottom py-2 mb-3">
                            <span>{{ __('messages.rendix_refund_amount') }}</span>
                            <strong>US$ {{ number_format((float) $rendixRefundTransaction->foreign_amount, 2, ',', '.') }}</strong>
                        </div>
                        <form action="{{ route('admin.orders.rendix-refund', $order) }}" method="POST"
                              onsubmit='if (!confirm(@js(__("messages.rendix_refund_confirm")))) return false; this.querySelector("button[type=submit]").disabled = true; return true;'>
                            @csrf
                            <button type="submit" class="btn btn-danger w-100 text-uppercase fw-bold tracking-wider py-2">
                                {{ __('messages.rendix_refund_action') }}
                            </button>
                        </form>
                        <small class="d-block text-secondary mt-2">{{ __('messages.rendix_refund_irreversible_notice') }}</small>
                    </div>
                @endif

                @if ($order->paymentProofs->isNotEmpty())
                    <div class="commerce-side-card mb-4">
                        <h6 class="x-small fw-bold text-uppercase tracking-wider mb-2">
                            <i class="fa-solid fa-file-shield me-1"></i>Comprovantes do cliente
                        </h6>
                        <p class="small text-secondary mb-3">{{ $order->paymentProofs->count() }} arquivo(s) enviado(s). Clique para abrir com acesso protegido.</p>
                        <div class="commerce-payment-proofs">
                            @foreach ($order->paymentProofs as $proof)
                                <div class="commerce-payment-proof-item">
                                    <a href="{{ route('payment-proofs.show', $proof) }}"
                                       class="commerce-payment-proof"
                                       data-bs-toggle="modal"
                                       data-bs-target="#paymentProofPreviewModal"
                                       data-payment-proof-preview="{{ route('payment-proofs.show', $proof) }}"
                                       data-payment-proof-download="{{ route('payment-proofs.download', $proof) }}"
                                       data-payment-proof-name="{{ $proof->original_name }}"
                                       data-payment-proof-type="{{ $proof->isImage() ? 'image' : 'pdf' }}"
                                       aria-label="Visualizar: {{ $proof->original_name }}">
                                        @if ($proof->isImage())
                                            <img src="{{ route('payment-proofs.show', $proof) }}" alt="{{ $proof->original_name }}">
                                        @else
                                            <span><i class="fa-solid fa-file-pdf"></i></span>
                                        @endif
                                        <div>
                                            <strong>{{ $proof->original_name }}</strong>
                                            <small>{{ number_format($proof->size / 1024, 0, ',', '.') }} KB · {{ $proof->created_at->format('d/m/Y H:i') }}</small>
                                        </div>
                                        <i class="fa-regular fa-eye" aria-hidden="true"></i>
                                    </a>
                                    <a href="{{ route('payment-proofs.download', $proof) }}" class="commerce-payment-proof-download">
                                        <i class="fa-solid fa-download" aria-hidden="true"></i> Baixar arquivo
                                    </a>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                {{-- Comprador --}}
                <div class="commerce-side-card mb-4">
                    <h6 class="x-small fw-bold text-uppercase tracking-wider mb-3 pb-2 border-bottom">{{ __('messages.comprador_card') }}</h6>
                    
                    <div class="mb-3">
                        @if($order->user)
                            <a href="{{ route('admin.clients.show', $order->user->id) }}"
                               class="d-inline-flex align-items-center gap-2 fw-bold text-dark text-decoration-none"
                               title="Abrir perfil administrativo do cliente">
                                <span>{{ $order->name }} {{ $order->surname }}</span>
                                <i class="fa-solid fa-arrow-up-right-from-square x-small text-primary"></i>
                            </a>
                        @else
                            <span class="d-block fw-bold text-dark">{{ $order->name }} {{ $order->surname }}</span>
                        @endif

                        <a href="mailto:{{ $order->email }}" class="d-block small text-primary text-decoration-none mt-1">
                            <i class="fa fa-envelope me-1"></i>{{ $order->email }}
                        </a>

                        @if($order->user)
                            <a href="{{ route('admin.clients.show', $order->user->id) }}"
                               class="btn btn-outline-dark btn-sm w-100 mt-3 fw-bold text-uppercase">
                                <i class="fa-regular fa-user me-2"></i>Ver perfil do cliente
                            </a>
                        @endif
                        
                        @if($order->phone)
                            @php
                                // Prefijo del telefono del perfil del usuario (55=BR, 595=PY). 595 por defecto
                                $ddi = $order->phone_country ?: optional($order->user)->phone_country ?: '595';
                                $whatsapp = $ddi . preg_replace('/\D/', '', $order->phone);
                            @endphp
                            <a href="https://wa.me/{{ $whatsapp }}" target="_blank" class="btn commerce-btn commerce-btn--success btn-sm w-100 mt-3 fw-bold">
                                <i class="fab fa-whatsapp me-2"></i>{{ $order->phone }}
                            </a>
                        @endif
                    </div>

                    <div class="x-small border-top pt-3 mt-2 text-secondary">
                        <p class="mb-1">Data de nascimento: <span class="text-dark fw-bold">{{ $order->birth_date?->format('d/m/Y') ?? 'Não informado' }}</span></p>
                        <p class="mb-1">Documento: <span class="text-dark fw-bold">{{ $order->document ?? '-' }}</span></p>

                        @if($order->user && $order->user->country)
                            <p class="mb-1">País: <span class="text-dark">{{ \App\Support\CountrySupport::name($order->user->country) }}</span></p>
                        @endif

                        @if($order->user && $order->user->additional_info)
                            <div class="mt-2 p-2 bg-light border">
                                <span class="d-block fw-bold mb-1">Informações Adicionais:</span>
                                <span class="text-dark">{{ $order->user->additional_info }}</span>
                            </div>
                        @endif

                        @if($order->user && $order->user->created_at)
                            <p class="mt-2 mb-0">Cliente desde: {{ $order->user->created_at->format('d/m/Y') }}</p>
                        @endif
                    </div>
                </div>

                {{-- Recibo --}}
                @if ($order->receipt && $order->payment_status === 'paid')
                <div class="commerce-side-card mb-4">
                    <h6 class="x-small fw-bold text-uppercase tracking-wider mb-3 pb-2 border-bottom">{{ __('messages.recibo_de_compra') }}</h6>
                    <p class="x-small text-secondary mb-3">
                        {{ $order->receipt->receipt_number }} &mdash; {{ $order->receipt->issued_at->format('d/m/Y') }}
                    </p>
                    <a href="{{ route('receipts.show', $order->receipt) }}" class="btn btn-dark btn-sm w-100 fw-bold text-uppercase mb-2">
                        {{ __('messages.ver_recibo') }}
                    </a>
                    @if ($order->receipt->pdf_path && \Storage::exists($order->receipt->pdf_path))
                    <a href="{{ route('receipts.download', $order->receipt) }}" class="btn btn-outline-dark btn-sm w-100 fw-bold text-uppercase">
                        {{ __('messages.descargar_pdf') }}
                    </a>
                    @endif
                </div>
                @endif

                {{-- Financeiro --}}
                @php
                    $subtotal = $order->items->sum(fn ($item) => $item->price * $item->quantity);
                    $descontoPedido = (float) ($order->discount ?? 0);
                    $moedaPedido = trim((string) ($order->currency_sign ?? '')) ?: 'US$';
                    $cotacaoPedido = (float) ($order->currency_value ?? 1) ?: 1;
                @endphp

                <div class="commerce-finance-card p-4 bg-dark text-white">
                    <div class="d-flex justify-content-between align-items-center mb-4 border-bottom border-secondary pb-2">
                        <h6 class="x-small fw-bold text-uppercase tracking-wider mb-0">{{ __('messages.pagamento_titulo') }}</h6>
                        {{-- Moeda travada no fechamento do pedido: é o que o cliente viu e pagou. --}}
                        <span class="x-small fw-bold px-2 py-1 bg-light text-dark rounded" title="{{ __('messages.pedido_moeda_ajuda') }}">
                            {{ $moedaPedido }}
                        </span>
                    </div>

                    <div class="d-flex justify-content-between mb-2">
                        <span class="x-small text-secondary text-uppercase">{{ __('messages.metodo') }}</span>
                        <span class="x-small fw-bold px-2 py-1 bg-secondary rounded">{{ strtoupper($order->payment_method) }}</span>
                    </div>

                    <div class="d-flex justify-content-between mb-2 mt-3">
                        <span class="x-small text-secondary text-uppercase">{{ __('messages.subtotal') }}</span>
                        <span class="small fw-bold">{{ order_money($order, $subtotal) }}</span>
                    </div>

                    @if ($descontoPedido > 0)
                        <div class="d-flex justify-content-between mb-2">
                            <span class="x-small text-uppercase" style="color:#7fd18f;">
                                {{ __('messages.desconto') }}
                                @if ($order->cupon)
                                    <span class="badge bg-light text-dark ms-1">{{ $order->cupon->codigo }}</span>
                                @endif
                            </span>
                            <span class="small fw-bold" style="color:#7fd18f;">- {{ order_money($order, $descontoPedido) }}</span>
                        </div>

                        @if ($order->cupon)
                            <div class="x-small text-secondary mb-2 ps-1">
                                {{ $order->cupon->rotuloDesconto() }} · {{ $order->cupon->rotuloEscopo() }}
                            </div>
                        @endif
                    @endif

                    <div class="d-flex justify-content-between mb-2">
                        <span class="x-small text-secondary text-uppercase">{{ __('messages.frete') }}</span>
                        <span class="small fw-bold">{{ ($order->shipping_provider === 'manual' || $order->delivery_method === 'manual_arrangement') ? 'A combinar' : order_money($order, $order->shipping_cost ?? 0) }}</span>
                    </div>

                    @if ($order->shipping_provider === 'dhl')
                        <div class="mt-3 p-3 rounded border border-secondary" style="background:rgba(255,255,255,.04);">
                            <div class="d-flex justify-content-between mb-2">
                                <span class="x-small text-secondary text-uppercase">Volumes / peso faturável</span>
                                <strong class="x-small">{{ $order->shipping_package_count }} / {{ number_format((float) $order->shipping_billable_weight_kg, 3, ',', '.') }} kg</strong>
                            </div>
                            <div class="d-flex justify-content-between mb-2">
                                <span class="x-small text-secondary text-uppercase">Frete cobrado / acréscimo aplicado</span>
                                <strong class="x-small">{{ $order->shipping_currency }} {{ number_format((float) $order->shipping_cost, 2, ',', '.') }} / {{ number_format((float) $order->shipping_markup_percent, 2, ',', '.') }}%</strong>
                            </div>
                            @if (is_array($order->shipping_packages))
                                <ul class="x-small text-secondary ps-3 mb-2">
                                    @foreach ($order->shipping_packages as $package)
                                        <li>{{ $package['name'] ?? 'Caixa DHL' }} — {{ $package['item_count'] ?? 0 }} item(ns), {{ number_format((float) ($package['billable_weight'] ?? 0), 3, ',', '.') }} kg faturáveis</li>
                                    @endforeach
                                </ul>
                            @endif
                            <div class="x-small text-secondary">Impostos e taxas de importação não incluídos; responsabilidade do destinatário no destino.</div>
                        </div>
                    @elseif ($order->shipping_provider === 'manual' || $order->delivery_method === 'manual_arrangement')
                        <div class="mt-3 p-3 rounded border border-warning" style="background:rgba(255,193,7,.08);">
                            <div class="fw-bold text-warning mb-1">Envio a combinar com o cliente</div>
                            <div class="x-small text-secondary">O frete não foi incluído nem cobrado neste pedido. Entre em contato com o cliente para definir transportadora, prazo e pagamento do envio.</div>
                        </div>
                    @endif

                    <div class="d-flex justify-content-between mt-4 pt-3 border-top border-secondary">
                        <span class="small text-uppercase fw-bold text-secondary">{{ __('messages.total_final') }}</span>
                        <span class="h4 mb-0 fw-bold text-white">
                            {{ order_money($order, $order->total) }}
                        </span>
                    </div>

                    @if ($order->payment_currency === 'PYG' && $order->payment_amount)
                        <div class="mt-3 p-3 rounded border border-secondary" style="background:rgba(255,255,255,.04);">
                            <div class="d-flex justify-content-between mb-2">
                                <span class="x-small text-secondary text-uppercase">Enviado ao Bancard</span>
                                <strong class="small">G$ {{ number_format((float) $order->payment_amount, 0, ',', '.') }}</strong>
                            </div>
                            <div class="d-flex justify-content-between mb-2">
                                <span class="x-small text-secondary text-uppercase">Cotação USD → PYG</span>
                                <strong class="x-small">G$ {{ number_format((float) $order->payment_exchange_rate, 2, ',', '.') }}</strong>
                            </div>
                            <div class="d-flex justify-content-between">
                                <span class="x-small text-secondary text-uppercase">País do cartão</span>
                                <strong class="x-small">{{ $order->payment_card_country ?: 'Aguardando retorno' }}</strong>
                            </div>
                        </div>
                    @endif

                    {{-- Referência em USD: os valores são gravados na moeda base. --}}
                    @if ($moedaPedido !== 'US$')
                        <div class="text-end x-small text-secondary mt-1">
                            {{ __('messages.pedido_equivale_base', ['valor' => 'US$ ' . number_format($order->total, 2, ',', '.')]) }}
                            · {{ __('messages.pedido_cotacao', [
                                'valor' => $moedaPedido . ' ' . rtrim(rtrim(number_format($cotacaoPedido, 4, ',', '.'), '0'), ','),
                            ]) }}
                        </div>
                    @endif

                    @if ($order->deposit_receipt)
                        @php
                            $legacyProofUrl = asset('storage/' . $order->depositReceiptPath());
                            $legacyProofName = basename($order->depositReceiptPath());
                            $legacyProofIsPdf = \Illuminate\Support\Str::endsWith(strtolower($order->depositReceiptPath()), '.pdf');
                        @endphp
                        <div class="pt-4 mt-4 border-top border-secondary">
                            <label class="x-small fw-bold text-uppercase d-block mb-3 text-secondary text-center">Comprovante</label>
                            <a href="{{ $legacyProofUrl }}"
                               class="d-flex align-items-center justify-content-center border border-secondary p-2 rounded bg-white text-decoration-none"
                               data-bs-toggle="modal"
                               data-bs-target="#paymentProofPreviewModal"
                               data-payment-proof-preview="{{ $legacyProofUrl }}"
                               data-payment-proof-download="{{ $legacyProofUrl }}"
                               data-payment-proof-name="{{ $legacyProofName }}"
                               data-payment-proof-type="{{ $legacyProofIsPdf ? 'pdf' : 'image' }}"
                               aria-label="Visualizar: {{ $legacyProofName }}">
                                @if ($legacyProofIsPdf)
                                    <span class="d-grid text-danger fs-1 py-4"><i class="fa-solid fa-file-pdf"></i></span>
                                @else
                                    <img src="{{ $legacyProofUrl }}" alt="{{ $legacyProofName }}" class="img-fluid d-block mx-auto" style="max-height: 150px;">
                                @endif
                            </a>
                            <a href="{{ $legacyProofUrl }}" download="{{ $legacyProofName }}" class="btn btn-outline-light btn-sm w-100 mt-2 fw-bold">
                                <i class="fa-solid fa-download me-1"></i> Baixar arquivo
                            </a>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</x-admin.card>
</div>

<x-payment-proof-preview-modal />
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const typeField = document.getElementById('order-note-type');
    const customWrapper = document.getElementById('order-note-custom-wrapper');
    const customField = document.getElementById('order-note-custom');

    if (typeField && customWrapper && customField) {
        const updateCustomField = function () {
            const isOther = typeField.value === 'other';
            customWrapper.hidden = !isOther;
            customField.required = isOther;

            if (!isOther) customField.value = '';
        };

        typeField.addEventListener('change', updateCustomField);
        updateCustomField();
    }

    const tones = {
        order: { completed: 'success', canceled: 'danger' },
        payment: { paid: 'success', failed: 'danger' },
    };

    document.querySelectorAll('[data-commerce-tone-select]').forEach(function (select) {
        const kind = select.dataset.commerceToneSelect;
        const button = document.querySelector('[data-commerce-tone-button="' + kind + '"]');
        if (!button) return;

        const updateButtonTone = function () {
            button.classList.remove('commerce-btn--success', 'commerce-btn--danger', 'commerce-btn--dark');
            button.classList.add('commerce-btn--' + (tones[kind]?.[select.value] || 'dark'));
        };

        select.addEventListener('change', updateButtonTone);
        updateButtonTone();
    });
});
</script>
@endpush
