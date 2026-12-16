<?php

namespace App\Providers;

use App\Models\Product;
use App\Models\ProductReview;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('catalog', function (Request $request) {
            $cloudflareIp = trim((string) $request->header('CF-Connecting-IP'));
            $visitor = filter_var($cloudflareIp, FILTER_VALIDATE_IP)
                ? $cloudflareIp
                : $request->ip();

            return [
                Limit::perMinute(30)->by('catalog:visitor:'.$visitor),
                Limit::perMinute(120)->by('catalog:global'),
            ];
        });

        RateLimiter::for('catalog-autocomplete', function (Request $request) {
            $cloudflareIp = trim((string) $request->header('CF-Connecting-IP'));
            $visitor = filter_var($cloudflareIp, FILTER_VALIDATE_IP)
                ? $cloudflareIp
                : $request->ip();

            return [
                Limit::perMinute(60)->by('catalog-autocomplete:visitor:'.$visitor),
                Limit::perMinute(300)->by('catalog-autocomplete:global'),
            ];
        });

        RateLimiter::for('content-search', function (Request $request) {
            $cloudflareIp = trim((string) $request->header('CF-Connecting-IP'));
            $visitor = filter_var($cloudflareIp, FILTER_VALIDATE_IP)
                ? $cloudflareIp
                : $request->ip();

            return [
                Limit::perMinute(30)->by('content-search:visitor:'.$visitor),
                Limit::perMinute(180)->by('content-search:global'),
            ];
        });

        RateLimiter::for('product-reviews', function (Request $request) {
            return Limit::perMinute(10)
                ->by('product-reviews:'.($request->user()?->id ?: $request->ip()))
                ->response(function (Request $request, array $headers) {
                    $product = $request->route('product');
                    $review = $request->route('review');

                    if (! $product instanceof Product && $review instanceof ProductReview) {
                        $product = $review->product;
                    }

                    if ($product instanceof Product) {
                        $anchor = Product::withoutGlobalScopes()->find($product->reviewAnchorId()) ?? $product;
                        $target = route('produto.show', $anchor->slug ?: $anchor->id);
                    } else {
                        $target = url()->previous() ?: route('home');
                    }

                    $locale = strtolower(str_replace('_', '-', app()->getLocale()));
                    $message = str_starts_with($locale, 'es')
                        ? 'Espera unos segundos antes de enviar otra valoración.'
                        : (str_starts_with($locale, 'en')
                            ? 'Please wait a few seconds before submitting another review.'
                            : 'Aguarde alguns segundos antes de enviar outra avaliação.');

                    return redirect()->to($target)->withHeaders($headers)->with('warning', $message);
                });
        });

        RateLimiter::for('login', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(10)->by('login:ip:'.$this->visitorIp($request)),
                Limit::perMinute(10)->by('login:email:'.hash('sha256', $email)),
            ];
        });

        RateLimiter::for('password-recovery', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinutes(10, 5)->by('password-recovery:ip:'.$this->visitorIp($request)),
                Limit::perHour(3)->by('password-recovery:email:'.hash('sha256', $email)),
            ];
        });

        RateLimiter::for('password-reset', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinutes(10, 10)->by('password-reset:ip:'.$this->visitorIp($request)),
                Limit::perMinutes(10, 5)->by('password-reset:email:'.hash('sha256', $email)),
            ];
        });

        RateLimiter::for('registration', function (Request $request) {
            $cloudflareIp = trim((string) $request->header('CF-Connecting-IP'));
            $visitor = filter_var($cloudflareIp, FILTER_VALIDATE_IP) ? $cloudflareIp : $request->ip();
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinutes(10, 5)->by('registration:ip:'.$visitor),
                Limit::perHour(2)->by('registration:email:'.hash('sha256', $email)),
            ];
        });

        RateLimiter::for('contact-forms', function (Request $request) {
            $visitor = $this->visitorIp($request);
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinutes(10, 4)
                    ->by('contact-form:ip:'.$visitor)
                    ->response(fn (Request $request, array $headers) => back()
                        ->withHeaders($headers)
                        ->withErrors(['contact' => __('messages.contact_form_validation_title')])),
                Limit::perHour(3)
                    ->by('contact-form:email:'.hash('sha256', $email))
                    ->response(fn (Request $request, array $headers) => back()
                        ->withHeaders($headers)
                        ->withErrors(['contact' => __('messages.contact_form_validation_title')])),
            ];
        });

        RateLimiter::for('newsletter-forms', function (Request $request) {
            $visitor = $this->visitorIp($request);
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinutes(10, 5)
                    ->by('newsletter-form:ip:'.$visitor)
                    ->response(fn (Request $request, array $headers) => back()
                        ->withHeaders($headers)
                        ->withErrors(['email' => __('messages.contact_form_validation_title')])),
                Limit::perDay(2)
                    ->by('newsletter-form:email:'.hash('sha256', $email))
                    ->response(fn (Request $request, array $headers) => back()
                        ->withHeaders($headers)
                        ->withErrors(['email' => __('messages.contact_form_validation_title')])),
            ];
        });

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }

    private function visitorIp(Request $request): string
    {
        $cloudflareIp = trim((string) $request->header('CF-Connecting-IP'));

        return filter_var($cloudflareIp, FILTER_VALIDATE_IP) ? $cloudflareIp : (string) $request->ip();
    }
}
