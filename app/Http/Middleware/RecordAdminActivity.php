<?php

namespace App\Http\Middleware;

use App\Models\AdminActivity;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RecordAdminActivity
{
    private const CATEGORY_PATTERNS = [
        'Produtos e catálogo' => [
            'admin.products.*', 'admin.produto.*', 'admin.brands.*', 'admin.categories.*',
            'admin.subcategories.*', 'admin.categorias-filhas.*', 'admin.attributes.*',
            'admin.catalog-attributes.*', 'admin.activate.*',
        ],
        'Usuários' => ['admin.users.*', 'admin.clients.*', 'admin.profile.*'],
        'Pedidos e vendas' => [
            'admin.orders.*', 'admin.abandoned-carts.*', 'admin.payments.*', 'admin.cupons.*',
        ],
        'Conteúdo' => [
            'admin.blogs.*', 'admin.blog-categories.*', 'admin.palace.*', 'admin.bridal.*',
            'admin.cafe_bistro.*', 'admin.institucional.*', 'admin.policies.*',
            'admin.contact-guide.*', 'admin.trabalhe_conosco.*',
        ],
        'Configurações' => [
            'admin.banners.*', 'admin.home-banners.*', 'admin.sections_home.*',
            'admin.currencies.*', 'admin.marketing.*', 'admin.theme-settings.*',
            'admin.store-controls.*', 'admin.ai-settings.*', 'admin.whatsapp.*',
            'admin.dhl.*', 'admin.header.*', 'admin.noimage.*', 'admin.icon_*.*',
            'admin.logo*.*', 'admin.banner*.*', 'admin.languages.*',
        ],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (
            ! $request->isMethodSafe()
            && $response->getStatusCode() < 400
            && ! $request->session()->has('errors')
            && ! $request->session()->has('error')
        ) {
            $this->record($request);
        }

        return $response;
    }

    private function record(Request $request): void
    {
        /** @var User|null $admin */
        $admin = $request->user();
        $routeName = $request->route()?->getName();
        $category = $this->categoryFor($routeName);

        if (! $admin?->isAdmin() || ! $routeName || ! $category) {
            return;
        }

        try {
            [$subjectType, $subjectId] = $this->subject($request);
            $action = $this->actionFor($request, $routeName);

            AdminActivity::create([
                'admin_id' => $admin->getKey(),
                'admin_name' => $admin->name,
                'category' => $category,
                'action' => $action,
                'description' => $this->description($category, $action, $subjectType, $subjectId, $routeName),
                'route_name' => $routeName,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
            ]);

            // Uma limpeza ocasional mantém a tabela pequena sem adicionar trabalho a cada ação.
            if (random_int(1, 100) === 1) {
                AdminActivity::where('created_at', '<', now()->subMonths(18))->delete();
            }
        } catch (\Throwable $exception) {
            // Auditoria nunca deve interromper uma operação administrativa válida.
            Log::warning('Não foi possível registrar a atividade administrativa.', [
                'admin_id' => $admin->getKey(),
                'route' => $routeName,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    private function categoryFor(?string $routeName): ?string
    {
        foreach (self::CATEGORY_PATTERNS as $category => $patterns) {
            if ($routeName && Str::is($patterns, $routeName)) {
                return $category;
            }
        }

        return null;
    }

    private function actionFor(Request $request, string $routeName): string
    {
        if ($request->isMethod('DELETE') || Str::contains($routeName, ['destroy', 'delete', 'remove'])) {
            return 'Excluiu';
        }

        if (Str::contains($routeName, ['store', 'create', 'upload'])) {
            return 'Criou';
        }

        if (Str::contains($routeName, ['activate', 'toggle'])) {
            return 'Alterou status de';
        }

        return 'Atualizou';
    }

    private function subject(Request $request): array
    {
        foreach ((array) $request->route()?->parameters() as $parameter => $value) {
            if ($value instanceof Model) {
                return [$this->subjectLabel(class_basename($value)), (int) $value->getKey()];
            }

            if (is_numeric($value) && ! in_array($parameter, ['period', 'page'], true)) {
                return [$this->subjectLabel((string) $parameter, $request->route()?->getName()), (int) $value];
            }
        }

        return [null, null];
    }

    private function description(string $category, string $action, ?string $subjectType, ?int $subjectId, string $routeName): string
    {
        if ($routeName === 'admin.profile.update') {
            return 'Atualizou o próprio perfil';
        }

        if (! $subjectType) {
            return $action === 'Criou'
                ? "Criou registro em {$category}"
                : "{$action} configurações em {$category}";
        }

        $target = $subjectType ? " {$subjectType}" : " em {$category}";
        $identifier = $subjectId ? " #{$subjectId}" : '';

        return "{$action}{$target}{$identifier}";
    }

    private function subjectLabel(string $subject, ?string $routeName = null): string
    {
        $normalized = Str::lower($subject);

        if ($normalized === 'id' && $routeName) {
            $normalized = match (true) {
                Str::is('admin.products.*', $routeName) => 'product',
                Str::is(['admin.users.*', 'admin.clients.*'], $routeName) => 'user',
                Str::is('admin.orders.*', $routeName) => 'order',
                default => 'registro',
            };
        }

        return match ($normalized) {
            'user', 'client' => 'Usuário',
            'product', 'produto' => 'Produto',
            'order' => 'Pedido',
            'brand' => 'Marca',
            'category' => 'Categoria',
            'subcategory' => 'Subcategoria',
            'cupon' => 'Cupom',
            'payment', 'paymentmethod' => 'Forma de pagamento',
            'blog' => 'Publicação',
            'homebanner' => 'Banner',
            default => Str::headline($subject),
        };
    }
}
