@extends('layout.dashboard')

@section('content')
    <div class="sax-order-details-wrapper">
        @php
            $subtotalPedido = $order->items->sum(fn ($item) => $item->price * $item->quantity);
            $descontoPedido = (float) ($order->discount ?? 0);
            $isPaid = $order->payment_status === 'paid';
            $isCanceled = in_array($order->status, ['canceled', 'cancelled', 'failed'], true);
            $progress = $isCanceled ? 0 : ($isPaid ? 2 : 1);
            if (in_array($order->status, ['processing', 'shipped'], true)) $progress = 3;
            if (in_array($order->status, ['completed', 'delivered'], true)) $progress = 4;
            $isParaguay = $order->shipping == 3 || strtoupper((string) $order->country) === 'PY';
            $catalogAvailable = (bool) ($catalogIntegrationStatus['available'] ?? true);
            $controlledPaymentMethods = ['deposito', 'bancard_v2', 'rendix_pix'];
            $paymentMethodManuallyEnabled = ! in_array((string) $order->payment_method, $controlledPaymentMethods, true)
                || app(\App\Services\StoreControlService::class)->paymentEnabled((string) $order->payment_method);
            $checkoutEnabled = app(\App\Services\StoreControlService::class)->enabled('checkout');
            $activeStockReservation = $order->stockReservations
                ->where('status', 'held')
                ->filter(fn ($reservation) => $reservation->expires_at?->isFuture())
                ->sortByDesc('expires_at')
                ->first();
            $expiredStockReservation = $order->stockReservations
                ->where('status', 'released')
                ->where('release_reason', 'reservation_expired')
                ->sortByDesc('released_at')
                ->first();
            $paymentMethodEnabled = $catalogAvailable && $checkoutEnabled && $paymentMethodManuallyEnabled
                && ($isPaid || $activeStockReservation);
            $rendixRefundableTransaction = $order->paymentTransactions
                ->where('provider', \App\Services\RendixPixService::PROVIDER)
                ->where('status', 'paid')
                ->whereNull('refunded_at')
                ->whereNotNull('external_id')
                ->sortByDesc('id')
                ->first();
            $rendixRefundRequestAvailable = $order->payment_method === \App\Services\RendixPixService::PROVIDER
                && $order->payment_status === 'paid'
                && ! in_array($order->status, ['shipped', 'completed', 'delivered', 'canceled', 'cancelled', 'failed'], true)
                && $rendixRefundableTransaction;
            $rendixRefundReasons = [
                'changed_mind' => __('messages.rendix_refund_reason_changed_mind'),
                'duplicate' => __('messages.rendix_refund_reason_duplicate'),
                'wrong_data' => __('messages.rendix_refund_reason_wrong_data'),
                'delivery' => __('messages.rendix_refund_reason_delivery'),
                'other' => __('messages.rendix_refund_reason_other'),
            ];
            $proofLocale = in_array(app()->getLocale(), ['pt', 'es', 'en'], true) ? app()->getLocale() : 'pt';
            $proofCopy = [
                'pt' => [
                    'title' => 'Envie o comprovante de pagamento',
                    'subtitle' => 'Este envio ajuda nossa equipe a localizar e confirmar seu pagamento com segurança.',
                    'pix' => 'Para Pix, envie o comprovante que mostre data, valor e o identificador da transação (ID/E2E).',
                    'paraguay_card' => 'Para cartão ou QR do Paraguai, envie a tela ou o comprovante da transação Bancard/banco, com data, valor em guaranis e número de autorização ou referência.',
                    'brazil_card' => 'Para cartão do Brasil, envie o comprovante do banco ou cartão com data, valor e referência da transação.',
                    'international_card' => 'Para cartão internacional, envie o registro da transação mostrando data, valor, moeda e número de autorização ou referência.',
                    'bancard_generic' => 'Se pagou por Pix/QR, envie o comprovante com o ID da transação. Se pagou com cartão, envie o registro do banco ou da Bancard com data, valor e autorização.',
                    'transfer' => 'Envie o comprovante do depósito ou transferência mostrando data, valor e referência da operação.',
                    'security' => 'Não envie foto completa do cartão, senha ou código CVV. Você pode ocultar os números sensíveis.',
                    'select' => 'Selecionar fotos ou PDF',
                    'send' => 'Enviar comprovantes',
                    'existing' => 'Comprovantes já enviados',
                    'limit' => 'JPG, PNG, WEBP ou PDF. Até 5 arquivos por envio e 8 MB por arquivo.',
                ],
                'es' => [
                    'title' => 'Envía el comprobante de pago',
                    'subtitle' => 'Este envío ayuda a nuestro equipo a localizar y confirmar tu pago de forma segura.',
                    'pix' => 'Para Pix, envía el comprobante que muestre fecha, importe y el identificador de la transacción (ID/E2E).',
                    'paraguay_card' => 'Para tarjeta o QR de Paraguay, envía la pantalla o comprobante de la transacción de Bancard/banco, con fecha, importe en guaraníes y número de autorización o referencia.',
                    'brazil_card' => 'Para tarjeta de Brasil, envía el comprobante del banco o de la tarjeta con fecha, importe y referencia de la transacción.',
                    'international_card' => 'Para tarjeta internacional, envía el registro de la transacción con fecha, importe, moneda y número de autorización o referencia.',
                    'bancard_generic' => 'Si pagaste por Pix/QR, envía el comprobante con el ID de la transacción. Si pagaste con tarjeta, envía el registro del banco o Bancard con fecha, importe y autorización.',
                    'transfer' => 'Envía el comprobante del depósito o transferencia con fecha, importe y referencia de la operación.',
                    'security' => 'No envíes una foto completa de la tarjeta, contraseña ni código CVV. Puedes ocultar los números sensibles.',
                    'select' => 'Seleccionar fotos o PDF',
                    'send' => 'Enviar comprobantes',
                    'existing' => 'Comprobantes enviados',
                    'limit' => 'JPG, PNG, WEBP o PDF. Hasta 5 archivos por envío y 8 MB por archivo.',
                ],
                'en' => [
                    'title' => 'Upload your payment proof',
                    'subtitle' => 'This helps our team locate and confirm your payment securely.',
                    'pix' => 'For Pix, upload the receipt showing the date, amount and transaction identifier (ID/E2E).',
                    'paraguay_card' => 'For a Paraguayan card or QR payment, upload the Bancard/bank transaction screen or receipt showing the date, amount in guaranies and authorization or reference number.',
                    'brazil_card' => 'For a Brazilian card, upload the bank or card receipt showing the date, amount and transaction reference.',
                    'international_card' => 'For an international card, upload the transaction record showing the date, amount, currency and authorization or reference number.',
                    'bancard_generic' => 'For Pix/QR, upload the receipt with the transaction ID. For card payments, upload the bank or Bancard record showing the date, amount and authorization.',
                    'transfer' => 'Upload the deposit or bank transfer receipt showing the date, amount and transaction reference.',
                    'security' => 'Do not upload a full card photo, password or CVV. You may hide sensitive card numbers.',
                    'select' => 'Select photos or PDF',
                    'send' => 'Upload proofs',
                    'existing' => 'Previously uploaded proofs',
                    'limit' => 'JPG, PNG, WEBP or PDF. Up to 5 files per upload and 8 MB per file.',
                ],
            ][$proofLocale];
            foreach ($proofCopy as $proofKey => $fallbackText) {
                $translationKey = 'messages.payment_proof_' . $proofKey;
                $translatedText = __($translationKey);
                $proofCopy[$proofKey] = $translatedText === $translationKey ? $fallbackText : $translatedText;
            }
            $proofActions = match ($proofLocale) {
                'es' => ['preview' => 'Ver', 'download' => 'Descargar'],
                'en' => ['preview' => 'View', 'download' => 'Download'],
                default => ['preview' => 'Visualizar', 'download' => 'Baixar'],
            };
            $paymentCardIso = \App\Support\CountrySupport::iso2($order->payment_card_country);
            $proofContext = match (true) {
                $order->payment_method === 'rendix_pix' => 'pix',
                $order->payment_method === 'bancard_v2' && $paymentCardIso === 'PY' => 'paraguay_card',
                $order->payment_method === 'bancard_v2' && $paymentCardIso === 'BR' => 'brazil_card',
                $order->payment_method === 'bancard_v2' && filled($order->payment_card_country) => 'international_card',
                $order->payment_method === 'bancard_v2' => 'bancard_generic',
                default => 'transfer',
            };
        @endphp
        @if (session('warning'))
            <div class="alert alert-warning mb-4 shadow-sm border-0" role="alert"><i
                    class="fas fa-exclamation-triangle me-2"></i> {{ session('warning') }}</div>
        @endif
        @if (session('success'))
            <div class="alert alert-success mb-4 shadow-sm border-0" role="alert"><i class="fas fa-check-circle me-2"></i>
                {{ session('success') }}</div>
        @endif
        @if (session('info'))
            <div class="alert alert-info mb-4 shadow-sm border-0" role="alert"><i class="fas fa-info-circle me-2"></i>
                {{ session('info') }}</div>
        @endif
        @if ($errors->any())
            <div class="alert alert-danger mb-4 shadow-sm border-0" role="alert">
                <i class="fas fa-circle-exclamation me-2"></i>{{ $errors->first() }}
            </div>
        @endif

        <div class="sax-order-hero mb-4">
            <div class="sax-order-hero__main">
                <a href="{{ route('user.orders') }}" class="sax-order-back"><i class="fas fa-arrow-left"></i> Meus pedidos</a>
                <span class="sax-order-eyebrow">Pedido realizado em {{ $order->created_at->format('d/m/Y \à\s H:i') }}</span>
                <h1>Pedido <strong>#{{ $order->order_number ?: $order->id }}</strong></h1>
                <p>Acompanhe o pagamento, a preparação e a entrega em um só lugar.</p>
            </div>
            <div class="sax-order-hero__total">
                <span>Total do pedido</span>
                <strong>{{ order_money($order, $order->total) }}</strong>
                <span class="status-badge-custom status-payment {{ $order->payment_status }}">
                    <i class="fas {{ $isPaid ? 'fa-check-circle' : 'fa-clock' }}"></i>
                    {{ $isPaid ? \App\Support\OrderPaymentPresentation::title() : __('messages.payment_status_' . $order->payment_status) }}
                </span>
            </div>
        </div>

        <div class="sax-order-progress mb-4 {{ $isCanceled ? 'is-canceled' : '' }}">
            @foreach ([
                1 => ['fa-receipt', 'Pedido recebido'],
                2 => ['fa-credit-card', 'Pagamento'],
                3 => ['fa-box-open', 'Preparação / envio'],
                4 => ['fa-check', 'Concluído'],
            ] as $step => [$icon, $label])
                <div class="sax-order-progress__step {{ $progress >= $step ? 'is-active' : '' }}">
                    <span><i class="fas {{ $icon }}"></i></span>
                    <strong>{{ $label }}</strong>
                </div>
            @endforeach
        </div>

        @if ($order->orderNotes->isNotEmpty())
            <section class="sax-premium-card shadow-sm border-0 mb-4 overflow-hidden">
                <div class="card-sax-header bg-white border-bottom d-flex align-items-center gap-2">
                    <i class="fa-regular fa-message"></i>
                    <div>
                        <h6 class="mb-0 fw-bold">{{ __('messages.order_notes_customer_title') }}</h6>
                        <span class="text-secondary fw-normal">{{ __('messages.order_notes_customer_subtitle') }}</span>
                    </div>
                </div>
                <div class="card-sax-body d-grid gap-3">
                    @foreach ($order->orderNotes as $note)
                        <article class="border-start border-dark border-3 bg-light px-3 py-3 rounded-end">
                            <p class="mb-2 text-dark" style="white-space: pre-line;">{{ $note->displayMessage() }}</p>
                            <time class="x-small text-secondary text-uppercase fw-bold" datetime="{{ $note->created_at->toIso8601String() }}">
                                <i class="fa-regular fa-clock me-1"></i>{{ $note->created_at->format('d/m/Y H:i') }}
                            </time>
                        </article>
                    @endforeach
                </div>
            </section>
        @endif

        @if (! $isPaid && $activeStockReservation && ! $isCanceled)
            <div class="sax-order-message is-warning mb-4">
                <i class="fas fa-hourglass-half"></i>
                <div>
                    <strong>Estoque reservado temporariamente.</strong>
                    <span>Os itens deste pedido estão separados até {{ $activeStockReservation->expires_at->format('d/m/Y H:i') }}. O estoque só fica garantido definitivamente após a confirmação do pagamento.</span>
                </div>
            </div>
        @endif

        @if (! $isPaid && $expiredStockReservation)
            <div class="sax-order-message is-danger mb-4">
                <i class="fas fa-clock"></i>
                <div>
                    <strong>{{ __('messages.order_reservation_expired_title') }}</strong>
                    <span>{{ __('messages.order_buy_again_expired_body') }}</span>
                    <form action="{{ route('user.orders.buy-again', $order) }}" method="POST">
                        @csrf
                        <button type="submit" class="sax-order-message__action border-0">
                            <i class="fas fa-cart-plus"></i> {{ __('messages.order_buy_again_action') }}
                        </button>
                    </form>
                </div>
            </div>
        @elseif ($isCanceled)
            <div class="sax-order-message is-danger mb-4">
                <i class="fas fa-circle-exclamation"></i>
                <div>
                    <strong>{{ __('messages.order_not_completed_title') }}</strong>
                    <span>{{ __('messages.order_buy_again_canceled_body') }}</span>
                    <form action="{{ route('user.orders.buy-again', $order) }}" method="POST">
                        @csrf
                        <button type="submit" class="sax-order-message__action border-0">
                            <i class="fas fa-cart-plus"></i> {{ __('messages.order_buy_again_action') }}
                        </button>
                    </form>
                </div>
            </div>
        @elseif (! $isPaid && ! $activeStockReservation)
            <div class="sax-order-message is-danger mb-4">
                <i class="fas fa-clock"></i>
                <div>
                    <strong>{{ __('messages.order_reservation_expired_title') }}</strong>
                    <span>{{ __('messages.order_buy_again_expired_body') }}</span>
                    <form action="{{ route('user.orders.buy-again', $order) }}" method="POST">
                        @csrf
                        <button type="submit" class="sax-order-message__action border-0">
                            <i class="fas fa-cart-plus"></i> {{ __('messages.order_buy_again_action') }}
                        </button>
                    </form>
                </div>
            </div>
        @elseif (! $isPaid && (! $catalogAvailable || ! $checkoutEnabled))
            <div class="sax-order-message is-warning mb-4">
                <i class="fas fa-sync-alt"></i>
                <div>
                    <strong>{{ __('messages.catalog_purchase_paused_title') }}</strong>
                    <span>{{ __('messages.checkout_pause_message') }}</span>
                </div>
            </div>
        @elseif (! $isPaid && ! $paymentMethodManuallyEnabled)
            <div class="sax-order-message is-warning mb-4">
                <i class="fas fa-lock"></i>
                <div>
                    <strong>{{ __('messages.store_payment_disabled_title') }}</strong>
                    <span>{{ __('messages.store_payment_disabled_message') }}</span>
                </div>
            </div>
        @elseif (! $isPaid && $order->payment_method === 'bancard_v2')
            <div class="sax-order-message is-warning mb-4">
                <i class="fas fa-credit-card"></i>
                <div>
                    <strong>Seu pagamento ainda está pendente.</strong>
                    <span>Você pode tentar novamente. O Bancard processa a cobrança em guaranis (PYG).
                        @if (! $isParaguay)
                            Cartões do Brasil e de outros países podem ter conversão, IOF, spread e encargos definidos pelo banco emissor.
                        @endif
                    </span>
                    <a href="{{ route('checkout.bancard.v2', $order->id) }}" class="sax-order-message__action">
                        <i class="fas fa-sync-alt"></i> Tentar pagamento novamente
                    </a>
                </div>
            </div>
        @elseif (! $isPaid && $order->payment_method === 'rendix_pix')
            <div class="sax-order-message is-warning mb-4">
                <i class="fa-brands fa-pix"></i>
                <div>
                    <strong>{{ __('messages.order_pix_pending_title') }}</strong>
                    <span>{{ __('messages.order_pix_pending_body') }}</span>
                    <span class="mt-2 fw-bold"><i class="fa-solid fa-id-card me-1"></i>{{ __('messages.rendix_cpf_holder_warning_message') }}</span>
                    <a href="{{ route('checkout.rendix.pix', $order->id) }}" class="sax-order-message__action">
                        <i class="fas fa-qrcode"></i> {{ __('messages.order_pix_open_payment') }}
                    </a>
                </div>
            </div>
        @elseif ($isPaid)
            <div class="sax-order-message is-success mb-4">
                <i class="fas fa-shield-alt"></i>
                <div><strong>{{ \App\Support\OrderPaymentPresentation::title() }}</strong><span>{{ \App\Support\OrderPaymentPresentation::description($order) }}</span></div>
            </div>
        @endif

        @if ($order->refund_request_status === 'pending')
            <section class="sax-premium-card shadow-sm border-0 mb-4 overflow-hidden">
                <div class="card-sax-body d-flex align-items-start gap-3 p-4">
                    <span class="d-inline-flex align-items-center justify-content-center bg-warning-subtle text-warning-emphasis flex-shrink-0"
                          style="width:42px;height:42px;border-radius:8px">
                        <i class="fa-solid fa-clock-rotate-left"></i>
                    </span>
                    <div>
                        <h6 class="mb-1 fw-bold">{{ __('messages.rendix_refund_request_pending_title') }}</h6>
                        <p class="small text-secondary mb-2">{{ __('messages.rendix_refund_request_pending_message') }}</p>
                        <span class="d-block x-small text-uppercase fw-bold text-secondary">
                            {{ __('messages.rendix_refund_request_reason') }}:
                            {{ $rendixRefundReasons[$order->refund_request_reason] ?? $order->refund_request_reason }}
                        </span>
                        @if ($order->refund_request_details)
                            <p class="small mb-0 mt-2" style="white-space:pre-line">{{ $order->refund_request_details }}</p>
                        @endif
                    </div>
                </div>
            </section>
        @elseif ($rendixRefundRequestAvailable)
            <section class="sax-premium-card shadow-sm border-0 mb-4 overflow-hidden">
                <div class="card-sax-header bg-white border-bottom">
                    <h6 class="mb-0 fw-bold"><i class="fa-solid fa-rotate-left me-2"></i>{{ __('messages.rendix_refund_request_title') }}</h6>
                </div>
                <div class="card-sax-body p-4">
                    <p class="small text-secondary mb-3">{{ __('messages.rendix_refund_request_description') }}</p>
                    <form action="{{ route('user.orders.rendix-refund-request', $order) }}" method="POST"
                          onsubmit='return confirm(@js(__("messages.rendix_refund_request_confirm")));'>
                        @csrf
                        <div class="row g-3">
                            <div class="col-md-5">
                                <label for="refund-request-reason" class="sax-label d-block mb-2">{{ __('messages.rendix_refund_request_reason_label') }}</label>
                                <select id="refund-request-reason" name="reason" class="form-select rounded-1" required>
                                    <option value="">{{ __('messages.selecione_uma_opcao') }}</option>
                                    @foreach ($rendixRefundReasons as $reasonValue => $reasonLabel)
                                        <option value="{{ $reasonValue }}" @selected(old('reason') === $reasonValue)>{{ $reasonLabel }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-7">
                                <label for="refund-request-details" class="sax-label d-block mb-2">{{ __('messages.rendix_refund_request_details_label') }}</label>
                                <textarea id="refund-request-details" name="details" class="form-control rounded-1" rows="3" maxlength="1000">{{ old('details') }}</textarea>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-outline-danger btn-sax-sm mt-3 px-4 py-2 fw-bold text-uppercase">
                            <i class="fa-regular fa-paper-plane me-2"></i>{{ __('messages.rendix_refund_request_submit') }}
                        </button>
                    </form>
                </div>
            </section>
        @endif

        <section class="sax-payment-proof-card mb-4" aria-labelledby="payment-proof-title">
            <div class="sax-payment-proof-card__intro">
                <span class="sax-payment-proof-card__icon"><i class="fa-solid fa-file-shield"></i></span>
                <div>
                    <h2 id="payment-proof-title">{{ $proofCopy['title'] }}</h2>
                    <p>{{ $proofCopy['subtitle'] }}</p>
                </div>
            </div>

            <div class="sax-payment-proof-card__guidance">
                <i class="fa-solid fa-circle-info"></i>
                <div>
                    <strong>{{ $proofCopy[$proofContext] }}</strong>
                    <span><i class="fa-solid fa-lock"></i> {{ $proofCopy['security'] }}</span>
                </div>
            </div>

            @if ($order->paymentProofs->isNotEmpty() || $order->deposit_receipt)
                <div class="sax-payment-proof-card__existing">
                    <h3>{{ $proofCopy['existing'] }}</h3>
                    <div class="sax-payment-proof-grid">
                        @foreach ($order->paymentProofs as $proof)
                            <div class="sax-payment-proof-item">
                                <a href="{{ route('payment-proofs.show', $proof) }}"
                                   class="sax-payment-proof-file"
                                   data-bs-toggle="modal"
                                   data-bs-target="#paymentProofPreviewModal"
                                   data-payment-proof-preview="{{ route('payment-proofs.show', $proof) }}"
                                   data-payment-proof-download="{{ route('payment-proofs.download', $proof) }}"
                                   data-payment-proof-name="{{ $proof->original_name }}"
                                   data-payment-proof-type="{{ $proof->isImage() ? 'image' : 'pdf' }}"
                                   aria-label="{{ $proofActions['preview'] }}: {{ $proof->original_name }}">
                                    @if ($proof->isImage())
                                        <img src="{{ route('payment-proofs.show', $proof) }}" alt="{{ $proof->original_name }}">
                                    @else
                                        <span><i class="fa-solid fa-file-pdf"></i></span>
                                    @endif
                                    <small>{{ $proof->original_name }}</small>
                                    <em><i class="fa-regular fa-eye"></i> {{ $proofActions['preview'] }}</em>
                                </a>
                                <a href="{{ route('payment-proofs.download', $proof) }}" class="sax-payment-proof-download">
                                    <i class="fa-solid fa-download"></i> {{ $proofActions['download'] }}
                                </a>
                            </div>
                        @endforeach
                        @if ($order->deposit_receipt)
                            @php
                                $legacyProofUrl = asset('storage/' . $order->depositReceiptPath());
                                $legacyProofName = basename($order->depositReceiptPath());
                                $legacyProofIsPdf = \Illuminate\Support\Str::endsWith(strtolower($order->depositReceiptPath()), '.pdf');
                            @endphp
                            <div class="sax-payment-proof-item">
                                <a href="{{ $legacyProofUrl }}"
                                   class="sax-payment-proof-file"
                                   data-bs-toggle="modal"
                                   data-bs-target="#paymentProofPreviewModal"
                                   data-payment-proof-preview="{{ $legacyProofUrl }}"
                                   data-payment-proof-download="{{ $legacyProofUrl }}"
                                   data-payment-proof-name="{{ $legacyProofName }}"
                                   data-payment-proof-type="{{ $legacyProofIsPdf ? 'pdf' : 'image' }}"
                                   aria-label="{{ $proofActions['preview'] }}: {{ $legacyProofName }}">
                                    @if ($legacyProofIsPdf)
                                        <span><i class="fa-solid fa-file-pdf"></i></span>
                                    @else
                                        <img src="{{ $legacyProofUrl }}" alt="{{ $proofCopy['existing'] }}">
                                    @endif
                                    <small>{{ $legacyProofName }}</small>
                                    <em><i class="fa-regular fa-eye"></i> {{ $proofActions['preview'] }}</em>
                                </a>
                                <a href="{{ $legacyProofUrl }}" download="{{ $legacyProofName }}" class="sax-payment-proof-download">
                                    <i class="fa-solid fa-download"></i> {{ $proofActions['download'] }}
                                </a>
                            </div>
                        @endif
                    </div>
                </div>
            @endif

            @if (! $isCanceled && $order->paymentProofs->count() < 10)
                <form action="{{ route('user.orders.payment-proofs.store', $order) }}" method="POST" enctype="multipart/form-data" class="sax-payment-proof-form">
                    @csrf
                    <label for="payment-proofs" class="sax-payment-proof-picker">
                        <i class="fa-solid fa-cloud-arrow-up"></i>
                        <span>{{ $proofCopy['select'] }}</span>
                        <small>{{ $proofCopy['limit'] }}</small>
                    </label>
                    <input id="payment-proofs" type="file" name="proofs[]" accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf" multiple required>
                    <output id="payment-proof-selection" class="sax-payment-proof-selection" aria-live="polite"></output>
                    <button type="submit" class="btn btn-dark">
                        <i class="fa-solid fa-paper-plane"></i> {{ $proofCopy['send'] }}
                    </button>
                </form>
            @endif
        </section>

        <x-payment-proof-preview-modal />

        <div class="row g-4 mb-5">
            <div class="col-lg-5">
                <div class="sax-premium-card h-100 shadow-sm border-0">
                    <h6 class="card-sax-header bg-white border-bottom"><i class="fas fa-receipt me-2"></i>
                        {{ __('messages.detalhes_de_pagamento') }}</h6>
                    <div class="card-sax-body">
                        <div class="info-row">
                            <span class="label">{{ __('messages.estado_pedido') }}</span>
                            <span class="status-badge-custom status-order"><i class="fas fa-box"></i>
                                {{ __('messages.status_' . $order->status) }}</span>
                        </div>
                        <div class="info-row">
                            <span class="label">{{ __('messages.estado_pagamento') }}</span>
                            <span class="status-badge-custom status-payment {{ $order->payment_status }}"><i
                                    class="fas fa-wallet"></i>
                                {{ $isPaid ? \App\Support\OrderPaymentPresentation::title() : __('messages.payment_status_' . $order->payment_status) }}</span>
                        </div>
                        <div class="info-row border-0">
                            <span class="label">{{ __('messages.metodo') }}</span>
                            <span
                                class="badge-payment-sax {{ $order->payment_method }} shadow-sm">{{ ucfirst($order->payment_method) }}</span>
                        </div>
                        <div class="mt-4 p-3 bg-light rounded-3">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="label m-0">{{ __('messages.subtotal') }}:</span>
                                <span class="value fw-bold text-dark">
                                    {{ order_money($order, $subtotalPedido) }}
                                </span>
                            </div>

                            @if ($descontoPedido > 0)
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="label m-0">
                                        {{ __('messages.desconto') }}
                                        @if ($order->cupon)
                                            <span class="sax-cupon-produto__codigo ms-1">{{ $order->cupon->codigo }}</span>
                                        @endif
                                    </span>
                                    <span class="value fw-bold text-success">
                                        - {{ order_money($order, $descontoPedido) }}
                                    </span>
                                </div>
                            @endif

                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="label m-0">{{ __('messages.frete') }}:</span>
                                <span class="value fw-bold text-dark">
                                    @if ($order->shipping_provider === 'manual' || $order->delivery_method === 'manual_arrangement')
                                        {{ match (app()->getLocale()) { 'es' => 'A coordinar', 'en' => 'To be arranged', default => 'A combinar' } }}
                                    @else
                                        {{ order_money($order, $order->shipping_cost ?? 0) }}
                                    @endif
                                </span>
                            </div>

                            @if ($order->shipping_provider === 'dhl')
                                <div class="p-2 mb-2 border rounded-3 bg-white x-small text-secondary">
                                    <div class="d-flex justify-content-between gap-3">
                                        <span>DHL · {{ $order->shipping_package_count ?? 0 }} volume(s)</span>
                                        <strong>{{ number_format((float) $order->shipping_billable_weight_kg, 3, ',', '.') }} kg faturáveis</strong>
                                    </div>
                                    @if (is_array($order->shipping_packages))
                                        @foreach ($order->shipping_packages as $package)
                                            <div class="mt-1">
                                                {{ $package['name'] ?? 'Embalagem DHL' }} ·
                                                {{ $package['item_count'] ?? 0 }} item(ns) ·
                                                {{ number_format((float) ($package['weight'] ?? 0), 3, ',', '.') }} kg reais ·
                                                {{ number_format((float) ($package['billable_weight'] ?? 0), 3, ',', '.') }} kg faturáveis
                                            </div>
                                        @endforeach
                                    @endif

                                    @if ($order->dhl_tracking_number)
                                        @php
                                            $trackingText = match (app()->getLocale()) {
                                                'es' => ['title' => 'Código de seguimiento', 'refresh' => 'Actualizar seguimiento', 'open' => 'Ver en DHL', 'delivery' => 'Opciones de entrega'],
                                                'en' => ['title' => 'Tracking number', 'refresh' => 'Refresh tracking', 'open' => 'Track with DHL', 'delivery' => 'Delivery options'],
                                                default => ['title' => 'Código de rastreio', 'refresh' => 'Atualizar rastreio', 'open' => 'Acompanhar na DHL', 'delivery' => 'Opções de entrega'],
                                            };
                                            $trackingStatus = match ($order->dhl_shipment_status) {
                                                'created' => match(app()->getLocale()) {'es' => 'Guía creada', 'en' => 'Shipment created', default => 'Guia criada'},
                                                'picked_up' => match(app()->getLocale()) {'es' => 'Recogido por DHL', 'en' => 'Collected by DHL', default => 'Coletado pela DHL'},
                                                'in_transit' => match(app()->getLocale()) {'es' => 'En tránsito', 'en' => 'In transit', default => 'Em trânsito'},
                                                'out_for_delivery' => match(app()->getLocale()) {'es' => 'En reparto', 'en' => 'Out for delivery', default => 'Saiu para entrega'},
                                                'delivered' => match(app()->getLocale()) {'es' => 'Entregado', 'en' => 'Delivered', default => 'Entregue'},
                                                'exception' => match(app()->getLocale()) {'es' => 'Incidencia', 'en' => 'Delivery exception', default => 'Exceção no transporte'},
                                                'returned' => match(app()->getLocale()) {'es' => 'En devolución', 'en' => 'Being returned', default => 'Em devolução'},
                                                default => $order->dhl_shipment_status,
                                            };
                                        @endphp
                                        <div class="border-top mt-2 pt-2">
                                            <span class="d-block text-uppercase" style="font-size:10px">{{ $trackingText['title'] }}</span>
                                            <div class="d-flex flex-wrap align-items-center gap-2">
                                                <strong class="text-dark">{{ $order->dhl_tracking_number }}</strong>
                                                @if($trackingStatus)<span class="badge text-bg-warning">{{ $trackingStatus }}</span>@endif
                                            </div>
                                            <div class="d-flex flex-wrap gap-2 mt-2">
                                                <form action="{{ route('user.orders.dhl.track', $order) }}" method="POST">@csrf<button class="btn btn-sm btn-outline-dark" type="submit">{{ $trackingText['refresh'] }}</button></form>
                                                @if($order->dhl_tracking_url)<a class="btn btn-sm btn-dark" href="{{ $order->dhl_tracking_url }}" target="_blank" rel="noopener">{{ $trackingText['open'] }}</a>@endif
                                                @if($order->dhl_odd_url)<a class="btn btn-sm btn-outline-dark" href="{{ $order->dhl_odd_url }}" target="_blank" rel="noopener">{{ $trackingText['delivery'] }}</a>@endif
                                            </div>
                                            @if(is_array($order->dhl_tracking_events) && $order->dhl_tracking_events !== [])
                                                <div class="mt-3">
                                                    @foreach(array_slice($order->dhl_tracking_events, 0, 5) as $event)
                                                        <div class="border-start border-2 ps-2 pb-2">
                                                            <strong class="d-block text-dark">{{ $event['description'] ?: $event['type_code'] }}</strong>
                                                            <span>{{ $event['location'] }} @if($event['occurred_at'])· {{ \Carbon\Carbon::parse($event['occurred_at'])->setTimezone(config('app.timezone'))->format('d/m/Y H:i') }}@endif</span>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            @endif
                                        </div>
                                    @else
                                        <div class="border-top mt-2 pt-2">
                                            {{ match (app()->getLocale()) {
                                                'es' => 'El código de seguimiento aparecerá aquí después de que SAX genere la guía DHL.',
                                                'en' => 'Your tracking number will appear here after SAX creates the DHL shipment.',
                                                default => 'O código de rastreio aparecerá aqui depois que a SAX gerar a guia DHL.',
                                            } }}
                                        </div>
                                    @endif
                                </div>
                            @elseif ($order->shipping_provider === 'manual' || $order->delivery_method === 'manual_arrangement')
                                <div class="p-2 mb-2 border border-warning rounded-3 bg-warning-subtle x-small text-dark">
                                    O envio não está incluído no total. A equipe SAX entrará em contato para combinar transportadora, prazo e custo do frete.
                                </div>
                            @endif

                            <hr class="my-2">

                            <div class="d-flex justify-content-between align-items-center">
                                <span class="label m-0 fw-bold">{{ __('messages.total_geral') }}:</span>
                                <span class="value fw-bold text-dark fs-4">
                                    {{ order_money($order, $order->total) }}
                                </span>
                            </div>
                        </div>

                        @if ($order->payment_currency === 'PYG' && $order->payment_amount)
                            <div class="sax-order-pyg-summary mt-3">
                                <span>Valor processado pelo Bancard</span>
                                <strong>G$ {{ number_format((float) $order->payment_amount, 0, ',', '.') }}</strong>
                                <small>Cotação registrada: G$ {{ number_format((float) $order->payment_exchange_rate, 2, ',', '.') }} por US$ 1</small>
                            </div>
                        @endif

                        @if ($order->payment_method === 'rendix_pix' && $order->payment_currency === 'BRL' && $order->payment_amount)
                            <div class="sax-order-pyg-summary mt-3">
                                <span>{{ __('messages.order_pix_processed_value') }}</span>
                                <strong>R$ {{ number_format((float) $order->payment_amount, 2, ',', '.') }}</strong>
                                @if ($order->payment_exchange_rate)
                                    <small>Taxa informada pela Rendix: {{ number_format((float) $order->payment_exchange_rate, 4, ',', '.') }}</small>
                                @endif
                            </div>
                        @endif

                        @if ($order->receipt && $order->payment_status === 'paid')
                            <div class="mt-3 pt-3 border-top">
                                <label class="sax-label d-block mb-2 text-uppercase"
                                    style="font-size:9px">{{ __('messages.recibo_de_compra') }}</label>
                                <a href="{{ route('receipts.show', $order->receipt) }}"
                                    class="btn btn-dark btn-sax-sm w-100 py-2 mb-2">
                                    <i class="fas fa-receipt me-2"></i> {{ __('messages.ver_recibo') }}
                                </a>
                                @if ($order->receipt->pdf_path && \Storage::exists($order->receipt->pdf_path))
                                    <a href="{{ route('receipts.download', $order->receipt) }}"
                                        class="btn btn-outline-dark btn-sax-sm w-100 py-2">
                                        <i class="fas fa-download me-2"></i> {{ __('messages.descargar_pdf') }}
                                    </a>
                                @endif
                            </div>
                        @endif

                        @if (($order->payment_method ?? null) === 'bancard_v2')
                            @if ($order->payment_status === 'paid' && !empty($order->shop_process_id))
                                <div class="mt-3">
                                    <a href="{{ route('bancard.v2.success', ['shop_process_id' => $order->shop_process_id]) }}"
                                        class="btn btn-outline-success btn-sax-sm w-100 py-2">
                                        <i class="fas fa-check-circle me-2"></i> {{ __('messages.ver_confirmacao') }}
                                    </a>
                                </div>
                            @elseif ($order->payment_status !== 'paid' && $paymentMethodEnabled)
                                <div class="mt-3">
                                    <a href="{{ route('checkout.bancard.v2', $order->id) }}"
                                        class="btn btn-outline-primary btn-sax-sm w-100 py-2">
                                        <i class="fas fa-sync-alt me-2"></i>
                                        {{ __('messages.tentar_pagamento_novamente') }}
                                    </a>
                                </div>
                            @endif
                        @endif
                        @if (($order->payment_method ?? null) === 'rendix_pix' && $order->payment_status !== 'paid' && $paymentMethodEnabled)
                            <div class="mt-3">
                                <a href="{{ route('checkout.rendix.pix', $order->id) }}"
                                   class="btn btn-outline-success btn-sax-sm w-100 py-2">
                                    <i class="fa-brands fa-pix me-2"></i> {{ __('messages.order_pix_open_or_generate') }}
                                </a>
                            </div>
                        @endif
                        @if ($order->payment_method === 'deposito' && $order->payment_status !== 'paid' && $paymentMethodEnabled)
                            <div class="mt-3">
                                <button type="button" class="btn btn-outline-dark btn-sax-sm w-100 py-2"
                                    data-bs-toggle="modal" data-bs-target="#modalContasBancarias">
                                    <i class="fas fa-university me-2"></i> {{ __('messages.ver_dados_bancarios') }}
                                </button>
                            </div>
                        @endif

                    </div>
                </div>
            </div>

            <div class="col-lg-7">
                <div class="sax-premium-card h-100 shadow-sm border-0">
                    <h6 class="card-sax-header bg-white border-bottom"><i class="fas fa-map-marker-alt me-2"></i>
                        {{ __('messages.envio_e_cliente') }}</h6>
                    <div class="card-sax-body">
                        <div class="mb-4">
                            <label class="sax-label mb-1">{{ __('messages.destinatario') }}</label>
                            <p class="m-0 fw-bold text-dark">{{ $order->name }} {{ $order->surname }}</p>
                            <p class="text-muted small m-0"><i class="far fa-envelope me-1"></i> {{ $order->email }}</p>
                            <p class="text-muted small m-0"><i class="fas fa-phone-alt me-1"></i> {{ $order->phone }}</p>
                            <p class="text-muted small m-0"><x-birth-date-label />: {{ $order->birth_date?->format('d/m/Y') ?? '—' }}</p>
                            <p class="text-muted small m-0">Doc: {{ $order->document }}</p>
                        </div>
                        <div class="p-3 bg-light rounded-3">
                            <label class="sax-label mb-2">{{ __('messages.endereco_de_entrega') }}</label>
                            <p class="small text-dark mb-0">
                                @if ($order->shipping == 3)
                                    <span class="badge bg-dark rounded-pill px-3 py-2"><i class="fas fa-store me-1"></i>
                                        {{ __('messages.recolha_na_loja') }}:
                                        {{ match ((int) $order->store) {
                                            1 => 'SAX Ciudad del Este',
                                            2 => __('messages.email_order_store_asuncion'),
                                            3 => 'SAX Pedro Juan Caballero',
                                            default => 'Unidade SAX selecionada',
                                        } }}</span>
                                @else
                                    <span class="d-block fw-semibold">{{ $order->street }}, {{ $order->number }}</span>
                                    @if ($order->district)
                                        <span class="d-block text-secondary">{{ $order->district }}</span>
                                    @endif
                                    @if ($order->complement)
                                        <span
                                            class="text-muted italic d-block my-1 border-start ps-2 border-secondary">{{ $order->complement }}</span>
                                    @endif
                                    @if ($order->observations)
                                        <span
                                            class="text-muted italic d-block my-1 border-start ps-2 border-secondary">{{ $order->observations }}</span>
                                    @endif
                                    <span class="d-block">{{ $order->city }}, {{ $order->state }}</span>
                                    <span
                                        class="x-small text-uppercase fw-bold text-secondary">{{ \App\Support\CountrySupport::name($order->country) }}
                                        • CP: {{ $order->cep }}</span>
                                @endif
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <h5 class="sax-title-sub text-uppercase letter-spacing-2 mb-4 d-flex align-items-center">
            <i class="fas fa-shopping-bag me-2"></i> {{ __('messages.produtos_do_pedido') }}
        </h5>
        <div class="order-items-list">
            @foreach ($order->items as $item)
                @php
                    $shippingMeasurement = $item->dhl_shipping_measurement;
                    $itemBrand = $item->product_brand ?: $item->product?->brand?->name;
                    $itemSize = $item->product_size ?: $item->product?->size;
                    $itemColor = $item->product_color ?: $item->product?->color;
                @endphp
                <div class="item-sax-row shadow-sm border-0 rounded-4 bg-white p-3 mb-3">
                    <div class="row align-items-center">
                        <div class="col-3 col-md-2 text-center"><x-product-link :product="$item->product"><img
                                src="{{ $item->product?->photo_url ?? asset('storage/uploads/noimage.webp') }}"
                                class="img-fluid rounded-3 object-fit-contain shadow-sm" style="max-height: 80px;" alt="{{ $item->name ?? $item->product?->external_name }}"></x-product-link></div>
                        <div class="col-9 col-md-4">
                            @if ($itemBrand)
                                <div class="x-small text-secondary text-uppercase fw-bold mb-1">{{ $itemBrand }}</div>
                            @endif
                            <h6 class="mb-1 text-uppercase fw-bold small text-dark">
                                <x-product-link :product="$item->product">{{ $item->name ?? ($item->product?->external_name ?? 'Produto') }}</x-product-link></h6>
                            <div class="d-flex flex-wrap gap-1 mb-1">
                                <span class="badge bg-light text-secondary border x-small fw-normal">SKU: {{ $item->sku ?? '-' }}</span>
                                @if ($itemSize)<span class="badge bg-light text-secondary border x-small fw-normal">Tamanho: {{ $itemSize }}</span>@endif
                                @if ($itemColor)<span class="badge bg-light text-secondary border x-small fw-normal">Cor: {{ $itemColor }}</span>@endif
                            </div>
                            @if ($shippingMeasurement)
                                <div class="x-small text-secondary">
                                    <i class="fa-solid fa-box-open me-1"></i>
                                    {{ number_format($shippingMeasurement['weight'], 3, ',', '.') }} kg/un. ·
                                    {{ number_format($shippingMeasurement['length'], 1, ',', '.') }} × {{ number_format($shippingMeasurement['width'], 1, ',', '.') }} × {{ number_format($shippingMeasurement['height'], 1, ',', '.') }} cm
                                    @if ($shippingMeasurement['estimated'])
                                        <span class="badge bg-warning-subtle text-warning-emphasis border ms-1">média</span>
                                    @endif
                                </div>
                                @if ($item->quantity > 1)
                                    <div class="x-small fw-bold text-dark mt-1">Peso dos {{ $item->quantity }} itens: {{ number_format($shippingMeasurement['weight'] * $item->quantity, 3, ',', '.') }} kg</div>
                                @endif
                            @endif
                        </div>
                        <div class="col-4 col-md-2 mt-3 mt-md-0 text-center"><label
                                class="sax-label d-block text-muted">{{ __('messages.cant_abrev') }}</label><span
                                class="fw-bold fs-6">{{ $item->quantity }}</span></div>
                        <div class="col-4 col-md-2 mt-3 mt-md-0 text-center"><label
                                class="sax-label d-block text-muted">{{ __('messages.unitario') }}</label><span
                                class="text-muted small">{{ order_money($order, $item->price) }}</span></div>
                        <div class="col-4 col-md-2 mt-3 mt-md-0 text-end pe-4"><label
                            class="sax-label d-block text-muted">{{ __('messages.subtotal') }}</label><span
                                class="fw-bold text-dark fs-6">{{ order_money($order, $item->price * $item->quantity) }}</span>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
        @if ($order->payment_method === 'deposito')
            <div class="modal fade" id="modalContasBancarias" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-centered">
                    <div class="modal-content border-0 shadow-lg">
                        <div class="modal-header bg-dark text-white p-4">
                            <h5 class="modal-title text-uppercase letter-spacing-1 small fw-bold">
                                <i class="fas fa-university me-2"></i> {{ __('messages.dados_bancarios') }}
                            </h5>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"
                                aria-label="{{ __('messages.fechar') }}"></button>
                        </div>
                        <div class="modal-body p-4 bg-light">
                            <div class="alert alert-info border-0 rounded-0 x-small text-uppercase fw-bold mb-4">
                                {{ __('messages.escolha_conta_deposito') }}
                            </div>
                            <div class="row g-3">
                                @foreach ($bankAccounts as $bank)
                                    <div class="col-12 col-md-6">
                                        <div class="p-4 border-0 shadow-sm rounded-4 bg-white h-100">
                                            <h6 class="fw-bold mb-3 text-uppercase small text-primary"
                                                style="letter-spacing: 1px;">{{ $bank->name }}</h6>
                                            <div class="sax-bank-details small text-dark opacity-75">
                                                {!! nl2br(e($bank->bank_details)) !!}
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        <div class="modal-footer border-0 p-4">
                            <button type="button" class="btn btn-dark w-100 py-2 text-uppercase fw-bold tracking-wider"
                                data-bs-dismiss="modal">{{ __('messages.entendido') }}</button>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        <div class="help-footer-sax text-center mt-5 py-5 border-top">
            <p class="text-muted small mb-3 text-uppercase letter-spacing-1">{{ __('messages.necesitas_ayuda') }}</p>
            <a href="https://wa.me/{{ env('WHATSAPP_NUMBER') }}?text={{ urlencode(__('messages.whatsapp_help_order_prefix') . $order->id) }}"
                target="_blank" class="btn btn-outline-success rounded-pill px-5 py-2 btn-sm fw-bold shadow-sm">
                <i class="fab fa-whatsapp me-2"></i> {{ __('messages.contactar_suporte') }}
            </a>

            <div class="img-modal-backdrop" id="imgModal" role="dialog" aria-modal="true" aria-label="Visualização do comprovante">
                <img src="" id="modalImg" alt="Comprovante de pagamento">
            </div>
        </div>
    @endsection

@push('scripts')
    <script src="{{ asset('js/user-order.js') }}?v={{ filemtime(public_path('js/user-order.js')) }}"></script>
@endpush
