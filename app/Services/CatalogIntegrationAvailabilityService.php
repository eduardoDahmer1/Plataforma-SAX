<?php

namespace App\Services;

use App\Models\IntegrationMonitor;
use Illuminate\Support\Facades\Schema;
use Throwable;

class CatalogIntegrationAvailabilityService
{
    private ?array $memoizedStatus = null;

    public function __construct(private StoreControlService $storeControls)
    {
    }

    /**
     * Fonte única para a disponibilidade comercial do catálogo.
     * O checkout habilitado no controle da loja tem prioridade sobre falhas
     * do integrador. O estado real permanece disponível para o painel.
     */
    public function status(): array
    {
        if ($this->memoizedStatus !== null) {
            return $this->memoizedStatus;
        }

        $status = $this->rawStatus();
        $temporaryTest = $this->storeControls->temporaryPurchaseTestStatus();
        $status['actual_available'] = (bool) $status['available'];
        $status['manual_checkout_enabled'] = $this->storeControls->enabled('checkout');

        if ($status['manual_checkout_enabled']) {
            $status['available'] = true;
        }

        if ($temporaryTest['active']) {
            $status['available'] = true;
            $status['temporary_test'] = true;
            $status['temporary_test_until'] = $temporaryTest['expires_at'];
            $status['temporary_test_remaining_seconds'] = $temporaryTest['remaining_seconds'];
        } else {
            $status['temporary_test'] = false;
        }

        return $this->memoizedStatus = $status;
    }

    public function isAvailable(): bool
    {
        return (bool) $this->status()['available'];
    }

    private function rawStatus(): array
    {
        try {
            if (! Schema::hasTable('integration_monitors')) {
                return $this->unavailable('monitor_not_initialized');
            }

            $monitor = IntegrationMonitor::query()->where('source', 'catalog')->first();

            if (! $monitor || ! $monitor->last_heartbeat_at) {
                return $this->unavailable('never_reported');
            }

            if (in_array($monitor->status, ['failed', 'stale', 'never_reported'], true)) {
                return $this->unavailable(
                    $monitor->error_code ?: $monitor->status,
                    $monitor
                );
            }

            $staleAfterMinutes = max(
                30,
                (int) config('services.integration_monitor.failure_alert_after_minutes', 1440)
            );

            if ($monitor->last_heartbeat_at->lt(now()->subMinutes($staleAfterMinutes))) {
                return $this->unavailable('heartbeat_stale', $monitor);
            }

            return [
                'available' => true,
                'code' => null,
                'monitor_status' => $monitor->status,
                'last_heartbeat_at' => $monitor->last_heartbeat_at,
            ];
        } catch (Throwable $exception) {
            report($exception);

            return $this->unavailable('monitor_unavailable');
        }
    }

    private function unavailable(string $code, ?IntegrationMonitor $monitor = null): array
    {
        return [
            'available' => false,
            'code' => $code,
            'monitor_status' => $monitor?->status,
            'last_heartbeat_at' => $monitor?->last_heartbeat_at,
        ];
    }
}
