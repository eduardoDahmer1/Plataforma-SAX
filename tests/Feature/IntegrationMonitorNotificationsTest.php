<?php

namespace Tests\Feature;

use App\Mail\IntegrationAlertMail;
use App\Models\IntegrationRun;
use App\Models\User;
use App\Services\IntegrationMonitorService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class IntegrationMonitorNotificationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_integration_only_sends_an_email_after_24_hours(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['user_type' => User::TYPE_ADMIN_MASTER]);
        $customer = User::factory()->create(['user_type' => User::TYPE_CUSTOMER]);
        $failureAt = now();

        $service = app(IntegrationMonitorService::class);
        $service->report($this->payload('failed', 'run-1', [
            'occurred_at' => $failureAt->toIso8601String(),
            'error_code' => 'catalog_timeout',
            'error_message' => 'El catálogo no respondió a tiempo.',
        ]));
        $service->report($this->payload('failed', 'run-2', [
            'occurred_at' => $failureAt->copy()->addHours(2)->toIso8601String(),
            'error_code' => 'catalog_timeout',
            'error_message' => 'El catálogo continúa sin responder.',
        ]));

        Mail::assertNothingSent();

        Carbon::setTestNow($failureAt->copy()->addDay()->addMinute());
        $service->checkForStaleIntegrations();
        Carbon::setTestNow();

        Mail::assertSent(IntegrationAlertMail::class, function (IntegrationAlertMail $mail) use ($admin) {
            return $mail->hasTo($admin->email)
                && $mail->type === 'integration_failed'
                && $mail->details['error_code'] === 'catalog_timeout';
        });
        Mail::assertNotSent(IntegrationAlertMail::class, function (IntegrationAlertMail $mail) use ($customer) {
            return $mail->hasTo($customer->email);
        });

        $this->assertDatabaseHas('notifications', [
            'user_id' => $admin->id,
            'type' => 'integration_failed',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $customer->id,
            'type' => 'integration_failed',
        ]);
    }

    public function test_recovery_does_not_send_an_email(): void
    {
        Mail::fake();
        User::factory()->create(['user_type' => 1]);

        $service = app(IntegrationMonitorService::class);
        $service->report($this->payload('failed', 'run-1', [
            'error_code' => 'catalog_timeout',
            'error_message' => 'Falha temporária.',
        ]));
        $service->report($this->payload('succeeded', 'run-2', [
            'duration_seconds' => 18,
        ]));

        Mail::assertNothingSent();
    }

    public function test_normal_success_does_not_send_an_email(): void
    {
        Mail::fake();
        User::factory()->create(['user_type' => 1]);

        $service = app(IntegrationMonitorService::class);
        $service->report($this->payload('started', 'run-1'));
        $service->report($this->payload('succeeded', 'run-1', [
            'duration_seconds' => 12,
        ]));

        Mail::assertNothingSent();
    }

    public function test_only_the_ten_most_recent_runs_are_retained(): void
    {
        $service = app(IntegrationMonitorService::class);

        foreach (range(1, 12) as $runNumber) {
            $service->report($this->payload('succeeded', 'run-'.$runNumber, [
                'occurred_at' => now()->addMinutes($runNumber)->toIso8601String(),
                'duration_seconds' => $runNumber,
            ]));
        }

        $this->assertSame(10, IntegrationRun::query()->count());
        $this->assertDatabaseMissing('integration_runs', ['run_id' => 'run-1']);
        $this->assertDatabaseMissing('integration_runs', ['run_id' => 'run-2']);
        $this->assertDatabaseHas('integration_runs', ['run_id' => 'run-12']);
    }

    private function payload(string $event, string $runId, array $extra = []): array
    {
        return array_merge([
            'source' => 'catalog',
            'name' => 'Integração de produtos',
            'event' => $event,
            'run_id' => $runId,
            'occurred_at' => now()->toIso8601String(),
            'metadata' => [],
        ], $extra);
    }
}
