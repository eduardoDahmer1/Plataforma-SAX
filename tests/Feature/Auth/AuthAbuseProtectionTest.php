<?php

namespace Tests\Feature\Auth;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuthAbuseProtectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Use a minimal in-memory schema, avoiding unrelated legacy migrations.
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
        });
        Schema::create('system_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('maintenance')->default(false);
        });
    }

    public function test_login_attempts_are_limited_even_when_the_visitor_header_changes(): void
    {
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->withHeader('CF-Connecting-IP', '192.0.2.'.$attempt)
                ->postJson('/login', [
                    'email' => 'probe@example.com',
                    'password' => 'wrong-password',
                ])->assertStatus(422);
        }

        $this->withHeader('CF-Connecting-IP', '192.0.2.11')
            ->postJson('/login', [
                'email' => ' PROBE@example.com ',
                'password' => 'wrong-password',
            ])->assertStatus(429)->assertHeader('Retry-After');

        $this->assertGuest();
    }

    public function test_password_recovery_attempts_are_limited_per_email(): void
    {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->withHeader('CF-Connecting-IP', '192.0.2.'.$attempt)
                ->postJson('/forgot-password', ['email' => 'unknown@example.com'])
                ->assertStatus(422);
        }

        $this->withHeader('CF-Connecting-IP', '192.0.2.4')
            ->postJson('/forgot-password', ['email' => 'unknown@example.com'])
            ->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_changing_emails_does_not_bypass_the_ip_limits(): void
    {
        foreach (['/login' => 10, '/forgot-password' => 5, '/reset-password' => 10] as $path => $limit) {
            for ($attempt = 1; $attempt <= $limit; $attempt++) {
                $this->postJson($path, [
                    'email' => 'unknown'.$attempt.'@example.com',
                    'password' => 'wrong-password',
                ])->assertStatus(422);
            }

            $this->postJson($path, [
                'email' => 'another@example.com',
                'password' => 'wrong-password',
            ])->assertStatus(429)->assertHeader('Retry-After');
        }
    }

    public function test_password_reset_attempts_are_limited_per_email(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withHeader('CF-Connecting-IP', '192.0.2.'.$attempt)
                ->postJson('/reset-password', ['email' => 'unknown@example.com'])
                ->assertStatus(422);
        }

        $this->withHeader('CF-Connecting-IP', '192.0.2.6')
            ->postJson('/reset-password', ['email' => 'unknown@example.com'])
            ->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_reported_probe_cannot_create_an_account_or_send_welcome_mail(): void
    {
        Notification::fake();

        $this->postJson('/register', [
            'name' => 'Enum Probe',
            'email' => 'probe@example.com',
            'document' => 'ABC12345',
            'phone_country' => '595',
            'phone_number' => '981123456',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertStatus(422)->assertJsonValidationErrors('name');

        $this->assertDatabaseMissing('users', ['email' => 'probe@example.com']);
        Notification::assertNothingSent();
        $this->assertGuest();
    }
}
