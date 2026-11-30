<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Cache;

class DeliverableContactEmail implements ValidationRule
{
    private const DISPOSABLE_DOMAINS = [
        '10minutemail.com',
        'dispostable.com',
        'emailondeck.com',
        'fakeinbox.com',
        'guerrillamail.com',
        'maildrop.cc',
        'mailinator.com',
        'mailnesia.com',
        'moakt.com',
        'sharklasers.com',
        'temp-mail.org',
        'tempmail.com',
        'throwawaymail.com',
        'trashmail.com',
        'yopmail.com',
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $email = mb_strtolower(trim((string) $value));
        $domain = strrchr($email, '@');
        $domain = $domain === false ? '' : ltrim($domain, '@');

        if ($domain === '' || in_array($domain, self::DISPOSABLE_DOMAINS, true)) {
            $fail('Informe um e-mail válido e permanente.');

            return;
        }

        if (app()->environment('testing')) {
            return;
        }

        $hasMailServer = Cache::remember(
            'contact-mail-domain:'.hash('sha256', $domain),
            now()->addHours(6),
            static fn (): bool => checkdnsrr($domain, 'MX') || checkdnsrr($domain, 'A') || checkdnsrr($domain, 'AAAA')
        );

        if (! $hasMailServer) {
            $fail('O domínio deste e-mail não parece receber mensagens. Confira o endereço informado.');
        }
    }
}
