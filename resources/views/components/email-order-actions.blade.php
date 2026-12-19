@props(['order', 'locale' => 'pt_BR'])

@php
    $translate = fn (string $key, array $replace = []) => app('translator')->get(
        "messages.{$key}",
        $replace,
        $locale
    );

    $copy = [
        'view_order' => $translate('email_order_view_order'),
        'pay_bancard' => $translate('email_order_pay_bancard'),
        'upload_receipt' => $translate('email_order_upload_receipt'),
        'view_receipt' => $translate('email_order_view_receipt'),
        'whatsapp' => $translate('email_order_whatsapp'),
        'whatsapp_message' => $translate('email_order_whatsapp_message'),
    ];

    $orderReference = $order->order_number ?: $order->id;
    $orderUrl = route('user.orders.show', $order->id);
    $isPaid = $order->payment_status === 'paid' || $order->status === 'paid';
    $primaryUrl = $orderUrl;
    $primaryLabel = $copy['view_order'];
    $paymentMethodEnabled = app(\App\Services\CatalogIntegrationAvailabilityService::class)->isAvailable()
        && app(\App\Services\StoreControlService::class)->paymentEnabled((string) $order->payment_method);

    if (!$isPaid && $order->payment_method === 'bancard_v2' && $paymentMethodEnabled) {
        $primaryUrl = route('checkout.bancard.v2', $order->id);
        $primaryLabel = $copy['pay_bancard'];
    } elseif (!$isPaid && $order->payment_method === 'deposito' && $paymentMethodEnabled) {
        $primaryLabel = $copy['upload_receipt'];
    } elseif ($isPaid && $order->receipt) {
        $primaryUrl = route('receipts.show', $order->receipt);
        $primaryLabel = $copy['view_receipt'];
    }

    $whatsappNumber = config('services.support_whatsapp');
    $whatsappMessage = str_replace(':order', $orderReference, $copy['whatsapp_message']);
    $whatsappUrl = 'https://wa.me/' . $whatsappNumber . '?text=' . urlencode($whatsappMessage);
@endphp

<x-email-button :url="$primaryUrl">{{ $primaryLabel }}</x-email-button>

@if ($primaryUrl !== $orderUrl)
    <x-email-button :url="$orderUrl" background="#ececeb" color="#25282c">
        {{ $copy['view_order'] }}
    </x-email-button>
@endif

@if ($whatsappNumber !== '')
    <x-email-button :url="$whatsappUrl" background="#55595e">
        {{ $copy['whatsapp'] }}
    </x-email-button>
@endif
