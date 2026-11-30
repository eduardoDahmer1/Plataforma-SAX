<?php

namespace Tests\Unit;

use App\Services\ContactFormProtectionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ContactFormProtectionServiceTest extends TestCase
{
    public function test_it_blocks_the_spam_patterns_seen_in_contacts(): void
    {
        $service = app(ContactFormProtectionService::class);

        $this->assertNotNull($service->suspiciousContentReason(
            'EDWARDECOWN',
            'The $150,000,000 Jackpot is Heading to Happiness https://telegra.ph/Win-a-prize'
        ));
        $this->assertNotNull($service->suspiciousContentReason(
            'PETERHAG',
            '<a href="https://spam.example">Online consultation</a>'
        ));
        $this->assertNull($service->suspiciousContentReason(
            'Maria da Silva',
            'Gostaria de saber se o produto está disponível na loja de Ciudad del Este.'
        ));
    }

    public function test_token_honeypot_and_context_are_validated(): void
    {
        config()->set('services.contact_forms.minimum_fill_seconds', 1);
        $this->travel(2)->seconds();

        $service = app(ContactFormProtectionService::class);
        $session = app('session')->driver();
        $displayRequest = Request::create('/contato', 'GET');
        $displayRequest->setLaravelSession($session);
        $token = $service->issue($displayRequest, 'contact');
        $this->travel(2)->seconds();

        $validRequest = Request::create('/contato', 'POST', [
            '_contact_token' => $token,
            'company_website' => '',
        ]);
        $validRequest->setLaravelSession($session);
        $this->assertNull($service->validationError($validRequest, 'contact'));
        $this->assertNotNull($service->validationError($validRequest, 'newsletter'));

        $honeypot = Request::create('/contato', 'POST', [
            '_contact_token' => $token,
            'company_website' => 'https://bot.example',
        ]);
        $honeypot->setLaravelSession($session);
        $this->assertNotNull($service->validationError($honeypot, 'contact'));
    }

    public function test_identical_submissions_are_deduplicated_for_one_day(): void
    {
        Cache::flush();
        $service = app(ContactFormProtectionService::class);

        $this->assertNotNull($service->reserveSubmission('client@example.com', 'Mensagem repetida', 1));
        $this->assertNull($service->reserveSubmission('CLIENT@example.com', 'Mensagem repetida', 1));
    }
}
