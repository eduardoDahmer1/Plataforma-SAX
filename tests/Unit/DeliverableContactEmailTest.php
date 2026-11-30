<?php

namespace Tests\Unit;

use App\Rules\DeliverableContactEmail;
use Tests\TestCase;

class DeliverableContactEmailTest extends TestCase
{
    public function test_disposable_email_domains_are_rejected(): void
    {
        $messages = [];

        (new DeliverableContactEmail)->validate(
            'email',
            'bot@mailinator.com',
            function (string $message) use (&$messages): void {
                $messages[] = $message;
            }
        );

        $this->assertNotEmpty($messages);
    }

    public function test_normal_email_passes_the_additional_check_in_tests(): void
    {
        $messages = [];

        (new DeliverableContactEmail)->validate(
            'email',
            'cliente@gmail.com',
            function (string $message) use (&$messages): void {
                $messages[] = $message;
            }
        );

        $this->assertSame([], $messages);
    }
}
