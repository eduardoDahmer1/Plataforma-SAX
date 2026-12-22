<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\CategoriasFilhas;
use App\Models\Category;
use App\Models\IntegrationMonitor;
use App\Models\Product;
use App\Models\ProductAiPreparation;
use App\Models\ProductOutletEvent;
use App\Models\ProductTranslation;
use App\Models\Subcategory;
use App\Models\User;
use App\Services\Dhl\DhlProductMeasurementEstimator;
use App\Services\ImageConverterService;
use App\Services\OpenAICatalogService;
use App\Services\ProductFeedRefreshService;
use App\Services\ProductFeedService;
use App\Services\StoreControlService;
use App\Services\StoreTaxonomyService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProductControllerAdmin extends Controller
{
    public function generateDescriptionWithAi(Product $product, OpenAICatalogService $openAi)
    {
        app(\App\Services\ProductAiSettingsService::class)->ensureAvailable();
        $product = app(\App\Services\ProductAiEditorContext::class)->fromRequest($product, request());
        if (request()->boolean('async')) return $this->startAiGeneration($product, 'description');
        $product->loadMissing(['brand:id,name', 'category:id,name', 'subcategory:id,name', 'categoriasFilhas:id,name']);

        try {
            return response()->json($openAi->generateDescriptionOnly($product));
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => $exception instanceof \RuntimeException
                    ? ($exception->getMessage() ?: 'No fue posible generar la descripción.')
                    : 'No fue posible generar la descripción.',
            ], 502);
        }
    }

    public function completeWithAi(Product $product, OpenAICatalogService $openAi)
    {
        app(\App\Services\ProductAiSettingsService::class)->ensureAvailable();
        $product = app(\App\Services\ProductAiEditorContext::class)->fromRequest($product, request());
        if (request()->boolean('async')) return $this->startAiGeneration($product, 'catalog');
        $product->loadMissing(['brand:id,name', 'category:id,name', 'subcategory:id,name', 'categoriasFilhas:id,name']);

        try {
            return response()->json(app(\App\Services\ProductAiEditorGeneration::class)->generate($product, $openAi, 'catalog'));
        } catch (\Throwable $exception) {
            report($exception);
            $safeError = $exception instanceof \Illuminate\Http\Client\ConnectionException
                ? 'La consulta a la IA superó el tiempo de espera o no pudo conectarse. Volvé a intentarlo.'
                : ($exception instanceof \RuntimeException
                ? ($exception->getMessage() ?: 'No fue posible generar la propuesta.')
                : 'No fue posible generar la propuesta.');

            ProductAiPreparation::updateOrCreate(
                ['product_id' => $product->id],
                [
                    'status' => ProductAiPreparation::STATUS_FAILED,
                    'sources' => [],
                    'confidence' => null,
                    'model' => (string) config('services.openai.model'),
                    'error_message' => $safeError,
                    'generated_at' => now(),
                    'completed_at' => null,
                ],
            );

            return response()->json([
                'message' => $safeError,
            ], 502);
        }
    }

    public function startAiGeneration(Product $product, string $kind)
    {
        $data = request()->validate(['request_id' => 'required|uuid']);
        return response()->json(app(\App\Services\ProductAiEditorGeneration::class)->start($product, $kind, (int) auth()->id(), $data['request_id']), 202);
    }

    public function aiGenerationStatus(Product $product, string $generation)
    {
        return response()->json(app(\App\Services\ProductAiEditorGeneration::class)->status($product, $generation, (int) auth()->id()))
            ->header('Cache-Control', 'no-store');
    }

    public function index(Request $request, DhlProductMeasurementEstimator $dhlMeasurements, ProductFeedService $productFeedService)
    {
        $search = $request->get('search');
        $brandId = $request->get('brand_id');
        $categoryId = $request->get('category_id');
        $statusFilter = $request->get('status_filter');
        $highlightFilter = $request->get('highlight_filter');
        $stockFilter = $request->get('stock_filter');
        $sortBy = $request->get('sort_by', 'latest');
        $dateFilter = $request->get('date_filter');
        $productType = $request->get('product_type');
        $aiPreparationFilter = $request->get('ai_preparation_filter');
        $outletFilter = $request->get('outlet_filter');
        $outletFrom = $request->get('outlet_from');
        $outletTo = $request->get('outlet_to');
        $outletUserId = $request->integer('outlet_user_id') ?: null;
        $outletStock = $request->get('outlet_stock');
        $outletOrder = $request->get('outlet_order');
        $outletPriceMin = is_numeric($request->get('outlet_price_min')) ? (float) $request->get('outlet_price_min') : null;
        $outletPriceMax = is_numeric($request->get('outlet_price_max')) ? (float) $request->get('outlet_price_max') : null;
        $perPage = (int) $request->get('per_page', 20);
        $perPage = in_array($perPage, [20, 30, 50, 100], true) ? $perPage : 20;

        $allowedSorts = ['latest', 'oldest', 'last_edit', 'old_edit', 'price_low', 'price_high', 'name_az', 'name_za', 'outlet_recent', 'outlet_oldest'];
        if ($outletFilter === 'outlet' && in_array($outletOrder, ['outlet_recent', 'outlet_oldest'], true)) {
            $sortBy = $outletOrder;
        }
        $sortBy = in_array($sortBy, $allowedSorts, true) ? $sortBy : 'latest';

        $productColumns = ['id', 'sku', 'name', 'external_name', 'slug', 'price', 'stock', 'photo', 'gallery', 'brand_id', 'category_id', 'subcategory_id', 'childcategory_id', 'status', 'is_outlet', 'status_before_outlet', 'outlet_at', 'outlet_by', 'product_role', 'highlights', 'parent_id', 'shipping_profile', 'shipping_weight_kg', 'shipping_length_cm', 'shipping_width_cm', 'shipping_height_cm', 'shipping_is_dangerous_goods', 'created_at', 'updated_at', 'updated_by', 'admin_edited_at'];

        $productsWithUsableImages = null;
        if (in_array($aiPreparationFilter, ['prepared', 'missing_photo'], true)) {
            $productsWithUsableImages = Product::query()
                ->whereHas('aiPreparation', fn ($query) => $query->where('status', ProductAiPreparation::STATUS_COMPLETED))
                ->get(['id', 'photo', 'gallery'])
                ->filter(fn (Product $candidate) => Product::hasUsableImage($candidate->photo, $candidate->gallery))
                ->pluck('id')
                ->all();
        }

        $products = Product::select($productColumns)
            ->with([
                'brand:id,name',
                'editor:id,name,email',
                'outletOperator:id,name,email',
                'aiPreparation:id,product_id,status,sources,confidence,model,error_message,generated_at,completed_at',
            ])
            ->when($search, fn ($q) => $q->where(function ($q2) use ($search) {
                $q2->where('name', 'LIKE', "%{$search}%")
                    ->orWhere('external_name', 'LIKE', "%{$search}%")
                    ->orWhere('sku', 'LIKE', "%{$search}%")
                    ->orWhere('slug', 'LIKE', "%{$search}%");
            }))
            ->when($brandId, fn ($q) => $q->where('brand_id', $brandId))
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->when($productType, function ($q) use ($productType) {
                if ($productType === 'parent') {
                    $q->whereNull('parent_id');
                } elseif ($productType === 'child') {
                    $q->whereNotNull('parent_id');
                } elseif ($productType === 'unrelated_parent') {
                    $q->whereNull('parent_id')
                        ->whereNotExists(function ($children) {
                            $children->selectRaw('1')
                                ->from('products as size_children')
                                ->whereColumn('size_children.parent_id', 'products.id');
                        })
                        ->where(function ($standaloneColor) {
                            $standaloneColor->whereNull('products.color_parent_id')
                                ->orWhereColumn('products.color_parent_id', 'products.id');
                        })
                        ->whereNotExists(function ($colorMembers) {
                            $colorMembers->selectRaw('1')
                                ->from('products as color_members')
                                ->whereColumn('color_members.color_parent_id', 'products.id')
                                ->whereColumn('color_members.id', '!=', 'products.id');
                        });
                }
            })
            ->when($outletFilter !== null && $outletFilter !== '', fn ($q) => $q->where('is_outlet', $outletFilter === 'outlet'))
            ->when($outletFilter === 'outlet' && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $outletFrom), fn ($q) => $q->whereDate('outlet_at', '>=', $outletFrom))
            ->when($outletFilter === 'outlet' && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $outletTo), fn ($q) => $q->whereDate('outlet_at', '<=', $outletTo))
            ->when($outletFilter === 'outlet' && $outletUserId, fn ($q) => $q->where('outlet_by', $outletUserId))
            ->when($outletFilter === 'outlet' && $outletStock, fn ($q) => $outletStock === 'in_stock' ? $q->where('stock', '>', 0) : ($outletStock === 'out_of_stock' ? $q->where('stock', '<=', 0) : null))
            ->when($outletFilter === 'outlet' && $outletPriceMin !== null, fn ($q) => $q->where('price', '>=', $outletPriceMin))
            ->when($outletFilter === 'outlet' && $outletPriceMax !== null, fn ($q) => $q->where('price', '<=', $outletPriceMax))
            ->when($aiPreparationFilter, function ($query) use ($aiPreparationFilter, $productsWithUsableImages) {
                match ($aiPreparationFilter) {
                    'pending' => $query->where(function ($pending) {
                        $pending->whereDoesntHave('aiPreparation')
                            ->orWhereHas('aiPreparation', fn ($preparation) => $preparation->where('status', ProductAiPreparation::STATUS_GENERATED));
                    }),
                    'prepared' => $query
                        ->whereHas('aiPreparation', fn ($preparation) => $preparation->where('status', ProductAiPreparation::STATUS_COMPLETED))
                        ->whereIn('products.id', $productsWithUsableImages ?? []),
                    'missing_photo' => $query
                        ->whereHas('aiPreparation', fn ($preparation) => $preparation->where('status', ProductAiPreparation::STATUS_COMPLETED))
                        ->whereNotIn('products.id', $productsWithUsableImages ?? []),
                    'review' => $query->whereHas('aiPreparation', fn ($preparation) => $preparation->whereIn('status', [ProductAiPreparation::STATUS_NOT_FOUND, ProductAiPreparation::STATUS_FAILED])),
                    default => null,
                };
            })
            ->when($statusFilter, function ($q) use ($statusFilter) {
                switch ($statusFilter) {
                    case 'active':
                        $q->where('status', 1);
                        break;
                    case 'inactive':
                        $q->where('status', 0);
                        break;
                    case 'without_image':
                        $q->where(function ($q2) {
                            $q2->whereNull('photo')->orWhere('photo', '');
                        });
                        break;
                    case 'with_image':
                        $q->whereNotNull('photo');
                        break;
                    case 'out_of_stock':
                        $q->where('stock', 0);
                        break;
                    case 'in_stock':
                        $q->where('stock', '>', 0);
                        break;
                }
            })
            ->when($highlightFilter, fn ($q) => $q->whereJsonContains('highlights', [$highlightFilter => '1']))
            ->when($stockFilter, fn ($q) => $stockFilter === 'in_stock' ? $q->where('stock', '>', 0) : ($stockFilter === 'out_of_stock' ? $q->where('stock', 0) : null))
            ->when($dateFilter, function ($q) use ($dateFilter) {
                if ($dateFilter === 'with_date') {
                    $q->whereNotNull('created_at');
                } elseif ($dateFilter === 'without_date') {
                    $q->whereNull('created_at');
                }
            })
            ->when(
                $sortBy,
                function ($q) use ($sortBy) {
                    switch ($sortBy) {
                        case 'latest':
                            $q->orderByRaw('created_at IS NULL ASC')->orderByDesc('created_at')->orderByDesc('id');
                            break;
                        case 'oldest':
                            $q->orderByRaw('created_at IS NULL ASC')->orderBy('created_at')->orderBy('id');
                            break;
                        case 'last_edit':
                            $q->orderByRaw('COALESCE(admin_edited_at, updated_at) IS NULL ASC')
                                ->orderByRaw('COALESCE(admin_edited_at, updated_at) DESC')->orderByDesc('id');
                            break;
                        case 'old_edit':
                            $q->orderByRaw('COALESCE(admin_edited_at, updated_at) IS NULL ASC')
                                ->orderByRaw('COALESCE(admin_edited_at, updated_at) ASC')->orderBy('id');
                            break;
                        case 'price_low':
                            $q->orderBy('price', 'asc');
                            break;
                        case 'price_high':
                            $q->orderBy('price', 'desc');
                            break;
                        case 'name_az':
                            $q->orderByRaw("COALESCE(NULLIF(name, ''), external_name) asc");
                            break;
                        case 'name_za':
                            $q->orderByRaw("COALESCE(NULLIF(name, ''), external_name) desc");
                            break;
                        case 'outlet_recent':
                            $q->orderByRaw('outlet_at IS NULL ASC')->orderByDesc('outlet_at')->orderByDesc('id');
                            break;
                        case 'outlet_oldest':
                            $q->orderByRaw('outlet_at IS NULL ASC')->orderBy('outlet_at')->orderBy('id');
                            break;
                        default:
                            $q->orderByRaw('created_at IS NULL ASC')->orderByDesc('created_at')->orderByDesc('id');
                            break;
                    }
                }
            )
            ->paginate($perPage)
            ->appends($request->query());

        $brands = Brand::where('status', 1)->orderBy('name')->get(['id', 'name']);
        $categories = app(StoreTaxonomyService::class)->categories(Category::query())
            ->where('status', 1)
            ->orderBy('name')
            ->get(['id', 'name']);
        $outletUsers = User::query()
            ->whereIn('id', Product::query()->whereNotNull('outlet_by')->select('outlet_by'))
            ->orderBy('name')
            ->get(['id', 'name']);

        $highlights = [
            'destaque' => 'Destaques',
            'lancamentos' => 'Lançamentos',
        ];

        $products->getCollection()->transform(function ($product) use ($dhlMeasurements) {
            $product->imageUrl = $product->photo_url;
            $product->setAttribute('dhl_shipping_measurement', $dhlMeasurements->forProduct($product, true));

            return $product;
        });

        $productFeed = $productFeedService->status();
        $integrationMonitor = Schema::hasTable('integration_monitors')
            ? IntegrationMonitor::query()->where('source', 'catalog')->first()
            : null;

        return view('admin.products.index', compact('products', 'brands', 'categories', 'search', 'brandId', 'categoryId', 'statusFilter', 'highlightFilter', 'stockFilter', 'sortBy', 'dateFilter', 'productType', 'outletFilter', 'outletUsers', 'perPage', 'highlights', 'productFeed', 'integrationMonitor'));
    }

    public function outletForm(Request $request)
    {
        $outletQuery = Product::query()
            ->select(['id', 'sku', 'name', 'external_name', 'price', 'stock', 'photo', 'brand_id', 'outlet_at', 'outlet_by'])
            ->with(['brand:id,name', 'outletOperator:id,name,email'])
            ->where('is_outlet', true)
            ->when($request->filled('outlet_search'), function ($query) use ($request) {
                $search = trim((string) $request->get('outlet_search'));
                $query->where(fn ($match) => $match->where('sku', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('external_name', 'like', "%{$search}%"));
            })
            ->when($request->integer('outlet_user_id'), fn ($query, $userId) => $query->where('outlet_by', $userId))
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->get('outlet_from')), fn ($query) => $query->whereDate('outlet_at', '>=', $request->get('outlet_from')))
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->get('outlet_to')), fn ($query) => $query->whereDate('outlet_at', '<=', $request->get('outlet_to')))
            ->when($request->get('outlet_stock'), fn ($query, $stock) => $stock === 'in_stock' ? $query->where('stock', '>', 0) : ($stock === 'out_of_stock' ? $query->where('stock', '<=', 0) : null));

        $outletProducts = $outletQuery->orderByRaw('outlet_at IS NULL ASC')
            ->orderByDesc('outlet_at')->orderByDesc('id')
            ->paginate(15, ['*'], 'outlet_page')->appends($request->query());
        $outletCount = Product::query()->where('is_outlet', true)->count();
        $outletWithStock = Product::query()->where('is_outlet', true)->where('stock', '>', 0)->count();
        $outletLast30Days = Product::query()->where('is_outlet', true)->where('outlet_at', '>=', now()->subDays(30))->count();
        $restoredLast30Days = ProductOutletEvent::query()->where('action', 'restore')->where('created_at', '>=', now()->subDays(30))->count();
        $outletUsers = User::query()
            ->whereIn('id', Product::query()->whereNotNull('outlet_by')->select('outlet_by'))
            ->orderBy('name')->get(['id', 'name']);
        $recentOutletEvents = ProductOutletEvent::query()
            ->with(['product:id,sku,name,external_name', 'operator:id,name'])
            ->latest('created_at')->limit(12)->get();

        return view('admin.products.outlet', compact(
            'outletCount', 'outletWithStock', 'outletLast30Days', 'restoredLast30Days',
            'outletProducts', 'outletUsers', 'recentOutletEvents'
        ));
    }

    public function updateOutlet(Request $request, ProductFeedRefreshService $feedRefresh)
    {
        $validated = $request->validate([
            'skus' => ['required', 'string', 'max:100000'],
            'action' => ['required', 'in:outlet,restore'],
        ], [
            'skus.required' => 'Informe pelo menos um SKU.',
            'action.in' => 'Selecione uma ação válida.',
        ]);

        $skus = collect(preg_split('/[\s,;]+/u', $validated['skus'], -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn ($sku) => trim($sku))
            ->filter()
            ->unique(fn ($sku) => mb_strtolower($sku))
            ->values();

        if ($skus->count() > 5000) {
            throw ValidationException::withMessages([
                'skus' => 'Envie no máximo 5.000 SKUs por operação.',
            ]);
        }

        $foundProducts = DB::table('products')->whereIn('sku', $skus)->get(['id', 'sku']);
        $foundSkus = $foundProducts->pluck('sku');
        $foundProductIds = $foundProducts->pluck('id');
        $foundLookup = $foundSkus->mapWithKeys(fn ($sku) => [mb_strtolower($sku) => true]);
        $missingSkus = $skus
            ->reject(fn ($sku) => isset($foundLookup[mb_strtolower($sku)]))
            ->values();
        $updated = $this->transitionOutletProducts($foundProductIds, $validated['action']);

        Cache::flush();
        if ($updated > 0) {
            $feedRefresh->markDirty();
        }

        $actionLabel = $validated['action'] === 'outlet' ? 'enviados para outlet' : 'restaurados ao estado normal';

        return redirect()
            ->route('admin.products.outlet.form')
            ->with('success', "{$updated} produto(s) {$actionLabel}.")
            ->with('missing_skus', $missingSkus->all());
    }

    public function bulkAction(Request $request, ProductFeedRefreshService $feedRefresh)
    {
        $validated = $request->validate([
            'product_ids' => ['required', 'array', 'min:1', 'max:100'],
            'product_ids.*' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'action' => ['required', 'in:activate,deactivate,feature,unfeature,outlet,restore,delete'],
        ], [
            'product_ids.required' => 'Selecione pelo menos um produto.',
            'product_ids.max' => 'Selecione no máximo 100 produtos por operação.',
        ]);

        $ids = collect($validated['product_ids'])->map(fn ($id) => (int) $id)->unique()->values();
        $action = $validated['action'];
        $products = Product::query()->whereIn('id', $ids)->get();
        $updated = 0;
        $skipped = 0;

        if (in_array($action, ['outlet', 'restore'], true)) {
            $updated = $this->transitionOutletProducts($ids, $action);
            $skipped = $ids->count() - $updated;
        } elseif ($action === 'delete') {
            foreach ($products as $product) {
                $this->deleteProductImages($product);
                $product->delete();
                $updated++;
            }
        } elseif (in_array($action, ['feature', 'unfeature'], true)) {
            DB::transaction(function () use ($products, $action, &$updated) {
                foreach ($products as $product) {
                    $highlights = is_array($product->highlights)
                        ? $product->highlights
                        : (json_decode((string) $product->highlights, true) ?: []);
                    if ($action === 'feature') {
                        $highlights['destaque'] = '1';
                    } else {
                        unset($highlights['destaque']);
                    }
                    $product->forceFill([
                        'highlights' => json_encode($highlights),
                        'updated_by' => auth()->id(),
                        'admin_edited_at' => now(),
                    ])->save();
                    $updated++;
                }
            });
        } else {
            $targetStatus = $action === 'activate';
            $eligible = $products->filter(function (Product $product) use ($targetStatus) {
                return ! $targetStatus || (! $product->is_outlet && $product->meetsActiveRequirements());
            });
            $skipped = $products->count() - $eligible->count();
            if ($eligible->isNotEmpty()) {
                Product::query()->whereIn('id', $eligible->pluck('id'))->update([
                    'status' => $targetStatus,
                    'updated_by' => auth()->id(),
                    'admin_edited_at' => now(),
                    'updated_at' => now(),
                ]);
                $updated = $eligible->count();
            }
        }

        Cache::flush();
        if ($updated > 0) {
            $feedRefresh->markDirty();
        }

        $labels = [
            'activate' => 'ativado(s)',
            'deactivate' => 'desativado(s)',
            'feature' => 'adicionado(s) aos destaques',
            'unfeature' => 'removido(s) dos destaques',
            'outlet' => 'enviado(s) para o outlet',
            'restore' => 'restaurado(s) ao e-commerce normal',
            'delete' => 'apagado(s)',
        ];
        $message = "{$updated} produto(s) {$labels[$action]}.";
        if ($skipped > 0) {
            $message .= " {$skipped} ignorado(s) por já estarem nesse estado ou não cumprirem os requisitos de ativação.";
        }

        return back()->with($updated > 0 ? 'success' : 'warning', $message);
    }

    private function transitionOutletProducts(Collection $productIds, string $action): int
    {
        if ($productIds->isEmpty()) {
            return 0;
        }

        return DB::transaction(function () use ($productIds, $action) {
            $products = DB::table('products')->whereIn('id', $productIds)->lockForUpdate()
                ->get(['id', 'sku', 'name', 'external_name', 'status', 'is_outlet']);
            $transitioning = $products->filter(fn ($product) => $action === 'outlet' ? ! $product->is_outlet : (bool) $product->is_outlet);
            if ($transitioning->isEmpty()) {
                return 0;
            }

            $ids = $transitioning->pluck('id');
            $timestamp = now();
            if ($action === 'outlet') {
                DB::table('products')->whereIn('id', $ids)->update([
                    'status_before_outlet' => DB::raw('status'),
                    'is_outlet' => true,
                    'status' => false,
                    'outlet_at' => $timestamp,
                    'outlet_by' => auth()->id(),
                    'updated_by' => auth()->id(),
                    'admin_edited_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);
                DB::table('carts')->whereIn('product_id', $ids)->delete();
            } else {
                DB::table('products')->whereIn('id', $ids)->update([
                    'status' => DB::raw('COALESCE(status_before_outlet, 1)'),
                    'is_outlet' => false,
                    'status_before_outlet' => null,
                    'outlet_at' => null,
                    'outlet_by' => null,
                    'updated_by' => auth()->id(),
                    'admin_edited_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);
            }

            ProductOutletEvent::query()->insert($transitioning->map(fn ($product) => [
                'product_id' => $product->id,
                'user_id' => auth()->id(),
                'sku' => $product->sku,
                'product_name' => $product->name ?: $product->external_name,
                'action' => $action,
                'previous_status' => (bool) $product->status,
                'created_at' => $timestamp,
            ])->all());

            return $transitioning->count();
        });
    }

    public function create()
    {
        return view('admin.products.create');
    }

    public function search(Request $request)
    {
        $q = trim((string) $request->get('q', ''));
        $excludeId = $request->integer('exclude_id');
        $context = $request->get('context');
        $strictFamily = $request->boolean('strict_family');
        $currentColorKey = (string) $request->get('current_color_key', '');
        $currentReferenceKey = (string) $request->get('current_reference_key', '');
        $currentSizeKey = Str::upper(Str::ascii(trim((string) $request->get('current_size', ''))));

        if ($q === '') {
            return response()->json([]);
        }

        // Size suggestions use family compatibility; manual searches stay unrestricted.
        if ($context === 'color' || ($context === 'size' && $strictFamily)) {
            $current = $excludeId ? Product::with('brand:id,name')->find($excludeId) : null;

            return response()->json(app(\App\Services\ProductRelationshipSearch::class)->search($q, $current, $context));
        }

        $searchTerms = collect(preg_split('/[^\pL\pN._\/-]+/u', $q, -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn ($term) => trim((string) $term))
            ->filter(fn ($term) => mb_strlen($term) >= 2)
            ->values();

        // Uma busca de um único caractere continua válida. Para frases, os
        // termos evitam que pontuação normalizada (por exemplo BRIC S / BRIC'S)
        // impeça a localização do produto no nome gravado pelo integrador.
        if ($searchTerms->isEmpty()) {
            $searchTerms = collect([$q]);
        }

        $products = Product::where(function ($query) use ($searchTerms) {
            $searchTerms->each(function ($term) use ($query) {
                $query->where(function ($termQuery) use ($term) {
                    $termQuery
                        ->where('name', 'like', "%{$term}%")
                        ->orWhere('external_name', 'like', "%{$term}%")
                        ->orWhere('sku', 'like', "%{$term}%");
                });
            });
        })
            ->when($excludeId, fn ($query) => $query->where('id', '!=', $excludeId))
            ->orderBy('external_name')
            // Uma mesma cor pode possuir muitos tamanhos. Na busca de família de
            // cor precisamos de uma amostra maior antes de eliminar as repetições.
            ->limit($context === 'color' ? 250 : 80)
            ->get(['id', 'sku', 'name', 'external_name', 'photo', 'color', 'size', 'stock', 'parent_id', 'product_role']);

        if ($strictFamily && in_array($context, ['size', 'color'], true)) {
            $products = $products
                ->when($currentReferenceKey !== '', fn ($items) => $items->filter(
                    fn (Product $product) => $product->relationshipReferenceKey() === $currentReferenceKey
                ));
        }

        if ($strictFamily && $context === 'size' && $currentColorKey !== '') {
            $products = $products
                ->filter(fn (Product $product) => $product->relationshipColorKey() === $currentColorKey)
                ->when($currentSizeKey !== '', fn ($items) => $items->reject(
                    fn (Product $product) => Str::upper(Str::ascii(trim((string) $product->inferredSize()))) === $currentSizeKey
                ))
                ->values();
        }

        if ($strictFamily && $context === 'color') {
            $products = $products
                ->filter(fn (Product $product) => $product->relationshipColorKey() !== '')
                ->when($currentColorKey !== '', fn ($items) => $items->reject(
                    fn (Product $product) => $product->relationshipColorKey() === $currentColorKey
                ))
                ->groupBy(fn (Product $product) => $product->relationshipColorKey())
                ->map(fn ($colorProducts) => $colorProducts
                    ->sortByDesc(fn (Product $candidate) => [
                        $candidate->product_role === 'P' ? 1 : 0,
                        filled($candidate->photo) ? 1 : 0,
                        (int) $candidate->stock,
                    ])
                    ->first())
                ->values();
        }

        $products->transform(function ($product) {
            $product->photo = $product->photo_url;
            $product->size = $product->inferredSize();
            $product->reference = $product->referenceLabel();
            $product->inferred_color = $product->inferredColorKey();
            $product->color_code = $product->inferredColorCode();

            return $product;
        });

        return response()->json($products);
    }

    public function store(Request $request)
    {
        $request->validate([
            'sku' => 'required|string|max:255|unique:products,sku',
            'external_name' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'price' => 'required|numeric|min:0',
            'stock' => 'required|integer|min:0',
            'brand_id' => 'nullable|exists:brands,id',
            'category_id' => 'nullable|exists:categories,id',
            'subcategory_id' => 'nullable|exists:subcategories,id',
            'childcategory_id' => 'nullable|exists:childcategories,id',
            'additional_categories' => 'nullable|array',
            'additional_categories.*' => 'array',
            'additional_categories.*.category_id' => 'nullable|exists:categories,id',
            'additional_categories.*.subcategory_id' => 'nullable|exists:subcategories,id',
            'additional_categories.*.childcategory_id' => 'nullable|exists:childcategories,id',
            'photo' => 'nullable|image|max:10240',
            'gallery.*' => 'nullable|image|max:10240',
            'highlights' => 'nullable|array',
            'parent_id' => 'nullable|exists:products,id',
            'color' => 'nullable|string|max:7',
            'colors_values' => 'nullable|array|max:8',
            'colors_values.*' => ['string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'color_parent_id' => 'nullable|array',
            'color_parent_id.*' => 'nullable|exists:products,id',
            'size' => 'nullable|string|max:50',
            'shipping_weight_kg' => 'nullable|numeric|gt:0|max:1000',
            'shipping_length_cm' => 'nullable|numeric|gt:0|max:1000',
            'shipping_width_cm' => 'nullable|numeric|gt:0|max:1000',
            'shipping_height_cm' => 'nullable|numeric|gt:0|max:1000',
            'shipping_hs_code' => 'nullable|string|max:20',
            'shipping_country_of_origin' => ['nullable', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'shipping_customs_description' => 'nullable|string|max:255',
            'shipping_is_dangerous_goods' => 'nullable|boolean',
            'shipping_profile' => 'nullable|in:accessory,eyewear,apparel_light,apparel_heavy,footwear,handbag,home,kids_tshirt,tshirt,polo,shirt,top,dress,pants,shorts,skirt,sweater,jacket,outfit,small_apparel,kids_footwear,perfume_sample,perfume_30ml,perfume_50ml,perfume_75ml,perfume_100ml,perfume_125ml,perfume_150ml,perfume_200ml,perfume_set,perfume,wine,spirits,aerosol,battery,tobacco,furniture,restricted',
        ]);

        $data = $request->only([
            'sku', 'external_name', 'description', 'price', 'stock', 'brand_id',
            'category_id', 'subcategory_id', 'childcategory_id', 'parent_id', 'color', 'size',
            'shipping_weight_kg', 'shipping_length_cm', 'shipping_width_cm', 'shipping_height_cm',
            'shipping_hs_code', 'shipping_country_of_origin', 'shipping_customs_description',
            'shipping_profile',
        ]);
        $data['shipping_country_of_origin'] = $request->filled('shipping_country_of_origin')
            ? strtoupper(trim((string) $request->input('shipping_country_of_origin')))
            : null;
        $data['shipping_hs_code'] = $request->filled('shipping_hs_code')
            ? preg_replace('/\s+/', '', (string) $request->input('shipping_hs_code'))
            : null;
        $data['shipping_is_dangerous_goods'] = $request->boolean('shipping_is_dangerous_goods');

        $data['highlights'] = $request->input('highlights', []);
        $data['product_role'] = 'P';
        $data['updated_by'] = auth()->id();
        $data['admin_edited_at'] = now();

        if ($request->hasFile('photo')) {
            $data['photo'] = $this->convertToWebp($request->file('photo'), 'photo');
        }

        if ($request->has('colors_values')) {
            $colors = array_values(array_unique(array_map('strtoupper', (array) $request->input('colors_values'))));
            $data['color'] = $colors[0] ?? null;
            if (Product::supportsMultipleColors()) {
                $data['colors'] = $colors;
            }
        }

        if ($request->hasFile('gallery')) {
            $galleryPaths = [];
            foreach ($request->file('gallery') as $image) {
                $galleryPaths[] = $this->convertToWebp($image, 'gallery');
            }
            $data['gallery'] = $galleryPaths;
        }

        $product = Product::create($data);
        $this->syncAdditionalCategories($product, $request->input('additional_categories', []));

        return redirect()->route('admin.products.index')->with('success', 'Produto criado com sucesso!');
    }

    public function edit($id)
    {
        $item = Product::with([
            'brand:id,name,slug',
            'category:id,name,slug',
            'subcategory:id,name,slug,category_id',
            'categoriasfilhas:id,name,slug,subcategory_id',
            'additionalCategories:id,product_id,category_id,subcategory_id,childcategory_id',
            'translations:id,product_id,locale,name,details',
            'aiPreparation:id,product_id,status,sources,confidence,model,error_message,generated_at,completed_at',
            'parent:id,name,external_name',
            'editor:id,name,email',
        ])->findOrFail($id);

        $brands = Brand::where('status', 1)->orWhere('id', $item->brand_id)->orderBy('name', 'asc')->get();

        $categories = app(StoreTaxonomyService::class)->categories(
            Category::where(function ($query) use ($item) {
                $query->where('status', 1)->orWhere('id', $item->category_id);
            })
        )->orderBy('name')->get();

        $subcategories = app(StoreTaxonomyService::class)->subcategories(Subcategory::query())
            ->orderBy('name')->get();
        $categoriasfilhas = app(StoreTaxonomyService::class)->childCategories(CategoriasFilhas::query())
            ->orderBy('name')->get();

        $itemReferenceKey = $item->relationshipReferenceKey();
        $itemColorKey = $item->relationshipColorKey();
        $item->selected_size_children = Product::where('parent_id', $item->id)
            ->where('product_role', 'F')
            ->get(['id', 'name', 'external_name', 'color', 'size'])
            ->filter(fn (Product $child) => $child->relationshipReferenceKey() === $itemReferenceKey
                && $child->relationshipColorKey() === $itemColorKey
            )
            ->pluck('id')
            ->values()
            ->toArray();
        $familyRootId = ! empty($item->color_parent_id) ? (int) $item->color_parent_id : (int) $item->id;
        $item->selected_color_family_members = Product::where('color_parent_id', $familyRootId)->where('product_role', 'P')->where('id', '!=', $item->id)->pluck('id')->toArray();

        $sizeChildrenProducts = Product::whereIn('id', $item->selected_size_children)
            ->get(['id', 'sku', 'name', 'external_name', 'photo', 'color', 'size'])
            ->each(fn (Product $child) => $child->size = $child->inferredSize())
            ->keyBy('id');

        $colorFamilyProducts = Product::whereIn('id', $item->selected_color_family_members)
            ->get(['id', 'sku', 'name', 'external_name', 'photo', 'color', 'size'])
            ->each(fn (Product $member) => $member->size = $member->inferredSize())
            ->keyBy('id');

        $translationsByLocale = $item->translations->keyBy('locale');
        [$suggestedColor, $suggestedColorSource] = $this->suggestColorForProduct($item);
        if (is_string($item->parent_id) && str_contains($item->parent_id, ',')) {
            $item->parent_id =
                collect(explode(',', $item->parent_id))
                    ->map(fn ($parentId) => (int) trim($parentId))
                    ->first(fn ($parentId) => $parentId > 0) ?:
                null;
        } elseif (is_array($item->parent_id)) {
            $item->parent_id = collect($item->parent_id)->map(fn ($parentId) => (int) $parentId)->first(fn ($parentId) => $parentId > 0) ?: null;
        }

        return view('admin.products.edit', compact('item', 'brands', 'categories', 'subcategories', 'categoriasfilhas', 'sizeChildrenProducts', 'colorFamilyProducts', 'translationsByLocale', 'suggestedColor', 'suggestedColorSource'));
    }

    private function suggestColorForProduct(Product $product): array
    {
        $currentColor = strtoupper(trim((string) $product->color));
        $hasValidCurrentColor = (bool) preg_match('/^#[0-9A-F]{6}$/', $currentColor);

        $colorFile = public_path('data/color.json');
        $availableColors = is_file($colorFile)
            ? (array) json_decode((string) file_get_contents($colorFile), true)
            : [];
        $searchableName = $this->normalizeColorText(implode(' ', array_filter([
            $product->name,
            $product->external_name,
        ])));

        $semanticVocabulary = collect($availableColors)
            ->map(fn ($colorName, $hex) => ['hex' => strtoupper((string) $hex), 'name' => (string) $colorName])
            ->concat([
                ['hex' => '#000080', 'name' => 'Marino'],
                ['hex' => '#000080', 'name' => 'Navy'],
                ['hex' => '#FF0000', 'name' => 'Rojo'],
                ['hex' => '#FFFFFF', 'name' => 'Blanco'],
                ['hex' => '#000000', 'name' => 'Negro'],
                ['hex' => '#FFFF00', 'name' => 'Amarillo'],
                ['hex' => '#808080', 'name' => 'Gris'],
                ['hex' => '#A52A2A', 'name' => 'Marrón'],
                ['hex' => '#800080', 'name' => 'Morado'],
                ['hex' => '#000080', 'name' => 'Azul Marino'],
                ['hex' => '#FF0000', 'name' => 'Red'],
                ['hex' => '#FFFFFF', 'name' => 'White'],
                ['hex' => '#000000', 'name' => 'Black'],
            ]);

        $semanticMatches = $semanticVocabulary
            ->map(function ($entry) use ($searchableName) {
                $colorName = $entry['name'];
                $normalizedName = $this->normalizeColorText((string) $colorName);

                return [
                    'hex' => $entry['hex'],
                    'name' => (string) $colorName,
                    'normalized' => $normalizedName,
                    'matches' => $normalizedName !== ''
                        && preg_match('/(?:^|\s)'.preg_quote($normalizedName, '/').'(?:$|\s)/', $searchableName),
                ];
            })
            ->filter(fn ($entry) => $entry['matches'])
            ->sortByDesc(fn ($entry) => strlen($entry['normalized']))
            ->first();

        if ($semanticMatches) {
            // #000000 era o valor padrão histórico de muitos cadastros. Quando o
            // próprio nome informa outra cor, a informação explícita é mais segura.
            if ($hasValidCurrentColor
                && ($currentColor !== '#000000' || $semanticMatches['hex'] === '#000000')) {
                return [null, null];
            }

            return [$semanticMatches['hex'], 'nome comercial: '.$semanticMatches['name']];
        }

        if ($hasValidCurrentColor) {
            return [null, null];
        }

        $colorCode = $product->inferredColorCode();
        $colorKey = $product->inferredColorKey();
        if ($colorCode === '' || $colorKey === '') {
            return [null, null];
        }

        $historicalColors = DB::table('products')
            ->where('id', '!=', $product->id)
            ->whereNotNull('color')
            ->where(function ($query) use ($colorCode) {
                $query->where('external_name', 'like', '%*'.$colorCode.'%')
                    ->orWhere('name', 'like', '%*'.$colorCode.'%');
            })
            ->limit(500)
            ->get(['name', 'external_name', 'color'])
            ->filter(function ($candidate) use ($colorKey) {
                $candidateKeys = collect([$candidate->external_name, $candidate->name])
                    ->filter()
                    ->map(fn ($name) => Product::referenceParts((string) $name)['color_key']);

                return $candidateKeys->contains($colorKey)
                    && preg_match('/^#[0-9A-F]{6}$/i', trim((string) $candidate->color));
            })
            ->map(fn ($candidate) => strtoupper(trim((string) $candidate->color)))
            ->countBy()
            ->sortDesc();

        $historicalHex = $historicalColors->keys()->first();

        return $historicalHex
            ? [$historicalHex, 'código comercial *'.$colorCode]
            : [null, null];
    }

    private function normalizeColorText(string $value): string
    {
        return trim(preg_replace('/[^A-Z0-9]+/', ' ', strtoupper(Str::ascii($value))) ?: '');
    }

    private function requestHasCompleteAiCatalogContent(Request $request): bool
    {
        if (! $request->filled('category_id') || ! $request->filled('subcategory_id')) {
            return false;
        }

        foreach (['pt-br', 'es', 'en'] as $locale) {
            $name = trim((string) $request->input("translate.{$locale}.name"));
            $description = trim(strip_tags((string) $request->input("translate.{$locale}.details")));

            if ($name === '' || $description === '') {
                return false;
            }
        }

        return true;
    }

    private function syncAdditionalCategories(Product $product, array $assignments): void
    {
        $product->additionalCategories()->delete();

        foreach ($assignments as $assignment) {
            $data = [
                'category_id' => filled($assignment['category_id'] ?? null) ? (int) $assignment['category_id'] : null,
                'subcategory_id' => filled($assignment['subcategory_id'] ?? null) ? (int) $assignment['subcategory_id'] : null,
                'childcategory_id' => filled($assignment['childcategory_id'] ?? null) ? (int) $assignment['childcategory_id'] : null,
            ];

            if (collect($data)->contains(fn ($value) => ! is_null($value))) {
                $product->additionalCategories()->create($data);
            }
        }

        Cache::forever('product_category_assignments_cache_version', (string) Str::uuid());
    }

    public function update(Request $request, $id)
    {
        $product = Product::findOrFail($id);

        $request->validate([
            'sku' => 'required|string|max:255|unique:products,sku,'.$product->id,
            'price' => 'required|numeric|min:0',
            'stock' => 'required|integer|min:0',
            'brand_id' => 'nullable|exists:brands,id',
            'category_id' => 'nullable|exists:categories,id',
            'subcategory_id' => 'nullable|exists:subcategories,id',
            'childcategory_id' => 'nullable|exists:childcategories,id',
            'additional_categories' => 'nullable|array',
            'additional_categories.*' => 'array',
            'additional_categories.*.category_id' => 'nullable|exists:categories,id',
            'additional_categories.*.subcategory_id' => 'nullable|exists:subcategories,id',
            'additional_categories.*.childcategory_id' => 'nullable|exists:childcategories,id',
            'photo' => 'nullable|image|max:10240',
            'gallery.*' => 'nullable|image|max:10240',
            'gallery_remove' => 'nullable|array',
            'gallery_remove.*' => 'string|max:500',
            'highlights' => 'nullable|array',
            'parent_id' => 'nullable|array',
            'color_parent_id' => 'nullable|array',
            'force_as_parent' => 'nullable|boolean',
            'sync_size_relationships' => 'nullable|boolean',
            'sync_color_relationships' => 'nullable|boolean',
            'selective_update' => 'nullable|boolean',
            'changed_fields' => 'nullable|array',
            'changed_fields.*' => 'string|max:100',
            'stores' => 'nullable|array',
            'size' => 'nullable|string|max:50',
            'colors_values' => 'nullable|array|max:8',
            'colors_values.*' => ['string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'ai_generated_at' => 'nullable|date',
            'translate' => 'nullable|array',
            'translate.*.name' => 'nullable|string|max:255',
            'translate.*.details' => 'nullable|string|max:5000',
        ]);

        try {
            return DB::transaction(function () use ($request, $product) {
                $isCurrentlySizeVariant = ($product->product_role ?? null) === 'F' || ! empty($product->parent_id);
                $promoteToParent = $request->boolean('force_as_parent') && $isCurrentlySizeVariant;
                $selectiveUpdate = $request->boolean('selective_update');
                $changedFields = collect((array) $request->input('changed_fields', []))->map(fn ($field) => (string) $field);
                $fieldWasChanged = fn (string $field): bool => ! $selectiveUpdate || $changedFields->contains($field);
                // Requests made by the current editor always send these intent flags.
                // Older API/tests that omit them keep the previous full-sync behavior.
                $syncSizeRelationships = $request->has('sync_size_relationships')
                    ? $request->boolean('sync_size_relationships')
                    : true;
                $syncColorRelationships = $request->has('sync_color_relationships')
                    ? $request->boolean('sync_color_relationships')
                    : true;
                if ($selectiveUpdate) {
                    $syncSizeRelationships = $syncSizeRelationships && $fieldWasChanged('parent_id');
                    $syncColorRelationships = $syncColorRelationships && $fieldWasChanged('color_parent_id');
                }
                if ($promoteToParent) {
                    $syncSizeRelationships = true;
                    $syncColorRelationships = true;
                } elseif ($isCurrentlySizeVariant) {
                    $syncSizeRelationships = false;
                    $syncColorRelationships = false;
                }

                $originalFamilyRootId = ! empty($product->color_parent_id) ? (int) $product->color_parent_id : (int) $product->id;
                $currentSizeChildIds = Product::where('parent_id', $product->id)
                    ->where('product_role', 'F')
                    ->pluck('id')->map(fn ($id) => (int) $id)->values()->toArray();
                $currentColorFamilyMemberIds = Product::where('color_parent_id', $originalFamilyRootId)
                    ->where('product_role', 'P')->where('id', '!=', $product->id)
                    ->pluck('id')->map(fn ($id) => (int) $id)->values()->toArray();
                $selectedSizeChildIds = $syncSizeRelationships
                    ? array_values(array_filter(array_unique(array_filter((array) $request->input('parent_id', []))), fn ($childId) => (int) $childId !== (int) $product->id))
                    : $currentSizeChildIds;
                $selectedColorFamilyMemberIds = $syncColorRelationships
                    ? array_values(array_filter(array_unique(array_filter((array) $request->input('color_parent_id', []))), fn ($memberId) => (int) $memberId !== (int) $product->id))
                    : $currentColorFamilyMemberIds;
                $aiPreparation = ProductAiPreparation::where('product_id', $product->id)->lockForUpdate()->first();
                $submittedAiGeneratedAt = $request->filled('ai_generated_at')
                    ? Carbon::parse((string) $request->input('ai_generated_at'))
                    : null;
                $shouldCompleteAiPreparation = $aiPreparation?->status === ProductAiPreparation::STATUS_GENERATED
                    && $aiPreparation->generated_at
                    && $submittedAiGeneratedAt
                    && $aiPreparation->generated_at->equalTo($submittedAiGeneratedAt)
                    && $this->requestHasCompleteAiCatalogContent($request);

                if ($syncSizeRelationships && ! empty($selectedSizeChildIds)) {
                    $selectedSizeChildIds = Product::whereIn('id', $selectedSizeChildIds)
                        ->with('brand:id,name')->get(['id', 'brand_id', 'name', 'external_name', 'color', 'size'])
                        ->filter(fn (Product $candidate) => app(\App\Services\ProductRelationshipSearch::class)->compatibleSize($product, $candidate))
                        ->pluck('id')
                        ->map(fn ($childId) => (int) $childId)
                        ->values()
                        ->toArray();
                }

                // Uma cor que foi relacionada equivocadamente como variante de
                // tamanho pode voltar a ser a âncora da própria cor. Os demais
                // tamanhos com a mesma referência/cor acompanham essa nova âncora.
                $selectedColorCandidates = $syncColorRelationships
                    ? Product::whereIn('id', $selectedColorFamilyMemberIds)->get()
                    : collect();
                foreach ($selectedColorCandidates as $candidate) {
                    if ($candidate->product_role !== 'F' && empty($candidate->parent_id)) {
                        continue;
                    }

                    $oldParentId = (int) $candidate->parent_id;
                    $candidateReferenceKey = $candidate->relationshipReferenceKey();
                    $candidateColorKey = $candidate->relationshipColorKey();
                    $sameColorSiblingIds = Product::where('parent_id', $oldParentId)
                        ->where('id', '!=', $candidate->id)
                        ->get(['id', 'name', 'external_name', 'color', 'size'])
                        ->filter(fn (Product $sibling) => $sibling->relationshipReferenceKey() === $candidateReferenceKey
                            && $sibling->relationshipColorKey() === $candidateColorKey
                        )
                        ->pluck('id');

                    Product::where('id', $candidate->id)->update([
                        'parent_id' => null,
                        'color_parent_id' => $candidate->id,
                        'product_role' => 'P',
                    ]);

                    if ($sameColorSiblingIds->isNotEmpty()) {
                        Product::whereIn('id', $sameColorSiblingIds)->update([
                            'parent_id' => $candidate->id,
                            'color_parent_id' => $candidate->id,
                            'product_role' => 'F',
                        ]);
                    }
                }

                if ($syncColorRelationships) {
                    $selectedColorFamilyMemberIds = Product::whereIn('id', $selectedColorFamilyMemberIds)->where('product_role', 'P')->pluck('id')->map(fn ($memberId) => (int) $memberId)->unique()->values()->toArray();
                }
                $selectedColorFamilyMembers = $syncColorRelationships
                    ? Product::whereIn('id', $selectedColorFamilyMemberIds)->get(['id', 'color_parent_id'])
                    : collect();
                $resolveExistingFamilyRoot = function (Product $anchor): ?int {
                    $candidateRootId = ! empty($anchor->color_parent_id) ? (int) $anchor->color_parent_id : (int) $anchor->id;
                    $hasOtherAnchorsInFamily = Product::where('product_role', 'P')
                        ->where('id', '!=', $anchor->id)
                        ->where(function ($query) use ($candidateRootId) {
                            $query->where('id', $candidateRootId)->orWhere('color_parent_id', $candidateRootId);
                        })
                        ->exists();

                    if ($candidateRootId !== (int) $anchor->id || $hasOtherAnchorsInFamily) {
                        return $candidateRootId;
                    }

                    return null;
                };
                $selectedExistingFamilyRoots = $selectedColorFamilyMembers->map(fn ($member) => $resolveExistingFamilyRoot($member))->filter(fn ($rootId) => ! is_null($rootId))->map(fn ($rootId) => (int) $rootId)->unique()->values()->toArray();

                if (count($selectedExistingFamilyRoots) > 1) {
                    throw ValidationException::withMessages([
                        'color_parent_id' => 'No puedes mezclar productos de familias de color distintas en la misma relación.',
                    ]);
                }

                $shouldSyncColorFamily = $syncColorRelationships && (! $isCurrentlySizeVariant || $promoteToParent);
                $targetFamilyRootId = $promoteToParent ? (int) $product->id : ($shouldSyncColorFamily ? $selectedExistingFamilyRoots[0] ?? (int) $product->id : $originalFamilyRootId);
                $currentFamilyAnchorIds = $shouldSyncColorFamily
                    ? Product::where('product_role', 'P')
                        ->where(function ($query) use ($originalFamilyRootId) {
                            $query->where('id', $originalFamilyRootId)->orWhere('color_parent_id', $originalFamilyRootId);
                        })
                        ->pluck('id')
                        ->map(fn ($anchorId) => (int) $anchorId)
                        ->unique()
                        ->values()
                        ->toArray()
                    : [];
                $desiredColorAnchorIds = $shouldSyncColorFamily ? array_values(array_unique(array_merge([(int) $product->id], $selectedColorFamilyMemberIds))) : [];

                $data = [];
                foreach (['sku', 'brand_id', 'category_id', 'subcategory_id', 'childcategory_id', 'size', 'price', 'stock'] as $field) {
                    if ($fieldWasChanged($field) && $request->has($field)) {
                        $data[$field] = $request->input($field);
                    }
                }
                if (array_key_exists('size', $data)) {
                    $data['size'] = filled($data['size']) ? trim((string) $data['size']) : $product->inferredSize();
                }

                $translationsChanged = $fieldWasChanged('translate') && $request->has('translate');
                if ($translationsChanged && $request->has('translate.pt-br')) {
                    $data['name'] = $request->input('translate.pt-br.name');
                    $data['description'] = $request->input('translate.pt-br.details');
                }

                $colorsChanged = ($fieldWasChanged('no_color') || $fieldWasChanged('colors_values'))
                    && ($selectiveUpdate || $request->has('no_color') || $request->has('colors_values'));
                if ($colorsChanged) {
                    if ($request->has('no_color')) {
                        $data['color'] = null;
                        if (Product::supportsMultipleColors()) {
                            $data['colors'] = [];
                        }
                    } else {
                        $colors = array_values(array_unique(array_map('strtoupper', (array) $request->input('colors_values', []))));
                        $data['color'] = $colors[0] ?? null;
                        if (Product::supportsMultipleColors()) {
                            $data['colors'] = $colors;
                        }
                    }
                }

                if ($request->hasFile('photo')) {
                    if ($product->photo && Storage::disk('public')->exists($product->photo)) {
                        $usedElsewhere = Product::where('photo', $product->photo)->where('id', '!=', $product->id)->exists();

                        if (! $usedElsewhere) {
                            Storage::disk('public')->delete($product->photo);
                        }
                    }
                    $data['photo'] = $this->convertToWebp($request->file('photo'), 'photo');
                }

                $currentGallery = is_string($product->gallery) ? json_decode($product->gallery, true) : $product->gallery ?? [];
                if (! is_array($currentGallery)) {
                    $currentGallery = [];
                }

                $requestedGalleryRemovals = array_values(array_unique(array_filter(
                    (array) $request->input('gallery_remove', []),
                    fn ($path) => is_string($path) && in_array($path, $currentGallery, true)
                )));

                foreach ($requestedGalleryRemovals as $removedPath) {
                    $currentGallery = array_values(array_filter(
                        $currentGallery,
                        fn ($path) => $path !== $removedPath
                    ));

                    $usedElsewhere = Product::where('id', '!=', $product->id)
                        ->where(function ($query) use ($removedPath) {
                            $query->where('photo', $removedPath)
                                ->orWhereJsonContains('gallery', $removedPath);
                        })
                        ->exists();

                    if (! $usedElsewhere && Storage::disk('public')->exists($removedPath)) {
                        Storage::disk('public')->delete($removedPath);
                    }
                }

                $galleryChanged = ! empty($requestedGalleryRemovals) || $request->hasFile('gallery');
                if ($request->hasFile('gallery')) {
                    foreach ($request->file('gallery') as $image) {
                        $newImagePath = $this->convertToWebp($image, 'gallery');
                        if ($newImagePath) {
                            $currentGallery[] = $newImagePath;
                        }
                    }
                }
                if ($galleryChanged) {
                    $data['gallery'] = array_values($currentGallery);
                }

                $photoForStatus = $data['photo'] ?? $product->photo;
                $galleryForStatus = $data['gallery'] ?? $product->gallery;
                $descriptionForStatus = $data['description'] ?? $product->description;
                if (array_intersect(array_keys($data), ['photo', 'gallery', 'description', 'price', 'stock'])) {
                    $data['status'] = ! $product->is_outlet
                        && Product::hasUsableImage($photoForStatus, $galleryForStatus)
                        && (float) ($data['price'] ?? $product->price) >= Product::MINIMUM_VISIBLE_PRICE
                        && (int) ($data['stock'] ?? $product->stock) > 0
                        && trim((string) $descriptionForStatus) !== ''
                        ? 1 : 0;
                }

                if ($fieldWasChanged('highlights')) {
                    $data['highlights'] = json_encode($request->input('highlights', []));
                }
                if ($fieldWasChanged('stores')) {
                    $data['stores'] = $request->input('stores', []);
                }
                if ($shouldSyncColorFamily) {
                    $data['color_parent_id'] = $targetFamilyRootId;
                }
                if ($syncSizeRelationships || $shouldSyncColorFamily) {
                    $data['product_role'] = $promoteToParent || ! empty($selectedSizeChildIds) || ! empty($selectedColorFamilyMemberIds)
                        ? 'P'
                        : ($product->product_role ?: 'P');
                    if ($data['product_role'] === 'P') {
                        $data['parent_id'] = null;
                    }
                }

                $additionalCategoriesChanged = $fieldWasChanged('additional_categories');
                $catalogValuesChanged = $fieldWasChanged('catalog_values');
                $hasExplicitSideEffects = $additionalCategoriesChanged || $translationsChanged || $catalogValuesChanged
                    || $syncSizeRelationships || $shouldSyncColorFamily || $shouldCompleteAiPreparation;
                $product->forceFill($data);
                $productChangedFields = array_keys($product->getDirty());
                if ($productChangedFields || $hasExplicitSideEffects) {
                    if (auth()->check()) {
                        $product->updated_by = auth()->id();
                        $product->admin_edited_at = now();
                    }
                    $product->save();
                }
                if ($additionalCategoriesChanged) {
                    $this->syncAdditionalCategories($product, $request->input('additional_categories', []));
                }
                $resolvedParentColor = $product->color;

                if ($translationsChanged) {
                    foreach ($request->input('translate') as $locale => $translationData) {
                        if (empty($translationData['name']) && empty($translationData['details'])) {
                            continue;
                        }

                        ProductTranslation::updateOrCreate(
                            [
                                'product_id' => $product->id,
                                'locale' => $locale,
                            ],
                            [
                                'name' => $translationData['name'] ?? null,
                                'details' => $translationData['details'] ?? null,
                            ]
                        );
                    }
                }

                if ($syncSizeRelationships) {
                    Product::where('parent_id', $product->id)
                        ->whereNotIn('id', $selectedSizeChildIds)
                        ->update([
                            'parent_id' => null,
                            'color_parent_id' => DB::raw('id'),
                            'product_role' => 'P',
                        ]);
                }

                if (! empty($selectedSizeChildIds)) {
                    $children = Product::whereIn('id', $selectedSizeChildIds)
                        ->where('id', '!=', $product->id)
                        ->get();

                    foreach ($children as $child) {
                        if ($syncSizeRelationships) {
                            $childData = [
                                'parent_id' => $product->id,
                                'color_parent_id' => $targetFamilyRootId,
                                'color' => $resolvedParentColor,
                                'size' => $child->inferredSize(),
                                'product_role' => 'F',
                                'name' => $product->name,
                                'description' => $product->description,
                                'price' => $product->price,
                                'previous_price' => $product->previous_price,
                                'promotion_price' => $product->promotion_price,
                                'brand_id' => $product->brand_id,
                                'category_id' => $product->category_id,
                                'subcategory_id' => $product->subcategory_id,
                                'childcategory_id' => $product->childcategory_id,
                                'photo' => $product->photo,
                                // Query updates bypass the model's array casts.
                                'gallery' => json_encode($product->gallery ?? []),
                                'highlights' => $product->getRawOriginal('highlights'),
                                'stores' => json_encode($product->stores ?? []),
                            ];
                            if (Product::supportsMultipleColors()) {
                                $childData['colors'] = json_encode($product->product_colors);
                            }
                            if (! $child->is_outlet) {
                                $childData['status'] = $product->status;
                            }
                        } else {
                            $childData = [];
                            foreach (array_intersect($productChangedFields, [
                                'name', 'description', 'price', 'brand_id', 'category_id', 'subcategory_id',
                                'childcategory_id', 'photo', 'gallery', 'highlights', 'stores', 'color', 'colors', 'status',
                            ]) as $field) {
                                $childData[$field] = match ($field) {
                                    'gallery' => json_encode($product->gallery ?? []),
                                    'stores' => json_encode($product->stores ?? []),
                                    'colors' => json_encode($product->product_colors),
                                    'highlights' => $product->getRawOriginal('highlights'),
                                    default => $product->{$field},
                                };
                            }
                            if ($child->is_outlet) {
                                unset($childData['status']);
                            }
                        }

                        if ($childData) {
                            Product::where('id', $child->id)->update($childData);
                        }

                        if ($translationsChanged) {
                            foreach ($request->input('translate') as $locale => $translationData) {
                                ProductTranslation::updateOrCreate(
                                    [
                                        'product_id' => $child->id,
                                        'locale' => $locale,
                                    ],
                                    [
                                        'name' => $translationData['name'] ?? null,
                                        'details' => $translationData['details'] ?? null,
                                    ],
                                );
                            }
                        }
                    }
                }

                if ($shouldSyncColorFamily) {
                    $shouldDetachCurrentFamilyBranches = $targetFamilyRootId === $originalFamilyRootId || (int) $product->id === $originalFamilyRootId;
                    $colorAnchorsToDetach = $shouldDetachCurrentFamilyBranches ? array_values(array_diff($currentFamilyAnchorIds, $desiredColorAnchorIds)) : [];
                    foreach ($colorAnchorsToDetach as $anchorId) {
                        Product::where('id', $anchorId)
                            ->where('product_role', 'P')
                            ->update([
                                'color_parent_id' => $anchorId,
                            ]);

                        Product::where('parent_id', $anchorId)
                            ->where('product_role', 'F')
                            ->update([
                                'color_parent_id' => $anchorId,
                            ]);
                    }

                    $colorAnchorsToAttach = Product::whereIn('id', $desiredColorAnchorIds)->where('product_role', 'P')->pluck('id')->map(fn ($anchorId) => (int) $anchorId)->unique()->values()->toArray();

                    foreach ($colorAnchorsToAttach as $anchorId) {
                        Product::where('id', $anchorId)
                            ->where('product_role', 'P')
                            ->update([
                                'color_parent_id' => $targetFamilyRootId,
                            ]);

                        Product::where('parent_id', $anchorId)
                            ->where('product_role', 'F')
                            ->update([
                                'color_parent_id' => $targetFamilyRootId,
                            ]);
                    }
                }

                if ($shouldCompleteAiPreparation) {
                    $completedAt = now();
                    $aiPreparation->update([
                        'status' => ProductAiPreparation::STATUS_COMPLETED,
                        'error_message' => null,
                        'completed_at' => $completedAt,
                    ]);

                    if (! empty($selectedSizeChildIds)) {
                        foreach ($selectedSizeChildIds as $childId) {
                            ProductAiPreparation::updateOrCreate(
                                ['product_id' => $childId],
                                [
                                    'status' => ProductAiPreparation::STATUS_COMPLETED,
                                    'sources' => $aiPreparation->sources,
                                    'confidence' => $aiPreparation->confidence,
                                    'model' => $aiPreparation->model,
                                    'error_message' => null,
                                    'generated_at' => $aiPreparation->generated_at,
                                    'completed_at' => $completedAt,
                                ],
                            );
                        }
                    }
                }

                $attributeReport = ['errors' => [], 'rows' => []];
                if ($catalogValuesChanged && $request->has('catalog_values')) {
                    $attributeReport = app(\App\Services\CatalogAttributeService::class)->saveEditorProduct($product->fresh(), (array) $request->input('catalog_values'), auth()->id());
                }
                // Only manual corrections require returning to the editor. Invalid AI values
                // have already been rolled back independently by saveEditorProduct.
                $onlyAiFailures = count($attributeReport['rows']) === count($attributeReport['errors'])
                    && collect($attributeReport['rows'])->every(fn ($row) => filled(data_get($row, 'ai_proposal')));
                if ($attributeReport['errors'] && ! $onlyAiFailures) {
                    // Redirect to the saved product with only the failed attribute drafts.
                    // Other content and successful assignments have already been saved.
                    $reviewUrl = route('admin.products.edit', $product->id);
                    $returnTo = $request->input('return_to');
                    if ($returnTo && str_starts_with($returnTo, config('app.url'))) $reviewUrl .= '?'.http_build_query(['return_to' => $returnTo]);
                    $reviewUrl .= '#catalogProductAttributes';
                    session()->flash('catalog_attribute_errors', $attributeReport['errors']);
                    session()->flash('catalog_attribute_drafts', $attributeReport['rows']);
                    if ($request->expectsJson() || $request->ajax()) {
                        return response()->json(['success' => true, 'message' => 'Producto guardado. Hay atributos pendientes de revisión.',
                            'attribute_errors' => $attributeReport['errors'], 'redirect' => $reviewUrl]);
                    }
                    return redirect($reviewUrl)->with('success', 'Producto guardado. Revisá los atributos pendientes.');
                }

                $returnTo = $request->input('return_to');
                $redirectUrl = $returnTo && str_starts_with($returnTo, config('app.url')) ? $returnTo : route('admin.products.index');

                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'success' => true,
                        'message' => 'Produto e variações atualizados!',
                        'attribute_errors' => $attributeReport['errors'],
                        'redirect' => $redirectUrl,
                    ]);
                }

                if ($returnTo && str_starts_with($returnTo, config('app.url'))) {
                    return redirect($returnTo)->with('success', 'Produto e variações atualizados!');
                }

                return redirect()->route('admin.products.index')->with('success', 'Produto actualizado con éxito!');
            });
        } catch (ValidationException $e) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Dados inválidos.',
                    'errors' => $e->errors(),
                ], 422);
            }

            return back()->withErrors($e->errors())->withInput();
        } catch (\Exception $e) {
            \Log::error('Erro no Update de Produto: '.$e->getMessage());

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Erro ao salvar: '.$e->getMessage(),
                ], 500);
            }

            return back()
                ->with('error', 'Erro ao salvar: '.$e->getMessage())
                ->withInput();
        }
    }

    private function convertToWebp($image, $type)
    {

        try {
            return app(ImageConverterService::class)->toWebp($image, "products/{$type}", [
                'quality' => 85,
                'strict' => true,
            ]);
        } catch (\Exception $e) {
            \Log::error('Erro na conversão WebP: '.$e->getMessage());

            return null;
        }
    }

    private function deleteProductImages($product)
    {
        if ($product->photo && Storage::disk('public')->exists($product->photo)) {
            $usedElsewhere = Product::where('photo', $product->photo)->where('id', '!=', $product->id)->exists();
            if (! $usedElsewhere) {
                Storage::disk('public')->delete($product->photo);
            }
        }

        if ($product->gallery) {
            $gallery = is_string($product->gallery) ? json_decode($product->gallery, true) : (array) $product->gallery;
            foreach ($gallery as $img) {
                if (Storage::disk('public')->exists($img)) {
                    $usedElsewhere = Product::where('gallery', 'like', "%{$img}%")
                        ->where('id', '!=', $product->id)
                        ->exists();
                    if (! $usedElsewhere) {
                        Storage::disk('public')->delete($img);
                    }
                }
            }
        }
    }

    public function deleteGalleryImage(Request $request, $productId, $imageName)
    {
        $product = Product::findOrFail($productId);

        if (! $product->gallery) {
            return redirect()->back()->with('error', 'Produto não possui galeria.');
        }

        $gallery = is_array($product->gallery) ? $product->gallery : json_decode($product->gallery, true);

        if (! is_array($gallery)) {
            $gallery = [];
        }

        $imagePath = null;
        foreach ($gallery as $key => $img) {
            if (basename($img) === $imageName) {
                $imagePath = $img;
                unset($gallery[$key]);
                break;
            }
        }

        if ($imagePath && Storage::disk('public')->exists($imagePath)) {
            $usedElsewhere = Product::where('gallery', 'like', "%{$imagePath}%")
                ->where('id', '!=', $product->id)
                ->exists();

            if (! $usedElsewhere) {
                Storage::disk('public')->delete($imagePath);
            }
        }

        $product->gallery = array_values($gallery);
        $product->updated_by = auth()->id();
        $product->admin_edited_at = now();
        $product->save();

        return redirect()->back()->with('success', 'Imagem da galeria removida com sucesso!');
    }

    public function multiDeleteGalleryImage(Request $request, $productId)
    {
        $product = Product::findOrFail($productId);
        $imagesToDelete = explode(',', $request->image_names);

        $gallery = is_array($product->gallery) ? $product->gallery : json_decode($product->gallery, true);
        if (! is_array($gallery)) {
            return redirect()->back();
        }

        $newGallery = [];
        foreach ($gallery as $img) {
            if (in_array(basename($img), $imagesToDelete)) {
                if (Storage::disk('public')->exists($img)) {
                    $usedElsewhere = Product::where('gallery', 'like', "%{$img}%")
                        ->where('id', '!=', $product->id)
                        ->exists();

                    if (! $usedElsewhere) {
                        Storage::disk('public')->delete($img);
                    }
                }
            } else {
                $newGallery[] = $img;
            }
        }

        $product->gallery = array_values($newGallery);
        $product->updated_by = auth()->id();
        $product->admin_edited_at = now();
        $product->save();

        return redirect()
            ->back()
            ->with('success', count($imagesToDelete).' imagens removidas.');
    }

    public function deletePhoto($productId)
    {
        $product = Product::findOrFail($productId);
        if ($product->photo && Storage::disk('public')->exists($product->photo)) {
            $usedElsewhere = Product::where('photo', $product->photo)->where('id', '!=', $product->id)->exists();

            if (! $usedElsewhere) {
                Storage::disk('public')->delete($product->photo);
            }

            $product->photo = null;
            $product->updated_by = auth()->id();
            $product->admin_edited_at = now();
            $product->save();

            return redirect()->back()->with('success', 'Foto principal removida com sucesso!');
        }

        return redirect()->back()->with('error', 'Produto não possui foto principal.');
    }

    public function destroy($id)
    {
        $product = Product::find($id);
        if ($product) {
            $this->deleteProductImages($product);
            $product->delete();
        }

        if (request()->expectsJson() || request()->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Produto excluído com sucesso!',
            ]);
        }

        return redirect()->route('admin.products.index')->with('success', 'Produto excluído com sucesso!');
    }

    // Revalida em massa: ativa quem passa nas regras mínimas e desativa quem não passa.
    // Existe porque o status normalmente já é recalculado ao editar um produto (update()),
    // mas atualizações que não passam por lá (ex.: ajuste de estoque direto) podem deixá-lo desatualizado.
    public function revalidateStatus(ProductFeedRefreshService $feedRefresh)
    {
        $products = Product::select(['id', 'photo', 'gallery', 'description', 'price', 'stock', 'status', 'is_outlet'])->get();

        $toActivate = [];
        $toDeactivate = [];

        foreach ($products as $product) {
            $shouldBeActive = $product->meetsActiveRequirements();

            if ($shouldBeActive && ! $product->status) {
                $toActivate[] = $product->id;
            } elseif (! $shouldBeActive && $product->status) {
                $toDeactivate[] = $product->id;
            }
        }

        $auditData = [
            'updated_by' => auth()->id(),
            'admin_edited_at' => now(),
        ];

        if (! empty($toActivate)) {
            Product::whereIn('id', $toActivate)->update(array_merge(['status' => 1], $auditData));
        }

        if (! empty($toDeactivate)) {
            Product::whereIn('id', $toDeactivate)->update(array_merge(['status' => 0], $auditData));
        }

        if (! empty($toActivate) || ! empty($toDeactivate)) {
            $feedRefresh->markDirty();
        }

        return response()->json([
            'success' => true,
            'activated_ids' => $toActivate,
            'deactivated_ids' => $toDeactivate,
            'message' => count($toActivate).' produto(s) ativado(s) e '.count($toDeactivate).' desativado(s).',
        ]);
    }

    public function getSubcategories($categoryId)
    {
        return response()->json(
            app(StoreTaxonomyService::class)->subcategories(Subcategory::query())
                ->where('category_id', $categoryId)
                ->orderBy('name')
                ->get(['id', 'name', 'slug', 'category_id'])
        );
    }

    public function getChildcategories($subcategoryId)
    {
        return response()->json(
            app(StoreTaxonomyService::class)->childCategories(CategoriasFilhas::query())
                ->where('subcategory_id', $subcategoryId)
                ->orderBy('name')
                ->get(['id', 'name', 'slug', 'subcategory_id'])
        );
    }

    public function toggleStatus($id)
    {
        $product = Product::findOrFail($id);

        if ($product->is_outlet) {
            return response()->json([
                'success' => false,
                'message' => 'Produtos em outlet não podem ser ativados no e-commerce. Restaure-o primeiro na gestão de outlet.',
            ], 422);
        }

        $product->status = ! $product->status;
        $product->updated_by = auth()->id();
        $product->admin_edited_at = now();
        $product->save();

        if (request()->expectsJson() || request()->ajax()) {
            return response()->json([
                'success' => true,
                'status' => (int) $product->status,
                'message' => 'Status do produto atualizado!',
            ]);
        }

        return redirect()->back()->with('success', 'Status do produto atualizado!');
    }

    public function updateHighlights(Request $request, $id)
    {
        $product = Product::findOrFail($id);

        $highlights = $request->input('highlights', []);
        $product->highlights = json_encode($highlights);
        $product->updated_by = auth()->id();
        $product->admin_edited_at = now();
        $product->save();

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Destaques atualizados com sucesso!',
            ]);
        }

        return redirect()->route('admin.products.index')->with('success', 'Destaques atualizados com sucesso!');
    }

    public function review(Request $request)
    {
        $mesSelecionado = $request->get('mes', Carbon::now()->format('Y-m'));
        $dataInicio = Carbon::parse($mesSelecionado)->startOfMonth();
        $dataFim = Carbon::parse($mesSelecionado)->endOfMonth();

        $mesesDisponiveis = [];
        for ($i = 0; $i < 6; $i++) {
            $data = Carbon::now()->subMonths($i);
            $mesesDisponiveis[] = [
                'value' => $data->format('Y-m'),
                'label' => $data->translatedFormat('F Y'),
            ];
        }

        [$products, $opticalAvailable] = $this->reviewProducts($dataInicio, $dataFim);
        $localProducts = $this->productReviewLocalProducts($products);
        $localProductsById = $localProducts->keyBy('id');
        $localProductsBySku = $localProducts->keyBy(fn (Product $product) => mb_strtolower(trim((string) $product->sku)));
        $parentsWithAvailableChild = $this->productReviewParentsWithAvailableChild($localProducts);
        $reviewUrl = route('admin.products.review', ['mes' => $mesSelecionado]);
        $edicoesPorDia = $products
            ->groupBy(fn ($product) => $product->admin_edited_at->format('Y-m-d'))
            ->map(fn ($group, $dia) => (object) ['dia' => $dia, 'total' => $group->count()])
            ->sortKeysDesc()
            ->values();
        $detalhesProdutos = $products
            ->map(function ($product) use ($localProductsById, $localProductsBySku, $parentsWithAvailableChild, $reviewUrl) {
                $skuKey = mb_strtolower(trim((string) $product->sku));
                $localProduct = $product->source === 'plataforma'
                    ? $localProductsById->get($product->id)
                    : $localProductsBySku->get($skuKey);
                $imageUrl = $localProduct ? $this->productReviewImageUrl($localProduct) : null;
                $frontAvailable = $localProduct
                    ? $this->productReviewHasPublicPage($localProduct, $parentsWithAvailableChild)
                    : false;

                return (object) [
                    'id' => $product->id,
                    'dia' => $product->admin_edited_at->format('Y-m-d'),
                    'edited_at' => $product->admin_edited_at->format('H:i'),
                    'name' => $product->external_name ?: $product->name,
                    'sku' => $product->sku,
                    'ref_code' => $product->ref_code,
                    'editor_label' => $product->editor_label,
                    'source' => $product->source,
                    'source_label' => $product->source === 'otica' ? 'Ótica' : 'SAX',
                    'status' => $localProduct ? (int) $localProduct->status : null,
                    'image_url' => $imageUrl,
                    'has_image' => $imageUrl !== null,
                    'admin_url' => $localProduct ? route('admin.products.edit', [
                        'product' => $localProduct->id,
                        'return_to' => $reviewUrl,
                    ]) : null,
                    'front_url' => $frontAvailable
                        ? route('produto.show', $localProduct->slug ?: $localProduct->id)
                        : null,
                    'front_available' => $frontAvailable,
                ];
            })
            ->groupBy('dia');

        return view('admin.products.review', compact('edicoesPorDia', 'detalhesProdutos', 'mesesDisponiveis', 'mesSelecionado', 'opticalAvailable'));
    }

    public function reviewPdf(Request $request): Response
    {
        $data = $request->validate([
            'period' => ['required', 'in:day,week,month,custom'],
            'day' => ['nullable', 'required_if:period,day', 'date_format:Y-m-d'],
            'week' => ['nullable', 'required_if:period,week', 'regex:/^\d{4}-W\d{2}$/'],
            'month' => ['nullable', 'required_if:period,month', 'date_format:Y-m'],
            'start_date' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'filter_search' => ['nullable', 'string', 'max:150'],
            'filter_editor' => ['nullable', 'string', 'max:150'],
            'filter_source' => ['nullable', 'in:plataforma,otica'],
            'filter_status' => ['nullable', 'in:0,1,unknown'],
            'filter_image' => ['nullable', 'in:with,without'],
            'filter_front' => ['nullable', 'in:available,unavailable'],
        ], [
            'week.regex' => 'Selecione uma semana válida.',
            'end_date.after_or_equal' => 'A data final deve ser igual ou posterior à data inicial.',
        ]);

        [$start, $end, $periodLabel, $filePeriod] = match ($data['period']) {
            'day' => [
                Carbon::createFromFormat('Y-m-d', $data['day'])->startOfDay(),
                Carbon::createFromFormat('Y-m-d', $data['day'])->endOfDay(),
                'Dia '.Carbon::createFromFormat('Y-m-d', $data['day'])->format('d/m/Y'),
                'dia-'.$data['day'],
            ],
            'week' => $this->productReviewWeekRange($data['week']),
            'month' => [
                Carbon::createFromFormat('Y-m', $data['month'])->startOfMonth(),
                Carbon::createFromFormat('Y-m', $data['month'])->endOfMonth(),
                ucfirst(Carbon::createFromFormat('Y-m', $data['month'])->translatedFormat('F Y')),
                'mes-'.$data['month'],
            ],
            'custom' => [
                Carbon::createFromFormat('Y-m-d', $data['start_date'])->startOfDay(),
                Carbon::createFromFormat('Y-m-d', $data['end_date'])->endOfDay(),
                'Período de '.Carbon::createFromFormat('Y-m-d', $data['start_date'])->format('d/m/Y')
                    .' a '.Carbon::createFromFormat('Y-m-d', $data['end_date'])->format('d/m/Y'),
                'periodo-'.$data['start_date'].'-a-'.$data['end_date'],
            ],
        };

        [$products, $opticalAvailable] = $this->reviewProducts($start, $end);

        $filters = [
            'search' => trim((string) ($data['filter_search'] ?? '')),
            'editor' => (string) ($data['filter_editor'] ?? ''),
            'source' => (string) ($data['filter_source'] ?? ''),
            'status' => (string) ($data['filter_status'] ?? ''),
            'image' => (string) ($data['filter_image'] ?? ''),
            'front' => (string) ($data['filter_front'] ?? ''),
        ];
        $localProducts = $this->productReviewLocalProducts($products);
        $localProductsById = $localProducts->keyBy('id');
        $localProductsBySku = $localProducts->keyBy(fn (Product $product) => mb_strtolower(trim((string) $product->sku)));
        $parentsWithAvailableChild = $this->productReviewParentsWithAvailableChild($localProducts);
        $searchNeedle = mb_strtolower(Str::ascii($filters['search']));

        $products = $products
            ->map(function ($product) use ($localProductsById, $localProductsBySku, $parentsWithAvailableChild) {
                $localProduct = $this->productReviewLocalProduct($product, $localProductsById, $localProductsBySku);
                $product->review_status = $localProduct ? (int) $localProduct->status : null;
                $product->review_has_image = $localProduct
                    ? $this->productReviewImageUrl($localProduct) !== null
                    : false;
                $product->review_front_available = $localProduct
                    ? $this->productReviewHasPublicPage($localProduct, $parentsWithAvailableChild)
                    : false;
                $product->source_label = $product->source === 'otica' ? 'Ótica' : 'SAX';

                return $product;
            })
            ->filter(function ($product) use ($filters, $searchNeedle): bool {
                if ($searchNeedle !== '') {
                    $haystack = mb_strtolower(Str::ascii(implode(' ', [
                        $product->external_name ?: $product->name,
                        $product->sku,
                        $product->ref_code,
                    ])));

                    if (! str_contains($haystack, $searchNeedle)) {
                        return false;
                    }
                }

                if ($filters['editor'] !== '' && $product->editor_label !== $filters['editor']) {
                    return false;
                }

                if ($filters['source'] !== '' && $product->source !== $filters['source']) {
                    return false;
                }

                if ($filters['status'] === 'unknown' && $product->review_status !== null) {
                    return false;
                }

                if (in_array($filters['status'], ['0', '1'], true)
                    && (string) $product->review_status !== $filters['status']) {
                    return false;
                }

                if ($filters['image'] === 'with' && ! $product->review_has_image) {
                    return false;
                }

                if ($filters['image'] === 'without' && $product->review_has_image) {
                    return false;
                }

                if ($filters['front'] === 'available' && ! $product->review_front_available) {
                    return false;
                }

                if ($filters['front'] === 'unavailable' && $product->review_front_available) {
                    return false;
                }

                return true;
            })
            ->values();

        $filterLabels = collect([
            $filters['search'] !== '' ? 'Busca: “'.$filters['search'].'”' : null,
            $filters['editor'] !== '' ? 'Editor: '.$filters['editor'] : null,
            $filters['source'] !== '' ? 'Origem: '.($filters['source'] === 'otica' ? 'Ótica' : 'SAX') : null,
            $filters['status'] !== '' ? 'Status: '.([
                '0' => 'Inativos',
                '1' => 'Ativos',
                'unknown' => 'Sem correspondente',
            ][$filters['status']]) : null,
            $filters['image'] !== '' ? 'Imagem: '.($filters['image'] === 'with' ? 'Com imagem' : 'Sem imagem') : null,
            $filters['front'] !== '' ? 'Front: '.($filters['front'] === 'available' ? 'Disponíveis' : 'Sem página pública') : null,
        ])->filter()->values();

        $reportMetrics = [
            'editors' => $products->pluck('editor_label')->filter()->unique()->count(),
            'without_image' => $products->where('review_has_image', false)->count(),
            'without_front' => $products->where('review_front_available', false)->count(),
        ];

        $dailyTotals = $products
            ->groupBy(fn ($product) => $product->admin_edited_at->format('Y-m-d'))
            ->map->count()
            ->sortKeysDesc();

        return Pdf::loadView('admin.products.review-report', compact(
            'products',
            'dailyTotals',
            'start',
            'end',
            'periodLabel',
            'opticalAvailable',
            'filterLabels',
            'reportMetrics'
        ))
            ->setPaper('a4', 'landscape')
            ->download('relatorio-produtos-editados-'.$filePeriod.'.pdf');
    }

    private function reviewProducts(Carbon $start, Carbon $end): array
    {
        $products = Product::with('editor:id,name')
            ->whereBetween('admin_edited_at', [$start, $end])
            ->whereNotNull('updated_by')
            ->get(['id', 'name', 'external_name', 'sku', 'ref_code', 'updated_by', 'admin_edited_at'])
            ->map(fn (Product $product) => (object) [
                'id' => $product->id,
                'name' => $product->name,
                'external_name' => $product->external_name,
                'sku' => $product->sku,
                'ref_code' => $product->ref_code,
                'admin_edited_at' => $product->admin_edited_at,
                'editor_label' => $product->editor?->name ?: 'Usuário removido',
                'source' => 'plataforma',
            ]);

        if (app(StoreControlService::class)->isOtica()) {
            return [$products->sortByDesc('admin_edited_at')->values(), true];
        }

        $connection = (string) config('catalog-sync.connection');
        if (! filled(config("database.connections.{$connection}.database"))) {
            return [$products->sortByDesc('admin_edited_at')->values(), false];
        }

        try {
            $opticalProducts = DB::connection($connection)
                ->table('products as p')
                ->leftJoin('users as u', 'u.id', '=', 'p.updated_by')
                ->whereBetween('p.admin_edited_at', [$start, $end])
                ->whereNotNull('p.updated_by')
                ->where('p.price', '>=', Product::MINIMUM_VISIBLE_PRICE)
                ->get(['p.id', 'p.name', 'p.external_name', 'p.sku', 'p.ref_code', 'p.admin_edited_at', 'u.name as editor_name'])
                ->map(fn ($product) => (object) [
                    'id' => $product->id,
                    'name' => $product->name,
                    'external_name' => $product->external_name,
                    'sku' => $product->sku,
                    'ref_code' => $product->ref_code,
                    'admin_edited_at' => Carbon::parse($product->admin_edited_at),
                    'editor_label' => 'Ótica · '.($product->editor_name ?: 'Usuário removido'),
                    'source' => 'otica',
                ]);
        } catch (Throwable $exception) {
            Log::warning('Optical product edit report could not read peer database.', [
                'error' => $exception->getMessage(),
            ]);

            return [$products->sortByDesc('admin_edited_at')->values(), false];
        }

        return [$this->latestProductEdits($products->concat($opticalProducts)), true];
    }

    private function productReviewLocalProducts(Collection $products): Collection
    {
        if ($products->isEmpty()) {
            return collect();
        }

        return Product::query()
            ->with('category:id,status')
            ->where(function ($query) use ($products): void {
                $ids = $products->where('source', 'plataforma')->pluck('id')->filter()->values();
                $skus = $products->pluck('sku')->filter(fn ($sku) => filled(trim((string) $sku)))->unique()->values();

                if ($ids->isNotEmpty()) {
                    $query->whereIn('id', $ids);
                }

                if ($skus->isNotEmpty()) {
                    $ids->isNotEmpty()
                        ? $query->orWhereIn('sku', $skus)
                        : $query->whereIn('sku', $skus);
                }
            })
            ->get([
                'id', 'sku', 'slug', 'photo', 'thumbnail', 'gallery', 'status',
                'stock', 'product_role', 'category_id', 'is_outlet',
            ]);
    }

    private function productReviewParentsWithAvailableChild(Collection $localProducts): Collection
    {
        $parentIds = $localProducts
            ->filter(fn (Product $product) => $product->product_role === 'P'
                && ((int) $product->status !== 1 || (int) $product->stock <= 0))
            ->pluck('id');

        if ($parentIds->isEmpty()) {
            return collect();
        }

        return Product::inActiveCategory()
            ->whereIn('parent_id', $parentIds)
            ->where('product_role', 'F')
            ->where('is_outlet', false)
            ->where('status', 1)
            ->where('stock', '>', 0)
            ->pluck('parent_id')
            ->map(fn ($parentId) => (int) $parentId)
            ->flip();
    }

    private function productReviewLocalProduct(
        object $product,
        Collection $localProductsById,
        Collection $localProductsBySku
    ): ?Product {
        if ($product->source === 'plataforma') {
            return $localProductsById->get($product->id);
        }

        return $localProductsBySku->get(mb_strtolower(trim((string) $product->sku)));
    }

    private function productReviewHasPublicPage(Product $product, Collection $parentsWithAvailableChild): bool
    {
        if ($product->is_outlet || (int) $product->category?->status !== 1) {
            return false;
        }

        if ($product->product_role === 'P') {
            return ((int) $product->status === 1 && (int) $product->stock > 0)
                || $parentsWithAvailableChild->has($product->id);
        }

        return (int) $product->status === 1;
    }

    private function productReviewImageUrl(Product $product): ?string
    {
        $images = collect([$product->photo, $product->thumbnail])->merge((array) $product->gallery);

        foreach ($images->filter() as $image) {
            $image = trim((string) $image);

            if (filter_var($image, FILTER_VALIDATE_URL)) {
                return $image;
            }

            if (Storage::disk('public')->exists($image)) {
                return Storage::url($image);
            }
        }

        return null;
    }

    private function latestProductEdits(Collection $products): Collection
    {
        return $products
            ->sort(function ($a, $b): int {
                $byDate = $b->admin_edited_at->getTimestamp() <=> $a->admin_edited_at->getTimestamp();

                return $byDate ?: (($b->source === 'otica') <=> ($a->source === 'otica'));
            })
            ->unique(function ($product): string {
                $sku = mb_strtolower(trim((string) $product->sku));

                return $sku !== '' ? 'sku:'.$sku : $product->source.':'.$product->id;
            })
            ->values();
    }

    private function productReviewWeekRange(string $weekValue): array
    {
        preg_match('/^(\d{4})-W(\d{2})$/', $weekValue, $matches);

        $start = Carbon::now()
            ->setISODate((int) $matches[1], (int) $matches[2])
            ->startOfWeek()
            ->startOfDay();
        $end = $start->copy()->endOfWeek()->endOfDay();

        return [
            $start,
            $end,
            'Semana de '.$start->format('d/m/Y').' a '.$end->format('d/m/Y'),
            'semana-'.$weekValue,
        ];
    }
}
