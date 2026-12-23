<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Imports\ProductAiSkuImport;
use App\Jobs\GenerateProductAiPreparation;
use App\Models\Brand;
use App\Models\CategoriasFilhas;
use App\Models\Category;
use App\Models\ContactGuideEntry;
use App\Models\Product;
use App\Models\ProductAiBatch;
use App\Models\ProductAiBatchItem;
use App\Models\ProductAiPreparation;
use App\Models\Subcategory;
use App\Services\ContactGuideSuggestionMatcher;
use App\Services\ProductAiBatchDraftBuilder;
use App\Services\ProductCatalogReadiness;
use App\Services\StoreTaxonomyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

class ProductAiBatchController extends Controller
{
    public function index()
    {
        $readiness = app(ProductCatalogReadiness::class);
        $batches = ProductAiBatch::with([
            'creator:id,name',
            'items.product:id,sku,name,external_name,description,photo,gallery,brand_id,category_id,subcategory_id,childcategory_id,price,stock',
        ])
            ->latest()
            ->paginate(15);
        $batches->getCollection()->each(function (ProductAiBatch $batch) use ($readiness): void {
            $batch->setAttribute('catalog_readiness', $readiness->batch($batch));
        });
        $brands = Brand::where('status', 1)->orderBy('name')->get(['id', 'name']);
        $categories = app(StoreTaxonomyService::class)->categories(Category::query())
            ->where('status', 1)->orderBy('name')->get(['id', 'name']);
        $subcategories = app(StoreTaxonomyService::class)->subcategories(Subcategory::query())
            ->whereIn('category_id', $categories->pluck('id'))
            ->orderBy('name')
            ->get(['id', 'category_id', 'name']);
        $childcategories = app(StoreTaxonomyService::class)->childCategories(CategoriasFilhas::query())
            ->whereIn('subcategory_id', $subcategories->pluck('id'))
            ->orderBy('name')
            ->get(['id', 'category_id', 'subcategory_id', 'name']);

        return view('admin.products.ai-batches.index', compact(
            'batches',
            'brands',
            'categories',
            'subcategories',
            'childcategories',
        ));
    }

    public function catalogProducts(Request $request)
    {
        $readiness = app(ProductCatalogReadiness::class);
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'brand_id' => ['nullable', 'integer', 'min:1'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'subcategory_id' => ['nullable', 'integer', 'min:1'],
            'childcategory_id' => ['nullable', 'integer', 'min:1'],
            'ai_preparation_filter' => ['nullable', 'in:pending,prepared,missing_photo,review'],
            'batch_membership' => ['nullable', 'in:available,in_batch,all'],
            'per_page' => ['nullable', 'integer', 'in:20,30,50,100'],
            'select_all' => ['nullable', 'boolean'],
        ] + \App\Services\ProductAiCatalogFilters::rules($request->all()));

        $search = trim((string) ($validated['search'] ?? ''));
        $aiPreparationFilter = $validated['ai_preparation_filter'] ?? null;
        $batchMembership = $validated['batch_membership'] ?? 'available';
        $perPage = (int) ($validated['per_page'] ?? 20);

        $this->validateTaxonomyFilters($validated);

        // These two states depend on whether an image really exists in storage,
        // so keep the same semantics used by the admin product listing.
        $productsWithUsableImages = null;
        if (in_array($aiPreparationFilter, ['prepared', 'missing_photo'], true)) {
            $productsWithUsableImages = Product::query()
                ->whereHas('aiPreparation', fn ($query) => $query->where('status', ProductAiPreparation::STATUS_COMPLETED))
                ->get(['id', 'photo', 'gallery'])
                ->filter(fn (Product $product) => Product::hasUsableImage($product->photo, $product->gallery))
                ->pluck('id')
                ->all();
        }

