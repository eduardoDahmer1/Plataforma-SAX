<?php

namespace App\Support;

use App\Models\Order;
use Carbon\CarbonImmutable;

/** Customer copy only. Never changes payment or fulfillment state. */
final class OrderPaymentPresentation
{
    public static function title(?string $locale = null): string
    {
        return trans('messages.payment_registered_title', [], $locale);
    }

    public static function needsValidationNotice(Order $order): bool
    {
        // Processing and later fulfillment states must retain their actual progress.
        if (! in_array($order->status, ['pending', 'paid'], true) || ! $order->created_at) {
            return false;
        }

        return $order->created_at->greaterThanOrEqualTo(
            CarbonImmutable::parse(config('orders.validation_notice_from'))
        );
    }

    public static function description(?Order $order, ?string $locale = null): string
    {
        if ($order && ! self::needsValidationNotice($order)) {
            return trans('messages.order_payment_tracking', [], $locale);
        }

        $key = match ((string) $order?->shipping) {
            '3' => 'order_validation_pickup',
            '1', '2' => 'order_validation_shipping',
            default => 'order_validation_delivery',
        };

        return trans('messages.'.$key, [], $locale);
    }

    public static function statusLabel(Order $order, ?string $locale = null): string
    {
        if ($order->isPaid() && in_array($order->status, ['pending', 'paid'], true)) {
            return self::needsValidationNotice($order)
                ? trans('messages.order_internal_validation', [], $locale)
                : self::title($locale);
        }

        $status = match ((string) $order->status) {
            'cancelled' => 'canceled',
            'delivered' => 'completed',
            'pending', 'processing', 'shipped', 'completed', 'failed', 'canceled' => $order->status,
            default => 'unknown',
        };

        return trans('messages.status_'.$status, [], $locale);
    }
}
