<?php

namespace Tests\Feature;

use App\Mail\OrderPaidMail;
use App\Models\Order;
use App\Services\StoreControlService;
use App\Support\OrderPaymentPresentation as Copy;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class OrderPaymentPresentationTest extends TestCase
{
    private string $viewDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        \Illuminate\Support\Facades\Schema::create('attributes', function (\Illuminate\Database\Schema\Blueprint $table) { $table->id(); });
        \Illuminate\Support\Facades\Schema::create('currencies', function (\Illuminate\Database\Schema\Blueprint $table) { $table->id(); $table->string('sign')->nullable(); });
        config(['mail.mailers.array' => ['transport' => 'array']]);
        config(['orders.validation_notice_from' => '2026-12-14T15:17:21+00:00']);
        // Translation fixtures are in memory only; production translations are delivered as manual SQL.
        foreach (['es', 'pt_BR', 'en'] as $locale) {
            app('translator')->addLines([
                'messages.payment_registered_title' => match ($locale) {
                    'es' => 'Pago registrado correctamente',
                    'en' => 'Payment registered successfully',
                    default => 'Pagamento registrado corretamente',
                },
                'messages.order_validation_pickup' => $locale.' pickup validation',
                'messages.order_validation_shipping' => $locale.' shipping validation',
                'messages.order_validation_delivery' => $locale.' delivery validation',
                'messages.order_payment_tracking' => $locale.' neutral tracking',
                'messages.order_internal_validation' => $locale.' order validation',
                'messages.status_processing' => $locale.' processing',
                'messages.status_shipped' => $locale.' shipped',
                'messages.status_completed' => $locale.' completed',
                'messages.status_canceled' => $locale.' canceled',
                'messages.status_failed' => $locale.' failed',
                'messages.status_pending' => $locale.' pending',
            ], $locale);
        }
        $this->viewDirectory = sys_get_temp_dir().'/sax-payment-views-'.uniqid();
        File::ensureDirectoryExists($this->viewDirectory.'/layout');
        foreach (['checkout', 'email', 'dashboard'] as $layout) {
            File::put($this->viewDirectory.'/layout/'.$layout.'.blade.php', '@yield("title") @yield("content")');
        }
        app('view')->getFinder()->prependLocation($this->viewDirectory);
    }

    protected function tearDown(): void
    {
        if (isset($this->viewDirectory)) File::deleteDirectory($this->viewDirectory);
        parent::tearDown();
    }

    private function order(array $attributes = []): Order
    {
        $order = new Order(array_merge([
            'status' => 'paid', 'payment_status' => 'paid', 'shipping' => '3',
            'locale' => 'es', 'payment_method' => 'bancard_v2', 'name' => 'Cliente', 'total' => 100,
        ], $attributes));
        $order->id = 1;
        $order->created_at = '2026-12-15 10:00:00';
        $order->setRelation('receipt', null);
        foreach (['paymentTransactions', 'paymentProofs', 'stockReservations', 'orderNotes'] as $relation) {
            $order->setRelation($relation, new \Illuminate\Database\Eloquent\Collection());
        }
        $order->setRelation('items', new \Illuminate\Database\Eloquent\Collection());
        return $order;
    }

    public function test_new_paid_orders_distinguish_pickup_shipping_and_unknown_delivery_in_all_languages(): void
    {
        foreach (['es', 'pt_BR', 'en'] as $locale) {
            foreach (['3' => 'pickup', '1' => 'shipping', '2' => 'shipping', '' => 'delivery'] as $shipping => $expected) {
                $order = $this->order(['shipping' => (string) $shipping]);
                $before = $order->getAttributes();
                $this->assertSame($locale.' '.$expected.' validation', Copy::description($order, $locale));
                $this->assertSame($locale.' order validation', Copy::statusLabel($order, $locale));
                $this->assertSame($before, $order->getAttributes());
            }
        }
    }

    public function test_existing_paid_orders_are_neutral_even_when_whatsapp_validation_was_not_recorded(): void
    {
        $order = $this->order(['status' => 'pending']);
        $order->created_at = '2026-12-14 12:17:20';
        $this->assertFalse(Copy::needsValidationNotice($order));
        $this->assertSame('es neutral tracking', Copy::description($order, 'es'));
        $this->assertSame('Pago registrado correctamente', Copy::statusLabel($order, 'es'));
        $order->created_at = '2026-12-14 12:17:21';
        $this->assertTrue(Copy::needsValidationNotice($order));
    }

    public function test_fulfillment_and_unsuccessful_orders_keep_their_real_status(): void
    {
        foreach (['processing', 'shipped', 'completed', 'delivered', 'canceled', 'cancelled', 'failed'] as $status) {
            $order = $this->order(['status' => $status]);
            $expected = match ($status) {'delivered' => 'completed', 'cancelled' => 'canceled', default => $status};
            $this->assertSame('es '.$expected, Copy::statusLabel($order, 'es'));
            $this->assertSame('es neutral tracking', Copy::description($order, 'es'));
        }
        $this->assertSame('es pending', Copy::statusLabel($this->order(['status' => 'pending', 'payment_status' => 'pending']), 'es'));
    }

    public function test_success_screen_renders_order_context_without_confirming_internal_validation(): void
    {
        app()->setLocale('es');
        $html = view('payment.bancard-v2-success', [
            'order' => $this->order(), 'transactionDateTime' => '15/12/2026',
            'shopProcessId' => '123', 'amount' => 100, 'responseDescription' => 'Transaction approved',
        ])->render();
        $this->assertStringContainsString('Pago registrado correctamente', $html);
        $this->assertStringContainsString('es pickup validation', $html);
        $this->assertStringNotContainsString('Pagamento aprovado</h1>', $html);
    }

    public function test_email_uses_order_locale_and_keeps_existing_orders_neutral(): void
    {
        foreach (['es', 'pt_BR', 'en'] as $locale) {
            $order = $this->order(['locale' => $locale]);
            $mail = new OrderPaidMail($order);
            $this->assertStringStartsWith(Copy::title($locale), $mail->envelope()->subject);
            $html = $mail->render();
            $this->assertStringContainsString($locale.' pickup validation', $html);
            $order->created_at = '2026-01-01';
            $this->assertStringContainsString($locale.' neutral tracking', (new OrderPaidMail($order))->render());
        }
    }

    public function test_country_select_localizes_and_keeps_legacy_international_selection_when_geonames_is_disabled(): void
    {
        $this->partialMock(StoreControlService::class)->shouldReceive('enabled')->with('geonames')->andReturn(false);
        app()->setLocale('es');
        $html = Blade::render('<x-country-options selected="paraguai" />');
        $this->assertStringContainsString('Paraguay', $html);
        $this->assertStringNotContainsString('Paraguai', $html);
        $html = Blade::render('<x-country-options selected="Alemanha" />');
        $this->assertMatchesRegularExpression('/value="DE"[^>]*selected/s', $html);
        $this->assertStringContainsString('Alemania', $html);
    }
    public function test_order_detail_and_history_render_new_and_historical_messages(): void
    {
        app()->setLocale('es');
        foreach ([false, true] as $historical) {
            $order = $this->order(['shipping' => '2', 'country' => 'paraguai']);
            if ($historical) $order->created_at = '2026-01-01';
            $html = view('users.order', ['order' => $order, 'errors' => new \Illuminate\Support\ViewErrorBag()])->render();
            $this->assertStringContainsString('Pago registrado correctamente', $html);
            $this->assertStringContainsString($historical ? 'es neutral tracking' : 'es shipping validation', $html);
            $this->assertStringContainsString('Paraguay', $html);
            $this->assertStringNotContainsString('Pagamento confirmado.', $html);
            $html = view('users.orders', ['orders' => collect([$order])])->render();
            $this->assertStringContainsString($historical ? 'Pago registrado correctamente' : 'es order validation', $html);
        }
    }
    public function test_saved_address_displays_localized_name_and_edits_with_the_existing_storage_value(): void
    {
        app()->setLocale('es');
        $address = new \App\Models\UserAddress(['country' => 'Paraguay', 'street' => 'Calle', 'number' => '1']);
        $address->id = 1;
        $html = view('users.addresses', [
            'addresses' => collect([$address]), 'errors' => new \Illuminate\Support\ViewErrorBag(),
        ])->render();
        $this->assertStringContainsString('Paraguay', $html);
        $this->assertMatchesRegularExpression('/data-address="([^"]+)"/', $html);
        preg_match('/data-address="([^"]+)"/', $html, $match);
        $payload = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
        $this->assertSame('paraguai', $payload['country']);
        $this->assertSame('Paraguay', $address->country);
        $this->assertSame(1, $payload['id']);
    }
    public function test_payment_notification_changes_only_customer_copy(): void
    {
        $admins = \Mockery::mock(\App\Services\AdminNotificationService::class);
        $customers = \Mockery::mock(\App\Services\CustomerNotificationService::class);
        $admins->shouldReceive('notifyAdmins')->once()->withArgs(fn ($type, $title, $message, $url, $data) => $type === 'payment_paid' && $title === 'Pagamento aprovado');
        $customers->shouldReceive('notifyUser')->once()->withArgs(fn ($user, $type, $title, $message, $url, $data) => $type === 'customer_payment_paid' && $title === 'Pagamento registrado corretamente' && str_contains($message, 'foi registrado'));
        $order = $this->order(['payment_status' => 'pending']);
        $order->syncOriginal();
        $order->payment_status = 'paid';
        $order->syncChanges();
        $before = $order->getAttributes();
        (new \App\Observers\OrderObserver($admins, $customers))->updated($order);
        $this->assertSame($before, $order->getAttributes());
    }
}
