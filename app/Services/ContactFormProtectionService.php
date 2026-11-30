<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ContactFormProtectionService
{
    private const SESSION_KEY = 'contact_form_protection.tokens';

    private const TOKEN_TTL_SECONDS = 43200;

    public function issue(Request $request, string $context): string
    {
        if (! $request->hasSession()) {
            return Str::random(48);
        }

        $now = now()->timestamp;
        $tokens = collect($request->session()->get(self::SESSION_KEY, []))
            ->filter(fn ($data) => is_array($data)
                && is_numeric($data['issued_at'] ?? null)
                && (int) $data['issued_at'] >= $now - self::TOKEN_TTL_SECONDS)
            ->take(-8)
            ->all();

        $token = Str::random(48);
        $tokens[hash('sha256', $token)] = [
            'issued_at' => $now,
            'context' => $context,
        ];
        $request->session()->put(self::SESSION_KEY, $tokens);

        return $token;
    }

    public function validationError(Request $request, string $context): ?string
    {
        if (filled($request->input('company_website'))) {
            $this->logRejection($request, 'honeypot', $context);

            return 'Não foi possível validar o formulário. Atualize a página e tente novamente.';
        }

        $token = trim((string) $request->input('_contact_token'));
        $tokenData = $request->session()->get(self::SESSION_KEY.'.'.hash('sha256', $token));
        $issuedAt = is_array($tokenData) ? ($tokenData['issued_at'] ?? null) : null;
        $elapsed = is_numeric($issuedAt) ? now()->timestamp - (int) $issuedAt : null;
        $minimumSeconds = $context === 'newsletter'
            ? 1
            : max(1, (int) config('services.contact_forms.minimum_fill_seconds', 3));

        if ($token === ''
            || ! is_array($tokenData)
            || ! hash_equals((string) ($tokenData['context'] ?? ''), $context)
            || $elapsed === null
            || $elapsed < $minimumSeconds
            || $elapsed > self::TOKEN_TTL_SECONDS) {
            $this->logRejection($request, 'invalid-form-token', $context);

            return 'O formulário expirou ou foi enviado rápido demais. Atualize a página e tente novamente.';
        }

        return null;
    }

    public function suspiciousContentReason(string $name, string $message): ?string
    {
        $content = trim($name.' '.$message);
        $normalized = Str::lower(Str::ascii($content));

        if (preg_match('/<\/?[a-z][^>]*>|\[(?:url|link)[^\]]*\]/iu', $content)) {
            return 'O formulário não aceita códigos HTML ou links formatados.';
        }

        $urlCount = preg_match_all('/(?:https?:\/\/|www\.|(?:[a-z0-9-]+\.)+(?:com|net|org|info|biz|xyz|top|online|site|ru|cn|ph)(?:\/|\b))/iu', $content);
        if ($urlCount > 1) {
            return 'A mensagem contém links demais. Remova os links e tente novamente.';
        }

        $spamTerms = [
            'backlink', 'casino', 'cryptocurrency investment', 'guest post', 'jackpot',
            'lottery', 'online consultation', 'promo code', 'seo service', 'telegram',
            'telegraph.ph', 'viagra', 'win-a-', 'winner', 'you have won',
        ];
        if (Str::contains($normalized, $spamTerms)) {
            return 'A mensagem foi identificada como conteúdo promocional ou suspeito.';
        }

        if (preg_match('/(?:[$€£]\s*)?\d{1,3}(?:[.,]\d{3}){2,}/u', $content)
            && preg_match('/\b(?:prize|premio|jackpot|winner|ganador|ganhador|million)\b/iu', $normalized)) {
            return 'A mensagem foi identificada como conteúdo promocional ou suspeito.';
        }

        return null;
    }

    public function reserveSubmission(string $email, string $message, int $type): ?string
    {
        $fingerprint = hash('sha256', mb_strtolower(trim($email)).'|'.trim($message).'|'.$type);
        $key = 'contact-submission:'.$fingerprint;

        return Cache::add($key, true, now()->addDay()) ? $key : null;
    }

    public function releaseReservation(?string $key): void
    {
        if ($key) {
            Cache::forget($key);
        }
    }

    public function consume(Request $request): void
    {
        $token = trim((string) $request->input('_contact_token'));
        if ($token !== '') {
            $request->session()->forget(self::SESSION_KEY.'.'.hash('sha256', $token));
        }
    }

    private function visitorIp(Request $request): string
    {
        $cloudflareIp = trim((string) $request->header('CF-Connecting-IP'));

        return filter_var($cloudflareIp, FILTER_VALIDATE_IP) ? $cloudflareIp : (string) $request->ip();
    }

    private function logRejection(Request $request, string $reason, string $context): void
    {
        Log::notice('Formulário público bloqueado pela proteção antiabuso.', [
            'reason' => $reason,
            'context' => $context,
            'ip_hash' => hash('sha256', $this->visitorIp($request)),
        ]);
    }
}
