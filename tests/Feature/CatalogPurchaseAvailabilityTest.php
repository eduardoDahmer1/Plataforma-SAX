<?php

namespace Tests\Feature;

use App\Models\IntegrationMonitor;
use App\Services\CatalogIntegrationAvailabilityService;
use App\Models\SystemSetting;
use App\Services\StoreControlService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CatalogPurchaseAvailabilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Cache::flush();

        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('maintenance')->default(false);
            foreach ((new StoreControlService())->defaults() as $field => $default) {
                if ($field === 'store_profile') {
                    $table->string($field)->default($default);
                } else {
                    $table->boolean($field)->default($default);
                }
            }
            $table->timestamp('purchase_test_until')->nullable();
            $table->unsignedBigInteger('purchase_test_activated_by')->nullable();
            $table->timestamps();
        });
        SystemSetting::query()->create(['maintenance' => false, 'checkout_enabled' => false]);
        (require database_path('migrations/2026_07_31_110000_create_integration_monitoring_tables.php'))->up();
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    private function enableCheckout(): void
    {
        SystemSetting::query()->first()->update(['checkout_enabled' => true]);
        app(StoreControlService::class)->clearCache();
    }

    public function test_recent_healthy_heartbeat_keeps_purchases_available(): void
    {
        $this->monitor(['status' => 'healthy', 'last_heartbeat_at' => now()]);

        $this->assertTrue(app(CatalogIntegrationAvailabilityService::class)->isAvailable());
    }

    public function test_failed_monitor_blocks_purchases(): void
    {
        $this->monitor([
            'status' => 'failed',
            'last_heartbeat_at' => now(),
            'error_code' => 'upstream_http_500',
        ]);

        $this->assertFalse(app(CatalogIntegrationAvailabilityService::class)->isAvailable());
    }

    public function test_expired_heartbeat_blocks_even_before_scheduler_marks_it_stale(): void
    {
        config(['services.integration_monitor.failure_alert_after_minutes' => 60]);
        $this->monitor([
            'status' => 'running',
            'last_heartbeat_at' => now()->subMinutes(61),
        ]);

        $this->assertFalse(app(CatalogIntegrationAvailabilityService::class)->isAvailable());
    }

    public function test_enabled_checkout_allows_purchases_with_a_failed_monitor_and_keeps_diagnostics(): void
    {
        $this->monitor([
            'status' => 'failed',
            'last_heartbeat_at' => now(),
            'error_code' => 'upstream_http_500',
        ]);
        $this->enableCheckout();

        $status = app(CatalogIntegrationAvailabilityService::class)->status();
        $this->assertTrue($status['available']);
        $this->assertFalse($status['actual_available']);
        $this->assertSame('upstream_http_500', $status['code']);
        $this->assertSame('failed', $status['monitor_status']);
        $this->assertFalse($status['temporary_test']);
    }

    public function test_enabled_checkout_allows_purchases_without_a_report_or_with_a_stale_heartbeat(): void
    {
        $this->enableCheckout();
        $this->assertTrue((new CatalogIntegrationAvailabilityService(app(StoreControlService::class)))->isAvailable());

        $this->monitor(['status' => 'running', 'last_heartbeat_at' => now()->subDays(2)]);
        $status = (new CatalogIntegrationAvailabilityService(app(StoreControlService::class)))->status();
        $this->assertTrue($status['available']);
        $this->assertFalse($status['actual_available']);
        $this->assertSame('heartbeat_stale', $status['code']);
    }

    public function test_checkout_and_payment_middleware_allow_enabled_features_despite_integration_failure(): void
    {
        $this->monitor(['status' => 'failed', 'last_heartbeat_at' => now()]);
        $this->enableCheckout();

        // Exercise the guards used by checkout and payment routes without charging a customer.
        foreach (['checkout', 'deposit', 'bancard', 'pix'] as $feature) {
            Route::match(['get', 'post'], '/availability-test/'.$feature, fn () => response()->json(['allowed' => true]))
                ->middleware(['store.feature:checkout', 'store.feature:'.$feature, 'catalog.healthy']);
            $this->getJson('/availability-test/'.$feature)->assertOk()->assertJson(['allowed' => true]);
            $this->postJson('/availability-test/'.$feature)->assertOk();
        }
    }

    public function test_manual_pause_still_blocks_checkout_even_when_integration_is_healthy(): void
    {
        $this->monitor(['status' => 'healthy', 'last_heartbeat_at' => now()]);
        Route::post('/availability-test/checkout', fn () => response()->json(['allowed' => true]))
            ->middleware(['store.feature:checkout', 'catalog.healthy']);

        $this->postJson('/availability-test/checkout')->assertStatus(503)
            ->assertJson(['code' => 'store_feature_disabled', 'feature' => 'checkout']);
    }

    public function test_disabled_payment_method_stays_blocked_with_checkout_enabled(): void
    {
        $this->enableCheckout();
        SystemSetting::query()->first()->update(['pix_enabled' => false]);
        app(StoreControlService::class)->clearCache();
        Route::post('/availability-test/pix', fn () => response()->json(['allowed' => true]))
            ->middleware(['store.feature:checkout', 'store.feature:pix', 'catalog.healthy']);

        $this->postJson('/availability-test/pix')->assertStatus(503)
            ->assertJson(['code' => 'store_feature_disabled', 'feature' => 'pix']);
    }

    private function monitor(array $attributes): IntegrationMonitor
    {
        return IntegrationMonitor::query()->create($attributes + [
            'source' => 'catalog',
            'name' => 'Integração de produtos',
        ]);
    }
}
