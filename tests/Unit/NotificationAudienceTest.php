<?php

namespace Tests\Unit;

use App\Models\Notification;
use PHPUnit\Framework\TestCase;

class NotificationAudienceTest extends TestCase
{
    public function test_integration_alerts_are_never_visible_to_customers(): void
    {
        foreach (['integration_failed', 'integration_stale', 'integration_recovered'] as $type) {
            $notification = new Notification(['type' => $type]);

            $this->assertFalse($notification->isVisibleToCustomer());
        }
    }

    public function test_customer_notifications_remain_visible(): void
    {
        foreach (['customer_order_created', 'customer_password_changed', 'new_coupon'] as $type) {
            $notification = new Notification(['type' => $type]);

            $this->assertTrue($notification->isVisibleToCustomer());
        }
    }
}
