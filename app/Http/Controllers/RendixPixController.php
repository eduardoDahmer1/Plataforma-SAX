<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Services\BusinessEventService;
use App\Services\RendixPixReconciler;
use App\Services\RendixPixService;
use App\Support\CustomerDocument;
use App\Services\CheckoutStockReservationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class RendixPixController extends Controller
{
    private RendixPixService $rendix;
    private $gateway;

    public function __construct(
        private RendixPixReconciler $reconciler,
        private BusinessEventService $events,
        private CheckoutStockReservationService $stockReservations,
    ) {
        $this->gateway = RendixPixService::gateway();
        $this->rendix = RendixPixService::fromPaymentMethod($this->gateway);
    }

    public function checkoutPage(Order $order): View|RedirectResponse
    {
        $this->authorizeOrder($order);

        if ($order->payment_method !== RendixPixService::PROVIDER) {
            abort(404);
        }

        if ($order->isPaid()) {
            return redirect()->route('user.orders.show', $order)
                ->with('success', __('messages.payment_registered_title'));
        }

        if (! $this->stockReservations->orderHasActiveReservation($order)) {
            $this->stockReservations->releaseOrder($order, 'reservation_expired');
            return redirect()->route('user.orders.show', $order)
                ->with('warning', $this->stockReservations->expiredMessage());
        }

        if (!$this->gateway?->active || !$this->rendix->isConfigured()) {
            return redirect()->route('user.orders.show', $order)
                ->with('warning', __('messages.pix_gateway_unavailable'));
        }

        $transaction = $order->paymentTransactions()
            ->where('provider', RendixPixService::PROVIDER)
            ->latest()
            ->first();

        if ($transaction?->external_id) {
            $transactionService = RendixPixService::fromPaymentMethod($this->gateway, $transaction->environment);
            $transaction = $this->reconciler->sync($transaction, $transactionService);
            $order->refresh();
        }

        if ($order->isPaid()) {
            return redirect()->route('user.orders.show', $order)
                ->with('success', __('messages.payment_registered_title'));
        }

        if (
            !$transaction
            || $transaction->environment !== $this->rendix->environment()
            || !$transaction->isPayable()
        ) {
            if ($this->requiresCpfRetry($transaction) && !$this->syncOrderCpfFromUser($order)) {
                return redirect()->route('user.profile.edit')
                    ->with('warning', __('messages.rendix_pix_cpf_update_required'));
            }

            $transaction = $this->createTransaction($order);
            if (!$transaction || !$transaction->isPayable()) {
                return redirect()->route('user.orders.show', $order)
                    ->with('warning', __('messages.pix_generation_temporarily_failed'));
            }
        }

        return view('payment.rendix-pix', [
            'order' => $order,
            'transaction' => $transaction,
            'sandbox' => $this->rendix->environment() === 'sandbox',
        ]);
    }

    public function status(Order $order): JsonResponse
    {
        $this->authorizeOrder($order);

        $transaction = $order->paymentTransactions()
            ->where('provider', RendixPixService::PROVIDER)
            ->latest()
            ->firstOrFail();

        $transactionService = RendixPixService::fromPaymentMethod($this->gateway, $transaction->environment);
        $transaction = $this->reconciler->sync($transaction, $transactionService);
        $order->refresh();

        return response()->json([
            'status' => $order->isPaid() ? 'paid' : $transaction->status,
            'provider_status' => $transaction->provider_status,
            'message' => $order->isPaid()
                ? __('messages.payment_registered_title')
                : ($transaction->failure_message ?: __('messages.pix_waiting_payment')),
            'expires_at' => $transaction->expires_at?->toIso8601String(),
            'redirect_url' => $order->isPaid() ? route('user.orders.show', $order) : null,
        ]);
    }

    public function renew(Order $order): RedirectResponse
    {
        $this->authorizeOrder($order);

        if ($order->isPaid()) {
            return redirect()->route('user.orders.show', $order)
                ->with('success', __('messages.payment_registered_title'));
        }

        if (! $this->stockReservations->orderHasActiveReservation($order)) {
            $this->stockReservations->releaseOrder($order, 'reservation_expired');
            return redirect()->route('user.orders.show', $order)
                ->with('warning', $this->stockReservations->expiredMessage());
        }

        $latest = $order->paymentTransactions()
            ->where('provider', RendixPixService::PROVIDER)
            ->latest()
            ->first();

        if ($latest?->external_id) {
            $transactionService = RendixPixService::fromPaymentMethod($this->gateway, $latest->environment);
            $latest = $this->reconciler->sync($latest, $transactionService);
            $order->refresh();
        }

        if ($order->isPaid()) {
            return redirect()->route('user.orders.show', $order)
                ->with('success', __('messages.payment_registered_title'));
        }

        if ($latest?->environment === $this->rendix->environment() && $latest->isPayable()) {
            return redirect()->route('checkout.rendix.pix', $order);
        }

        if ($this->requiresCpfRetry($latest) && !$this->syncOrderCpfFromUser($order)) {
            return redirect()->route('user.profile.edit')
                ->with('warning', __('messages.rendix_pix_cpf_update_required'));
        }

        $transaction = $this->createTransaction($order);
        if (!$transaction || !$transaction->isPayable()) {
            return redirect()->route('user.orders.show', $order)
                ->with('warning', __('messages.pix_generation_temporarily_failed'));
        }

        return redirect()->route('checkout.rendix.pix', $order)
            ->with('success', __('messages.rendix_pix_new_generated'));
    }

    public function webhook(Request $request): JsonResponse
    {
        $payload = $request->all();
        $saleId = $this->rendix->extractWebhookSaleId($payload);
        $controlNumber = $this->rendix->extractWebhookControlNumber($payload);

        Log::info('Rendix Pix webhook received', [
            'sale_id' => $saleId,
            'control_number' => $controlNumber,
            'status' => data_get($payload, 'status') ?? data_get($payload, 'data.status'),
        ]);

        if (!$saleId && !$controlNumber) {
            return response()->json(['success' => false, 'message' => __('messages.pix_sale_identifier_missing')], 422);
        }

        $transaction = PaymentTransaction::query()
            ->where('provider', RendixPixService::PROVIDER)
            ->where(function ($query) use ($saleId, $controlNumber) {
                if ($saleId) {
                    $query->where('external_id', $saleId);
                }
                if ($controlNumber) {
                    $saleId ? $query->orWhere('control_number', $controlNumber) : $query->where('control_number', $controlNumber);
                }
            })
            ->first();

        if (!$transaction) {
            Log::warning('Rendix Pix webhook sale not found', ['sale_id' => $saleId]);

            return response()->json(['success' => false, 'message' => __('messages.pix_sale_not_found')], 404);
        }

        // O webhook é apenas um gatilho. A confirmação é sempre consultada na API autenticada.
        $transactionService = RendixPixService::fromPaymentMethod($this->gateway, $transaction->environment);
        $this->reconciler->sync($transaction, $transactionService);

        return response()->json(['success' => true]);
    }

    public function terms(): Response
    {
        if (!$this->gateway?->active || !$this->rendix->isConfigured()) {
            abort(404);
        }

        try {
            $response = $this->rendix->getTermsDocument();
        } catch (\Throwable $e) {
            Log::warning('Rendix Pix terms document failed', ['message' => $e->getMessage()]);
            abort(502, __('messages.rendix_terms_load_failed'));
        }
        $contents = base64_decode((string) data_get($response, 'data.fileContents', ''), true);

        if (!$response['ok'] || $contents === false || !str_starts_with($contents, '%PDF')) {
            abort(502, __('messages.rendix_terms_load_failed'));
        }

        $filename = basename((string) data_get($response, 'data.fileDownloadName', 'termos-rendix.pdf'));

        return response($contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function createTransaction(Order $order): ?PaymentTransaction
    {
        $transaction = $order->paymentTransactions()->create([
            'provider' => RendixPixService::PROVIDER,
            'environment' => $this->rendix->environment(),
            'control_number' => 'SAX-PIX-' . $order->id . '-' . strtoupper(Str::random(8)),
            'status' => 'pending',
            'foreign_currency' => 'USD',
            'foreign_amount' => number_format((float) $order->total, 2, '.', ''),
        ]);

        try {
            $response = $this->rendix->createSale(
                $order,
                $transaction,
                route('rendix.pix.webhook'),
            );
        } catch (\Throwable $e) {
            $this->markCreationFailed($transaction, $e->getMessage());
            return $transaction->fresh();
        }

        if (!$response['ok']) {
            $message = trim((string) data_get($response, 'data.message', ''));
            $this->markCreationFailed(
                $transaction,
                $message !== '' ? $message : __('messages.pix_sale_creation_failed'),
                (string) $response['status'],
            );

            return $transaction->fresh();
        }

        $sale = $this->rendix->extractSaleData($response['data']);
        $saleId = trim((string) data_get($sale, 'saleId', ''));
        $pix = trim((string) data_get($sale, 'pixCopyPaste', ''));
        $qr = trim((string) data_get($sale, 'qrCodeBase64', ''));

        if ($saleId === '' || $pix === '' || $qr === '') {
            $this->markCreationFailed($transaction, __('messages.pix_incomplete_sale'));

            return $transaction->fresh();
        }

        $expiration = data_get($sale, 'qrCodeExpiration');
        try {
            $expiresAt = $expiration ? Carbon::parse((string) $expiration) : now()->addMinutes(5);
        } catch (\Throwable) {
            $expiresAt = now()->addMinutes(5);
        }

        $transaction->update([
            'external_id' => $saleId,
            'status' => 'pending',
            'provider_status' => '2',
            'national_currency' => 'BRL',
            'national_amount' => data_get($sale, 'priceNationalCurrency'),
            'exchange_rate' => data_get($sale, 'vetTax'),
            'pix_copy_paste' => $pix,
            'qr_code_base64' => preg_replace('#^data:image/[^;]+;base64,#i', '', $qr),
            'expires_at' => $expiresAt,
            'provider_payload' => $sale,
        ]);

        $order->update([
            'payment_status' => 'pending',
            'payment_response_code' => '2',
            'payment_response_message' => __('messages.pix_generated_waiting_payment'),
            'payment_currency' => 'BRL',
            'payment_amount' => data_get($sale, 'priceNationalCurrency'),
            'payment_exchange_rate' => data_get($sale, 'vetTax'),
            'payment_failed_at' => null,
        ]);

        return $transaction->fresh();
    }

    private function markCreationFailed(
        PaymentTransaction $transaction,
        string $message,
        ?string $code = null,
    ): void {
        $transaction->update([
            'status' => 'failed',
            'failure_code' => $code,
            'failure_message' => $message,
        ]);

        $transaction->order()->update([
            'payment_response_code' => $code,
            'payment_response_message' => $message,
            'payment_failed_at' => now(),
        ]);

        if ($transaction->order) {
            $this->stockReservations->releaseOrder($transaction->order, 'rendix_creation_failed');
        }

        $order = $transaction->order;
        $this->events->record(
            'payment',
            __('messages.pix_generation_failure_title'),
            $message,
            'error',
            $order?->user_id,
            $transaction->order_id,
            $transaction->control_number,
        );

        Log::error('Rendix Pix sale creation failed', [
            'order_id' => $transaction->order_id,
            'transaction_id' => $transaction->id,
            'message' => $message,
        ]);
    }

    private function authorizeOrder(Order $order): void
    {
        if (!auth()->check() || (int) auth()->id() !== (int) $order->user_id) {
            abort(403, __('messages.order_access_denied'));
        }
    }

    private function requiresCpfRetry(?PaymentTransaction $transaction): bool
    {
        return $transaction !== null
            && (
                $transaction->status === 'cpf_mismatch_refund'
                || in_array((string) $transaction->provider_status, ['8', '16'], true)
            );
    }

    private function syncOrderCpfFromUser(Order $order): bool
    {
        $user = auth()->user();
        $cpf = (string) $user?->document;
        $documentType = CustomerDocument::inferType(
            $user?->document_type,
            $cpf,
            $user?->phone_country,
        );

        if ($documentType !== CustomerDocument::CPF || !CustomerDocument::isValidCpf($cpf)) {
            return false;
        }

        $order->update([
            'document' => CustomerDocument::format($cpf, CustomerDocument::CPF),
            'document_type' => CustomerDocument::CPF,
        ]);
        $order->refresh();

        return true;
    }
}