        $products = Product::query()
            ->select([
                'id',
                'sku',
                'name',
                'external_name',
                'ref_code',
                'photo',
                'gallery',
                'description',
                'price',
                'stock',
                'admin_edited_at',
                'views',
                'created_at',
                'brand_id',
                'category_id',
                'subcategory_id',
                'childcategory_id',
                'status',
            ])
            ->with([
                'brand:id,name',
                'category:id,name',
                'subcategory:id,name',
                'categoriasFilhas:id,name',
                'aiPreparation:id,product_id,status',
            ])
            ->withExists(['aiBatchItems as in_ai_batch'])
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($searchQuery) use ($search) {
                    $searchQuery
                        ->where('sku', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%")
                        ->orWhere('external_name', 'like', "%{$search}%")
                        ->orWhere('ref_code', 'like', "%{$search}%");
                });
            })
            ->when(
                filled($validated['brand_id'] ?? null),
                fn ($query) => $query->where('brand_id', $validated['brand_id'])
            )
            ->when(
                filled($validated['category_id'] ?? null),
                fn ($query) => $query->where('category_id', $validated['category_id'])
            )
            ->when(
                filled($validated['subcategory_id'] ?? null),
                fn ($query) => $query->where('subcategory_id', $validated['subcategory_id'])
            )
            ->when(
                filled($validated['childcategory_id'] ?? null),
                fn ($query) => $query->where('childcategory_id', $validated['childcategory_id'])
            )
            ->when($aiPreparationFilter === 'pending', function ($query) {
                $query->where(function ($pending) {
                    $pending
                        ->whereDoesntHave('aiPreparation')
                        ->orWhereHas('aiPreparation', fn ($preparation) => $preparation->where('status', ProductAiPreparation::STATUS_GENERATED)
                        );
                });
            })
            ->when($aiPreparationFilter === 'prepared', function ($query) use ($productsWithUsableImages) {
                $query
                    ->whereHas('aiPreparation', fn ($preparation) => $preparation->where('status', ProductAiPreparation::STATUS_COMPLETED)
                    )
                    ->whereIn('products.id', $productsWithUsableImages ?? []);
            })
            ->when($aiPreparationFilter === 'missing_photo', function ($query) use ($productsWithUsableImages) {
                $query->whereHas('aiPreparation', fn ($preparation) => $preparation->where('status', ProductAiPreparation::STATUS_COMPLETED)
                );

                if ($productsWithUsableImages !== []) {
                    $query->whereNotIn('products.id', $productsWithUsableImages);
                }
            })
            ->when($aiPreparationFilter === 'review', fn ($query) => $query->whereHas('aiPreparation', fn ($preparation) => $preparation->whereIn('status', [
                ProductAiPreparation::STATUS_NOT_FOUND,
                ProductAiPreparation::STATUS_FAILED,
            ])
            )
            )
            ->when($batchMembership === 'available', fn ($query) => $query->whereDoesntHave('aiBatchItems'))
            ->when($batchMembership === 'in_batch', fn ($query) => $query->whereHas('aiBatchItems'))
            ->tap(fn ($query) => app(\App\Services\ProductAiCatalogFilters::class)->apply($query, $validated));

        if ($request->boolean('select_all')) {
            $total = (clone $products)->reorder()->count();
            $selectableProducts = (clone $products)->whereDoesntHave('aiBatchItems');
            $selectableTotal = (clone $selectableProducts)->reorder()->count();
            if ($selectableTotal > 1000) {
                throw ValidationException::withMessages([
                    'selection' => "Hay {$selectableTotal} productos disponibles en el resultado. Aplicá más filtros para seleccionar hasta 1.000.",
                ]);
            }

            $selectionProducts = $selectableProducts->setEagerLoads([])->get();

            return response()->json([
                'data' => $selectionProducts->filter(fn (Product $product) => filled($product->sku))->map(fn (Product $product) => [
                    'sku' => $product->sku,
                    'name' => $product->name ?: $product->external_name,
                ])->values(),
                'meta' => ['total' => $total, 'selectable_total' => $selectableTotal, 'selection' => true],
            ]);
        }

        $selectableTotal = (clone $products)->reorder()->whereDoesntHave('aiBatchItems')->count();
        $products = $products->paginate($perPage);

        return response()->json([
            'data' => $products->getCollection()->map(function (Product $product) use ($readiness): array {
                $productReadiness = $readiness->product($product);

                return [
                    'id' => $product->id,
                    'sku' => $product->sku,
                    'name' => $product->name ?: $product->external_name,
                    'external_name' => $product->external_name,
                    'ref_code' => $product->ref_code,
                    'image_url' => $product->photo_url,
                    'brand' => $product->brand?->name,
                    'category' => $product->category?->name,
                    'subcategory' => $product->subcategory?->name,
                    'childcategory' => $product->categoriasFilhas?->name,
                    'ai_status' => $product->productAiDisplayStatus(),
                    'never_edited' => $product->admin_edited_at === null,
                    'views' => (int) ($product->views ?? 0),
                    'has_image' => Product::hasUsableImage($product->photo, $product->gallery),
                    'in_ai_batch' => (bool) $product->in_ai_batch,
                    'readiness' => $productReadiness,
                    'needs_attention' => collect([
                        $product->admin_edited_at === null ? 'Nunca editado' : null,
                    ])->concat($productReadiness['missing'])->filter()->unique()->values(),
                ];
            })->values(),
            'meta' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
                'selectable_total' => $selectableTotal,
            ],
        ]);
    }

    public function preview(Request $request, ProductAiBatchDraftBuilder $draftBuilder)
    {
        $validated = $request->validate([
            'attributes_only' => 'nullable|boolean',
            'file' => ['nullable', 'required_without:skus', 'file', 'mimes:xlsx', 'max:5120'],
            'skus' => ['nullable', 'required_without:file', 'string', 'max:100000'],
        ], [
            'file.mimes' => 'El archivo debe estar en formato Excel .xlsx.',
            'file.required_without' => 'Subí un Excel o pegá los códigos.',
            'skus.required_without' => 'Subí un Excel o pegá los códigos.',
        ]);

        $rawSkus = collect();
        $sourceType = $request->hasFile('file') ? 'xlsx' : 'paste';
        $originalFilename = null;

        if ($request->hasFile('file')) {
            try {
                $rows = collect(Excel::toArray(new ProductAiSkuImport, $request->file('file'))[0] ?? []);
            } catch (Throwable $exception) {
                report($exception);
                throw ValidationException::withMessages([
                    'file' => 'No pudimos leer el archivo. Verificá que sea un Excel .xlsx válido.',
                ]);
            }
            $header = collect(['codigo', 'sku', 'referencia'])->first(fn ($candidate) => $rows->contains(fn ($row) => array_key_exists($candidate, $row)));
            if (! $header) {
                throw ValidationException::withMessages([
                    'file' => 'No encontramos una columna llamada código, codigo, sku o referencia.',
                ]);
            }
            $rawSkus = $rawSkus->concat(
                $rows->pluck($header)->map(fn ($value) => $this->normalizeCellValue($value))->filter()
            );
            $originalFilename = $request->file('file')->getClientOriginalName();
        }

        if (filled($validated['skus'] ?? null)) {
            $rawSkus = $rawSkus->concat(
                collect(preg_split('/[\s,;]+/u', (string) $validated['skus'], -1, PREG_SPLIT_NO_EMPTY))
                    ->map(fn ($value) => trim((string) $value))
                    ->filter()
            );
        }

        $rawSkus = $rawSkus->values();
        $inputField = filled($validated['skus'] ?? null) ? 'skus' : 'file';

        $batch = DB::transaction(function () use ($rawSkus, $sourceType, $originalFilename, $inputField, $draftBuilder, $request) {
            $batch = ProductAiBatch::create([
                'created_by' => auth()->id(),
                'attributes_only' => $request->boolean('attributes_only'),
                'source_type' => $sourceType,
                'original_filename' => $originalFilename,
                'status' => ProductAiBatch::STATUS_DRAFT,
            ]);
            $draftBuilder->rebuild($batch, $rawSkus, $inputField);

            return $batch;
        });

        return redirect()->route('admin.products.ai-batches.show', $batch);
    }

    public function show(ProductAiBatch $batch)
    {
        $readiness = app(ProductCatalogReadiness::class);
        $batch->load([
            'items.product:id,sku,name,external_name,description,photo,gallery,brand_id,category_id,subcategory_id,childcategory_id,price,stock',
            'items.product.brand:id,name',
            'items.product.aiPreparation',
            'creator:id,name',
        ]);
        $counts = $batch->items->countBy('status');
        $batchReadiness = $readiness->batch($batch);
        $batch->items->each(function (ProductAiBatchItem $item) use ($readiness): void {
            $item->setAttribute('catalog_readiness', $readiness->product($item->product));
        });
        $groupedCount = $batch->items->sum(fn ($item) => max(0, count($item->source_skus ?: []) - 1));
        $batchSkus = $batch->items
            ->flatMap(fn ($item) => $item->source_skus ?: [$item->submitted_sku])
            ->filter()
            ->unique(fn ($sku) => mb_strtolower((string) $sku))
            ->values();

        $guideEntries = ContactGuideEntry::with('location:id,name,active')
            ->where('active', true)->whereHas('location', fn ($query) => $query->where('active', true))
            ->orderBy('sort_order')->orderBy('id')->get();
        $guideContacts = $guideEntries->map(function (ContactGuideEntry $entry) {
            $location = Str::lower(Str::ascii((string) $entry->location?->name));
            $building = match (true) {
                Str::contains($location, ['guembe', 'casona', 'distrito']) => 'distrito',
                Str::contains($location, 'dubai') => 'dubai',
                Str::contains($location, 'department store') => 'department',
                default => null,
            };
            if (! $building) {
                return null;
            }
            $place = match (true) {
                Str::contains($location, 'guembe') => 'Guembe',
                Str::contains($location, 'casona') => 'Casona',
                default => $entry->location?->name,
            };

            return [
                'id' => (string) $entry->id,
                'building' => $building,
                'label' => collect([$entry->translated('sector'), $place, $entry->translated('floor')])->filter()->implode(' · '),
                'phone' => (string) $entry->phone,
                'brands' => collect($entry->brands ?? [])
                    ->filter(fn ($brand) => is_string($brand) && trim($brand) !== '')
                    ->map(fn ($brand) => trim($brand))
                    ->values()
                    ->all(),
            ];
        })->filter()->values();
        $consultationProducts = Product::withoutGlobalScopes()->whereIn('sku', $batchSkus)
            ->with([
                'brand:id,name',
                'category:id,name',
                'subcategory:id,name',
                'categoriasFilhas:id,name',
            ])
            ->get([
                'sku', 'name', 'external_name', 'brand_id', 'category_id', 'subcategory_id', 'childcategory_id',
            ])
            ->keyBy(fn ($product) => mb_strtolower((string) $product->sku));
        $guideEntriesById = $guideEntries->keyBy(fn (ContactGuideEntry $entry) => (string) $entry->id);
        $suggestionMatcher = app(ContactGuideSuggestionMatcher::class);
        $consultationProducts->each(function (Product $product) use ($guideContacts, $guideEntriesById, $suggestionMatcher) {
            $product->setAttribute('guide_matches', $guideContacts->mapWithKeys(function (array $contact) use ($product, $guideEntriesById, $suggestionMatcher) {
                $entry = $guideEntriesById->get($contact['id']);
                $reason = $entry ? $suggestionMatcher->match($product, $entry) : null;

                return $reason ? [$contact['id'] => $reason] : [];
            })->all());
        });

        $brands = collect();
        $categories = collect();
        $subcategories = collect();
        $childcategories = collect();
        if ($batch->status === ProductAiBatch::STATUS_DRAFT) {
            $brands = Brand::where('status', 1)->orderBy('name')->get(['id', 'name']);
            $categories = app(StoreTaxonomyService::class)->categories(Category::query())
                ->where('status', 1)->orderBy('name')->get(['id', 'name']);
            $subcategories = app(StoreTaxonomyService::class)->subcategories(Subcategory::query())
                ->whereIn('category_id', $categories->pluck('id'))
                ->orderBy('name')
                ->get(['id', 'category_id', 'name']);
            $childcategories = app(StoreTaxonomyService::class)->childCategories(CategoriasFilhas::query())
                ->whereIn('subcategory_id', $subcategories->pluck('id'))
                ->orderBy('name')
                ->get(['id', 'category_id', 'subcategory_id', 'name']);
        }

        return view('admin.products.ai-batches.show', compact(
            'batch',
            'counts',
            'batchReadiness',
            'groupedCount',
            'batchSkus',
            'guideEntries',
            'guideContacts',
            'consultationProducts',
            'brands',
            'categories',
            'subcategories',
            'childcategories',
        ));
    }

    public function rename(Request $request, ProductAiBatch $batch)
    {
        $validated = $request->validate(['name' => ['present', 'nullable', 'string', 'max:120']]);
        $name = trim($validated['name'] ?? '');
        $batch->update(['name' => $name === '' ? null : $name]);

        return response()->json(['name' => $batch->name, 'display_name' => $batch->display_name]);
    }

    public function destroy(ProductAiBatch $batch)
    {
        $name = DB::transaction(function () use ($batch): string {
            $lockedBatch = ProductAiBatch::lockForUpdate()->findOrFail($batch->id);
            $this->ensureBatchHasNoActiveItems($lockedBatch);
            $name = $lockedBatch->display_name;
            $lockedBatch->delete();

            return $name;
        });

        return redirect()->route('admin.products.ai-batches.index')
            ->with('success', "Se eliminó el lote «{$name}».");
    }

    public function bulkDestroy(Request $request)
    {
        $validated = $request->validate([
            'batch_ids' => ['required', 'array', 'min:1', 'max:100'],
            'batch_ids.*' => ['integer', 'distinct', 'exists:product_ai_batches,id'],
        ], [
            'batch_ids.required' => 'Seleccioná al menos un lote para eliminar.',
        ]);

        $ids = collect($validated['batch_ids'])->map(fn ($id) => (int) $id)->unique()->values();
        $deleted = DB::transaction(function () use ($ids) {
            $batches = ProductAiBatch::whereIn('id', $ids)->lockForUpdate()->get();
            $activeBatch = $batches->first(fn (ProductAiBatch $batch) => $batch->items()
                ->whereIn('status', $this->activeItemStatuses())
                ->exists());
            if ($activeBatch) {
                throw ValidationException::withMessages([
                    'batch_ids' => "El lote «{$activeBatch->display_name}» todavía tiene productos en proceso. Esperá a que terminen antes de eliminarlo.",
                ]);
            }
            $batches->each->delete();

            return $batches->count();
        });

        return redirect()->route('admin.products.ai-batches.index')
            ->with('success', $deleted === 1 ? 'Se eliminó 1 lote.' : "Se eliminaron {$deleted} lotes.");
    }

    public function reviewItems(Request $request, ProductAiBatch $batch)
    {
        app(\App\Services\ProductAiSettingsService::class)->ensureAvailable();
        $itemIds = $this->validatedItemIds($request);

        $items = DB::transaction(function () use ($batch, $itemIds) {
            $lockedBatch = ProductAiBatch::lockForUpdate()->findOrFail($batch->id);
            $items = $lockedBatch->items()->with('product:id')->whereIn('id', $itemIds)->lockForUpdate()->get();
            $this->ensureAllRequestedItemsWereFound($items, $itemIds);

            $invalid = $items->first(fn (ProductAiBatchItem $item) => ! $item->product
                || in_array($item->status, [
                    ProductAiBatchItem::STATUS_MISSING,
                    ProductAiBatchItem::STATUS_SKIPPED,
                ], true));
            if ($invalid) {
                throw ValidationException::withMessages([
                    'item_ids' => 'La selección incluye un producto inexistente u omitido que no se puede revisar con IA.',
                ]);
            }

            if ($items->contains(fn (ProductAiBatchItem $item) => in_array($item->status, $this->activeItemStatuses(), true))) {
                throw ValidationException::withMessages([
                    'item_ids' => 'Uno de los productos seleccionados ya está en cola o en proceso.',
                ]);
            }

            $lockedBatch->items()->whereIn('id', $itemIds)->update([
                'status' => ProductAiBatchItem::STATUS_QUEUED,
                'message' => null,
                'started_at' => null,
                'finished_at' => null,
            ]);
            $lockedBatch->update([
                'status' => ProductAiBatch::STATUS_QUEUED,
                'started_at' => now(),
                'completed_at' => null,
            ]);

            return $items;
        });

        foreach ($items as $item) {
            GenerateProductAiPreparation::dispatch((int) $item->id, (int) $item->product_id);
        }

        $count = $items->count();

        return redirect()->route('admin.products.ai-batches.show', $batch)
            ->with('success', $count === 1
                ? 'Se envió 1 producto para una nueva revisión con IA.'
                : "Se enviaron {$count} productos para una nueva revisión con IA.");
    }

    public function destroyItem(ProductAiBatch $batch, ProductAiBatchItem $item)
    {
        $deleted = $this->deleteBatchItems($batch, collect([$item->id]));

        return redirect()->route('admin.products.ai-batches.show', $batch)
            ->with('success', $deleted === 1 ? 'Se eliminó 1 producto del lote.' : 'No se eliminó ningún producto.');
    }

    public function bulkDestroyItems(Request $request, ProductAiBatch $batch)
    {
        $itemIds = $this->validatedItemIds($request);
        $deleted = $this->deleteBatchItems($batch, $itemIds);

        return redirect()->route('admin.products.ai-batches.show', $batch)
            ->with('success', $deleted === 1
                ? 'Se eliminó 1 producto del lote.'
                : "Se eliminaron {$deleted} productos del lote.");
    }

    public function addProducts(Request $request, ProductAiBatch $batch, ProductAiBatchDraftBuilder $draftBuilder)
    {
        $validated = $request->validate([
            'skus' => ['required', 'string', 'max:100000'],
        ]);
        $submittedSkus = collect(preg_split('/[\s,;]+/u', $validated['skus'], -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn ($sku) => trim((string) $sku))
            ->filter()
            ->values();

        $result = DB::transaction(function () use ($batch, $submittedSkus, $draftBuilder) {
            $lockedBatch = ProductAiBatch::lockForUpdate()->findOrFail($batch->id);
            if ($lockedBatch->status !== ProductAiBatch::STATUS_DRAFT) {
                throw ValidationException::withMessages([
                    'batch' => 'Solo se pueden agregar productos mientras el lote esté en borrador.',
                ]);
            }

            $existingSkus = $lockedBatch->items()
                ->get(['source_skus', 'submitted_sku'])
                ->flatMap(fn ($item) => $item->source_skus ?: [$item->submitted_sku])
                ->filter()
                ->values();
            $existingUnique = $existingSkus->unique(fn ($sku) => mb_strtolower((string) $sku))->values();
            $combined = $existingUnique
                ->concat($submittedSkus)
                ->unique(fn ($sku) => mb_strtolower((string) $sku))
                ->values();
            $addedCount = $combined->count() - $existingUnique->count();
            $newDuplicateCount = $existingUnique->count() + $submittedSkus->count() - $combined->count();

            if ($addedCount === 0) {
                return ['added' => 0, 'duplicates' => $submittedSkus->count()];
            }

            $draftBuilder->rebuild(
                $lockedBatch,
                $combined,
                'skus',
                (int) $lockedBatch->duplicate_count + max(0, $newDuplicateCount),
            );

            return ['added' => $addedCount, 'duplicates' => max(0, $newDuplicateCount)];
        });

        $message = $result['added'] === 1
            ? 'Se agregó 1 producto al lote.'
            : "Se agregaron {$result['added']} productos al lote.";
        if ($result['duplicates'] > 0) {
            $message .= " Se omitieron {$result['duplicates']} códigos repetidos.";
        }

        return redirect()->route('admin.products.ai-batches.show', $batch)->with('success', $message);
    }

    public function dispatch(ProductAiBatch $batch)
    {
        app(\App\Services\ProductAiSettingsService::class)->ensureAvailable();
        $itemsToDispatch = DB::transaction(function () use ($batch) {
            $lockedBatch = ProductAiBatch::lockForUpdate()->findOrFail($batch->id);
            if ($lockedBatch->status !== ProductAiBatch::STATUS_DRAFT) {
                throw ValidationException::withMessages(['batch' => 'Este lote ya fue confirmado.']);
            }
            $items = $lockedBatch->items()
                ->where('status', ProductAiBatchItem::STATUS_READY)
                ->get(['id', 'product_id']);
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['batch' => 'No hay productos válidos para procesar.']);
            }
            $lockedBatch->items()->whereIn('id', $items->pluck('id'))->update(['status' => ProductAiBatchItem::STATUS_QUEUED]);
            $lockedBatch->update([
                'status' => ProductAiBatch::STATUS_QUEUED,
                'started_at' => now(),
            ]);

            return $items;
        });

        foreach ($itemsToDispatch as $item) {
            GenerateProductAiPreparation::dispatch((int) $item->id, (int) $item->product_id);
        }

        return redirect()->route('admin.products.ai-batches.show', $batch)
            ->with('success', "Se enviaron {$itemsToDispatch->count()} productos a la cola de IA.");
    }

    public function status(ProductAiBatch $batch)
    {
        $readiness = app(ProductCatalogReadiness::class);
        $batch->load([
            'items.product:id,sku,name,external_name,description,photo,gallery,brand_id,category_id,subcategory_id,childcategory_id,price,stock',
            'items.product.aiPreparation',
        ]);
        $counts = $batch->items->countBy('status');
        $terminal = collect([
            ProductAiBatchItem::STATUS_COMPLETED,
            ProductAiBatchItem::STATUS_NOT_FOUND,
            ProductAiBatchItem::STATUS_FAILED,
        ])->sum(fn ($status) => (int) ($counts[$status] ?? 0));
        $total = (int) $batch->eligible_count;

        return response()->json([
            'status' => $batch->status,
            'counts' => $counts,
            'progress' => $total ? (int) round(($terminal / $total) * 100) : 100,
            'readiness' => $readiness->batch($batch),
            'items' => $batch->items->map(fn ($item) => [
                'id' => $item->id,
                'status' => $item->status,
                'message' => $item->message,
                'sources' => $item->product?->aiPreparation?->sources ?: [],
                'has_image' => $item->product
                    ? Product::hasUsableImage($item->product->photo, $item->product->gallery)
                    : false,
                'readiness' => $readiness->product($item->product),
            ])->values(),
        ]);
    }

    private function validatedItemIds(Request $request): \Illuminate\Support\Collection
    {
        $validated = $request->validate([
            'item_ids' => ['required', 'array', 'min:1', 'max:100'],
            'item_ids.*' => ['integer', 'distinct'],
        ], [
            'item_ids.required' => 'Seleccioná al menos un producto.',
        ]);

        return collect($validated['item_ids'])->map(fn ($id) => (int) $id)->unique()->values();
    }

    private function deleteBatchItems(ProductAiBatch $batch, \Illuminate\Support\Collection $itemIds): int
    {
        return DB::transaction(function () use ($batch, $itemIds): int {
            $lockedBatch = ProductAiBatch::lockForUpdate()->findOrFail($batch->id);
            $items = $lockedBatch->items()->whereIn('id', $itemIds)->lockForUpdate()->get();
            $this->ensureAllRequestedItemsWereFound($items, $itemIds);

            if ($items->contains(fn (ProductAiBatchItem $item) => in_array($item->status, $this->activeItemStatuses(), true))) {
                throw ValidationException::withMessages([
                    'item_ids' => 'No se pueden eliminar productos que están en cola o en proceso.',
                ]);
            }

            $deleted = $lockedBatch->items()->whereIn('id', $itemIds)->delete();
            $this->refreshBatchItemCounts($lockedBatch);

            return $deleted;
        });
    }

    private function ensureAllRequestedItemsWereFound(
        \Illuminate\Support\Collection $items,
        \Illuminate\Support\Collection $itemIds,
    ): void {
        if ($items->count() !== $itemIds->count()) {
            throw ValidationException::withMessages([
                'item_ids' => 'Uno o más productos seleccionados no pertenecen a este lote.',
            ]);
        }
    }

    private function refreshBatchItemCounts(ProductAiBatch $batch): void
    {
        $items = $batch->items()->get(['status', 'submitted_sku', 'source_skus']);
        $inputCount = $items
            ->flatMap(fn (ProductAiBatchItem $item) => $item->source_skus ?: [$item->submitted_sku])
            ->filter()
            ->unique(fn ($sku) => mb_strtolower((string) $sku))
            ->count();
        $eligibleCount = $items->reject(fn (ProductAiBatchItem $item) => in_array($item->status, [
            ProductAiBatchItem::STATUS_MISSING,
            ProductAiBatchItem::STATUS_SKIPPED,
        ], true))->count();

        $batch->update([
            'input_count' => $inputCount,
            'eligible_count' => $eligibleCount,
        ]);
    }

    private function ensureBatchHasNoActiveItems(ProductAiBatch $batch): void
    {
        if ($batch->items()->whereIn('status', $this->activeItemStatuses())->exists()) {
            throw ValidationException::withMessages([
                'batch' => 'Este lote todavía tiene productos en cola o en proceso. Esperá a que terminen antes de eliminarlo.',
            ]);
        }
    }

    private function activeItemStatuses(): array
    {
        return [ProductAiBatchItem::STATUS_QUEUED, ProductAiBatchItem::STATUS_PROCESSING];
    }

    private function validateTaxonomyFilters(array $filters): void
    {
        $categoryId = $filters['category_id'] ?? null;
        $subcategoryId = $filters['subcategory_id'] ?? null;
        $childcategoryId = $filters['childcategory_id'] ?? null;

        if ($subcategoryId && ! $categoryId) {
            throw ValidationException::withMessages([
                'subcategory_id' => 'Elegí primero una categoría.',
            ]);
        }

        if ($subcategoryId && ! app(StoreTaxonomyService::class)
            ->subcategories(Subcategory::query())
            ->whereKey($subcategoryId)
            ->where('category_id', $categoryId)
            ->exists()) {
            throw ValidationException::withMessages([
                'subcategory_id' => 'La subcategoría no pertenece a la categoría seleccionada.',
            ]);
        }

        if ($childcategoryId && ! $subcategoryId) {
            throw ValidationException::withMessages([
                'childcategory_id' => 'Elegí primero una subcategoría.',
            ]);
        }

        if ($childcategoryId && ! app(StoreTaxonomyService::class)
            ->childCategories(CategoriasFilhas::query())
            ->whereKey($childcategoryId)
            ->where('subcategory_id', $subcategoryId)
            ->exists()) {
            throw ValidationException::withMessages([
                'childcategory_id' => 'La categoría hija no pertenece a la subcategoría seleccionada.',
            ]);
        }
    }

    private function normalizeCellValue($value): string
    {
        if (is_float($value) && floor($value) === $value) {
            return (string) (int) $value;
        }

        return trim((string) $value);
    }
}
