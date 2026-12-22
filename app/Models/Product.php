<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use App\Services\VisibleCatalogProductsService;

class Product extends Model
{
    public const MINIMUM_VISIBLE_PRICE = 3.0;

    /** O perfil Ótica filtra o storefront sem esconder o catálogo no painel. */

    protected $table = 'products';

    protected $fillable = [
        'sku',
        'product_type',
        'affiliate_link',
        'user_id',
        'category_id',
        'subcategory_id',
        'childcategory_id',
        'attributes',
        'slug',
        'photo',
        'thumbnail',
        'file',
        'size',
        'size_qty',
        'size_price',
        'color',
        'previous_price',
        'views',
        'status',
        'is_outlet',
        'status_before_outlet',
        'outlet_at',
        'outlet_by',
        'views',
        'colors',
        'product_condition',
        'is_meta',
        'youtube',
        'type',
        'license',
        'license_qty',
        'link',
        'platform',
        'region',
        'licence_type',
        'measure',
        'featured',
        'best',
        'top',
        'hot',
        'latest',
        'big',
        'trending',
        'sale',
        'is_discount',
        'discount_date',
        'whole_sell_qty',
        'whole_sell_discount',
        'is_catalog',
        'catalog_id',
        'ref_code',
        'ref_code_int',
        'free_shipping',
        'max_quantity',
        'weight',
        'width',
        'height',
        'length',
        'gallery',
        'external_name',
        'ftp_hash',
        'color_qty',
        'color_price',
        'being_sold',
        'vendor_min_price',
        'vendor_max_price',
        'color_gallery',
        'material',
        'material_gallery',
        'material_qty',
        'material_price',
        'show_price',
        'show_in_navbar',
        'product_size',
        'product_role',
        'synced',
        'promotion_price',
        'updated_by',
        'admin_edited_at',
        'name',
        'description',
        'price',
        'color',
        'size',
        'stock',
        'stores',
        'brand_id',
        'parent_id',
        'color_parent_id',
        'shipping_weight_kg',
        'shipping_length_cm',
        'shipping_width_cm',
        'shipping_height_cm',
        'shipping_hs_code',
        'shipping_country_of_origin',
        'shipping_customs_description',
        'shipping_is_dangerous_goods',
        'shipping_profile',
        'shipping_reviewed_at',
        'shipping_reviewed_by',
    ];

    // Casts para JSON/array
    protected $casts = [
        'gallery' => 'array',
        'colors' => 'array',
        'price' => 'float',
        'rating_average' => 'float',
        'rating_count' => 'integer',
        'stores' => 'array',
        'stock' => 'integer',
        'admin_edited_at' => 'datetime',
        'is_outlet' => 'boolean',
        'status_before_outlet' => 'boolean',
        'outlet_at' => 'datetime',
        'shipping_weight_kg' => 'float',
        'shipping_length_cm' => 'float',
        'shipping_width_cm' => 'float',
        'shipping_height_cm' => 'float',
        'shipping_is_dangerous_goods' => 'boolean',
        'shipping_reviewed_at' => 'datetime',
    ];

    protected static ?bool $hasColorParentColumn = null;
    protected static ?bool $hasColorColumn = null;
    protected static ?bool $hasColorsColumn = null;
    protected static array $familyColorCache = [];
    protected static ?array $cardColorVariantMap = null;

    public static function supportsMultipleColors(): bool
    {
        return self::$hasColorsColumn ??= Schema::hasColumn((new static)->getTable(), 'colors');
    }

    /** Todas as cores que compõem o item; `color` segue como cor principal legada. */
    public function getProductColorsAttribute(): array
    {
        $colors = $this->colors;
        if (!is_array($colors)) {
            $colors = json_decode((string) $this->getRawOriginal('colors'), true);
        }

        return collect(is_array($colors) ? $colors : [])
            ->prepend($this->color)
            ->map(function ($color) {
                $color = strtoupper(trim((string) $color));
                if ($color !== '' && !str_starts_with($color, '#')) $color = '#' . $color;
                return preg_match('/^#[0-9A-F]{6}$/', $color) ? $color : null;
            })
            ->filter()->unique()->values()->all();
    }

    public function getColorSwatchStyleAttribute(): string
    {
        $colors = $this->product_colors;
        if (count($colors) < 2) {
            return 'background-color: ' . ($colors[0] ?? '#9E9E9E') . ';';
        }

        $step = 100 / count($colors);
        $stops = [];
        foreach ($colors as $index => $color) {
            $stops[] = $color . ' ' . round($index * $step, 3) . '%';
            $stops[] = $color . ' ' . round(($index + 1) * $step, 3) . '%';
        }
        return 'background: linear-gradient(90deg, ' . implode(', ', $stops) . ');';
    }

    public function aiPreparation()
    {
        return $this->hasOne(ProductAiPreparation::class);
    }

    public function aiBatchItems()
    {
        return $this->hasMany(ProductAiBatchItem::class);
    }

    public function catalogAttributeValues()
    {
        return $this->hasMany(ProductAttributeValue::class);
    }

    public function productAiDisplayStatus(): string
    {
        $status = $this->aiPreparation?->status;

        if ($status === ProductAiPreparation::STATUS_COMPLETED) {
            return static::hasUsableImage($this->photo, $this->gallery)
                ? 'prepared'
                : 'missing_photo';
        }

        if (in_array($status, [ProductAiPreparation::STATUS_NOT_FOUND, ProductAiPreparation::STATUS_FAILED], true)) {
            return 'review';
        }

        return 'pending';
    }

    protected static function booted(): void
    {
        static::addGlobalScope('minimum_visible_price', function (Builder $builder) {
            $builder->where(
                $builder->getModel()->qualifyColumn('price'),
                '>=',
                self::MINIMUM_VISIBLE_PRICE
            );
        });

        // Na loja Ótica, exibe somente produtos ligados ao universo óptico.
        // O catálogo administrativo e os demais perfis permanecem completos.
        static::addGlobalScope('store_profile', function (Builder $query): void {
            if (app()->runningInConsole() || request()->is('admin') || request()->is('admin/*')) {
                return;
            }

            try {
                if (!app(\App\Services\StoreControlService::class)->isOtica()) {
                    return;
                }
            } catch (\Throwable) {
                return;
            }

            app(\App\Services\StoreTaxonomyService::class)
                ->applyOpticalProductConstraint($query);
        });

        static::saved(function (Product $product) {
            Cache::forget('storefront_product_card_color_variants_visible_catalog_v3');
            self::$cardColorVariantMap = null;

            if (app()->runningInConsole()
                || ! config('catalog-sync.enabled')
                || ! request()->is('admin/*')) {
                return;
            }

            // A cópia da família completa pode envolver dezenas de queries e
            // arquivos. Registre apenas a pendência na requisição web; o
            // scheduler a consolida e processa fora do PHP-FPM.
            try {
                app(\App\Services\OpticalProductSyncQueueService::class)
                    ->enqueue((int) $product->getKey());
            } catch (\Throwable $exception) {
                // Uma migração ainda não aplicada ou uma falha momentânea não
                // pode impedir o editor de salvar o produto.
                report($exception);
            }
        });

        static::deleted(function () {
            Cache::forget('storefront_product_card_color_variants_visible_catalog_v3');
            self::$cardColorVariantMap = null;
        });
    }

    // URL da foto do produto
    public function getPhotoUrlAttribute()
    {
        if ($this->photo && Storage::disk('public')->exists($this->photo)) {
            return Storage::url($this->photo);
        }
        return asset('storage/uploads/noimage.webp');
    }

    public function getCardHoverPhotoUrlAttribute(): ?string
    {
        $gallery = is_array($this->gallery) ? $this->gallery : json_decode((string) $this->gallery, true);

        if (!is_array($gallery)) {
            return null;
        }

        foreach ($gallery as $image) {
            $image = trim((string) $image);
            if ($image === '' || $image === trim((string) $this->photo)) {
                continue;
            }

            if (filter_var($image, FILTER_VALIDATE_URL)) {
                return $image;
            }

            if (Storage::disk('public')->exists($image)) {
                return Storage::url($image);
            }
        }

        return null;
    }

    // Produto tem ao menos uma imagem válida (foto principal ou galeria) já existente no disco
    public static function hasUsableImage($photo, $gallery): bool
    {
        if ($photo && Storage::disk('public')->exists($photo)) {
            return true;
        }

        $gallery = is_string($gallery) ? json_decode($gallery, true) : $gallery;
        if (is_array($gallery)) {
            foreach ($gallery as $image) {
                if ($image && Storage::disk('public')->exists($image)) {
                    return true;
                }
            }
        }

        return false;
    }

    // Regras mínimas para o produto poder ficar ativo na loja
    public function meetsActiveRequirements(): bool
    {
        return !$this->is_outlet
            && static::hasUsableImage($this->photo, $this->gallery)
            && (float) $this->price >= self::MINIMUM_VISIBLE_PRICE
            && (int) $this->stock > 0
            && trim((string) $this->description) !== '';
    }

    public function scopeSellable(Builder $query): Builder
    {
        return $query
            ->inActiveCategory()
            ->where($query->getModel()->qualifyColumn('is_outlet'), false)
            ->where($query->getModel()->qualifyColumn('status'), 1)
            ->where($query->getModel()->qualifyColumn('stock'), '>', 0);
    }

    public function scopeInActiveCategory(Builder $query): Builder
    {
        return $query->whereHas('category', function (Builder $categoryQuery) {
            $categoryQuery->where('status', 1);
        });
    }

    public function isSellable(): bool
    {
        return !$this->is_outlet
            && (int) $this->status === 1
            && (int) $this->stock > 0
            && $this->category()->where('status', 1)->exists();
    }

    public static function normalizeCatalogText(?string $value): string
    {
        $value = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = str_replace(['\\#', '\\*'], ['#', '*'], $value);

        return trim(preg_replace('/[\s\p{Z}]+/u', ' ', $value) ?? $value);
    }

    public static function referenceParts(?string $value): array
    {
        // Markers delimit whole fields, including compound colors such as
        // "#9M *KARUN NERO". Neither field belongs to the model reference.
        $parts = preg_split('/([#*])/u', self::normalizeCatalogText($value), -1, PREG_SPLIT_DELIM_CAPTURE);
        $reference = trim($parts[0] ?? '');
        $size = null;
        $color = null;
        for ($i = 1; $i + 1 < count($parts); $i += 2) {
            $field = trim($parts[$i + 1]);
            if ($parts[$i] === '#' && $size === null) {
                $size = $field ?: null;
            } elseif ($parts[$i] === '*' && $color === null) {
                $color = $field ?: null;
            }
        }

        return [
            'reference' => $reference,
            'reference_key' => self::normalizeReferenceValue($reference),
            'size' => $size,
            'color' => $color,
            'color_key' => self::normalizeColorToken($color),
        ];
    }

    public function inferredSize(): ?string
    {
        return filled($this->size)
            ? self::normalizeCatalogText($this->size)
            : self::referenceParts($this->referenceSource())['size'];
    }

    public function referenceKey(): string
    {
        return self::referenceParts($this->referenceSource())['reference_key'];
    }

    public function referenceLabel(): string
    {
        return self::referenceParts($this->referenceSource())['reference'];
    }

    public function relationshipReferenceKey(): string
    {
        $referenceKey = $this->referenceKey();
        $tokens = preg_split('/\s+/', $referenceKey, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach (array_reverse($tokens) as $token) {
            $hasLettersAndNumbers = preg_match('/[A-Z]/', $token) && preg_match('/\d/', $token);
            $isLongNumericReference = ctype_digit($token) && strlen($token) >= 5;

            // Short mixed tokens such as "1DR" are collection names reused by
            // unrelated products (wallets, handbags and belts). Keep the full
            // product reference in that case so relationship suggestions do not
            // collapse different product types into the same family.
            if (($hasLettersAndNumbers && strlen($token) >= 4) || $isLongNumericReference) {
                return $token;
            }
        }

        return $referenceKey;
    }

    public function relationshipSearchTerm(): string
    {
        return $this->relationshipReferenceKey() ?: $this->referenceLabel();
    }

    /**
     * Build the product identity used by external catalog searches.
     *
     * Integrator names normally end with #size and *color. Every remaining
     * token containing a number is treated as a manufacturer reference
     * candidate because the integration does not provide a dedicated MPN.
     */
    public function manufacturerSearchIdentity(): array
    {
        $source = $this->referenceSource();
        $identity = trim((string) ((preg_split('/[#*]/u', $source, 2) ?: [$source])[0] ?? ''));
        $normalizedIdentity = strtoupper(Str::ascii($identity));

        preg_match_all(
            '/(?<![A-Z0-9])(?=[A-Z0-9._\/-]*\d)[A-Z0-9]+(?:[._\/-][A-Z0-9]+)*(?![A-Z0-9])/u',
            $normalizedIdentity,
            $matches,
        );

        $references = collect($matches[0] ?? [])
            ->map(fn ($reference) => trim((string) $reference, '._-/'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'name' => $identity,
            'reference_candidates' => $references,
        ];
    }

    public function inferredColorKey(): string
    {
        $inferred = self::referenceParts($this->referenceSource())['color_key'];

        return $inferred !== '' ? $inferred : self::normalizeColorToken($this->color);
    }

    public function inferredColorCode(): string
    {
        return trim((string) self::referenceParts($this->referenceSource())['color']);
    }

    public function relationshipColorKey(): string
    {
        // O codigo que vem no nome do integrador (ex.: "*698") identifica a
        // familia comercial da cor e precisa ser a chave principal da relacao.
        // O hexadecimal e apenas a representacao visual: pode estar ausente ou
        // variar ligeiramente entre tamanhos do mesmo produto.
        $sourceColorKey = self::referenceParts($this->referenceSource())['color_key'];

        return $sourceColorKey !== ''
            ? $sourceColorKey
            : self::normalizeColorToken($this->color);
    }

    private function referenceSource(): string
    {
        $candidates = collect([$this->external_name, $this->name])
            ->filter(fn ($value) => filled($value))
            ->map(fn ($value) => self::normalizeCatalogText($value));

        return (string) $candidates
            ->sortByDesc(function (string $value) {
                $score = strlen($value);
                $score += str_contains($value, '*') ? 1000 : 0;
                $score += str_contains($value, '#') ? 500 : 0;
                $score += preg_match('/\b(?=[A-Z0-9-]*[A-Z])(?=[A-Z0-9-]*\d)[A-Z0-9-]{4,}\b/i', $value) ? 250 : 0;

                return $score;
            })
            ->first();
    }

    private static function normalizeReferenceValue(?string $value): string
    {
        return preg_replace('/[^A-Z0-9]+/', ' ', strtoupper(Str::ascii(trim((string) $value)))) ?: '';
    }

    private static function normalizeColorToken(?string $value): string
    {
        $token = preg_replace('/[^A-Z0-9]+/', '', strtoupper(Str::ascii(trim((string) $value)))) ?: '';

        return [
            'WHI' => 'WHITE', 'WHT' => 'WHITE', 'WHITE' => 'WHITE', 'BCO' => 'WHITE', 'BRANCO' => 'WHITE', 'BLANCO' => 'WHITE',
            'BLK' => 'BLACK', 'BLA' => 'BLACK', 'BLACK' => 'BLACK', 'PTO' => 'BLACK', 'PRETO' => 'BLACK', 'NEGRO' => 'BLACK',
            'BLU' => 'BLUE', 'BLUE' => 'BLUE', 'AZUL' => 'BLUE',
            'RED' => 'RED', 'VERMELHO' => 'RED', 'ROJO' => 'RED',
            'GRN' => 'GREEN', 'GREEN' => 'GREEN', 'VERDE' => 'GREEN',
            'YEL' => 'YELLOW', 'YELLOW' => 'YELLOW', 'AMARELO' => 'YELLOW', 'AMARILLO' => 'YELLOW',
            'GRY' => 'GREY', 'GRAY' => 'GREY', 'GREY' => 'GREY', 'CINZA' => 'GREY', 'GRIS' => 'GREY',
            'PNK' => 'PINK', 'PINK' => 'PINK', 'ROSA' => 'PINK',
            'BRN' => 'BROWN', 'BROWN' => 'BROWN', 'MARROM' => 'BROWN', 'MARRON' => 'BROWN',
            'BEI' => 'BEIGE', 'BEIGE' => 'BEIGE',
        ][$token] ?? $token;
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function translations()
    {
        return $this->hasMany(ProductTranslation::class, 'product_id', 'id');
    }

    public function storefrontName(?string $locale = null): string
    {
        $locale = translation_locale($locale);
        $commercialName = filled($this->name) ? $this->name : ($this->external_name ?? '');
        if ($locale === 'pt-br') {
            return (string) $commercialName;
        }

        $translation = $this->relationLoaded('translations')
            ? $this->translations->firstWhere('locale', $locale)
            : null;
        // Cached products can have translations loaded for a different locale.
        $translation ??= $this->translations()->where('locale', $locale)->first();
        $translatedName = trim((string) ($translation?->name ?? ''));
        if ($translatedName === '') {
            return (string) $commercialName;
        }

        // Spanish is authoritative even when it matches the supplier's name.
        // Preserve the existing safeguard for legacy supplier copies in English.
        $externalName = trim((string) ($this->external_name ?? ''));
        $isLegacyExternalName = $locale !== 'es'
            && $externalName !== ''
            && mb_strtolower($translatedName) === mb_strtolower($externalName)
            && mb_strtolower(trim((string) $commercialName)) !== mb_strtolower($externalName);

        return $isLegacyExternalName ? (string) $commercialName : $translatedName;
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function subcategory()
    {
        return $this->belongsTo(Subcategory::class);
    }

    public function categoriasFilhas()
    {
        return $this->belongsTo(CategoriasFilhas::class, 'childcategory_id');
    }

    public function additionalCategories()
    {
        return $this->hasMany(ProductCategoryAssignment::class);
    }

    // Ancla vertical de talla: `parent_id` apunta al producto base visible.
    public function parent()
    {
        return $this->belongsTo(Product::class, 'parent_id');
    }

    // Variantes verticales de talla.
    public function children()
    {
        return $this->hasMany(Product::class, 'parent_id');
    }

    // Avaliações públicas vinculadas ao produto-pai exibido.
    public function reviews()
    {
        return $this->hasMany(ProductReview::class);
    }

    public function approvedReviews()
    {
        return $this->reviews()->approved();
    }

    public function reviewAnchorId(): int
    {
        if ($this->product_role !== 'F' || blank($this->parent_id)) {
            return (int) $this->getKey();
        }

        if (str_contains((string) $this->parent_id, ',')) {
            return (int) (collect(explode(',', (string) $this->parent_id))
                ->map(fn ($id) => (int) trim($id))
                ->first(fn ($id) => $id > 0) ?: $this->getKey());
        }

        return (int) $this->parent_id;
    }

    // Relação com cupons aplicáveis a este produto.
    public function cupons()
    {
        return $this->hasMany(Cupon::class, 'produto_id');
    }

    // Alias de variantes de talla.
    public function filhos()
    {
        return $this->hasMany(Product::class, 'parent_id', 'id');
    }

    // Alias del ancla de talla.
    public function pai()
    {
        return $this->belongsTo(Product::class, 'parent_id', 'id');
    }

    // Miembros de la familia de color. `color_parent_id` apunta al ancla de la familia.
    public function coresRelacionadas()
    {
        return $this->hasMany(Product::class, 'color_parent_id', 'id');
    }

    // Favoritado por usuários
    public function favoredByUsers()
    {
        return $this->belongsToMany(User::class, 'user_product_preferences')->withTimestamps();
    }

    public function editor()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function outletOperator()
    {
        return $this->belongsTo(User::class, 'outlet_by');
    }

    public function outletEvents()
    {
        return $this->hasMany(ProductOutletEvent::class);
    }

    public function getResolvedCardColorsAttribute(): array
    {
        $colors = [];

        $pushColor = function ($value) use (&$colors) {
            $hex = strtoupper(trim((string) $value));
            if ($hex === '') {
                return;
            }

            if (!str_starts_with($hex, '#')) {
                $hex = '#' . $hex;
            }

            if (preg_match('/^#[0-9A-F]{6}$/', $hex)) {
                $colors[$hex] = $hex;
            }
        };

        $rawColors = $this->colors ?? null;
        if (is_string($rawColors)) {
            $decoded = json_decode($rawColors, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $rawColors = $decoded;
            } else {
                $rawColors = array_filter(array_map('trim', explode(',', $rawColors)));
            }
        }

        if (is_array($rawColors)) {
            foreach ($rawColors as $value) {
                $pushColor($value);
            }
        }

        $pushColor($this->color ?? null);

        if (self::$hasColorParentColumn === null) {
            $table = $this->getTable();
            self::$hasColorParentColumn = Schema::hasColumn($table, 'color_parent_id');
            self::$hasColorColumn = Schema::hasColumn($table, 'color');
        }

        if (!self::$hasColorParentColumn || !self::$hasColorColumn) {
            return array_values($colors);
        }

        $familyId = (int) ($this->color_parent_id ?: $this->id);
        if ($familyId <= 0) {
            return array_values($colors);
        }

        if (!isset(self::$familyColorCache[$familyId])) {
            $family = self::query()
                ->select(['id', 'color', 'color_parent_id'])
                ->where('status', 1)
                ->where('product_role', 'P')
                ->where(function ($q) use ($familyId) {
                    $q->where('id', $familyId)
                        ->orWhere('color_parent_id', $familyId);
                })
                ->get();

            $familyColors = [];
            foreach ($family as $variant) {
                $hex = strtoupper(trim((string) $variant->color));
                if ($hex === '') {
                    continue;
                }
                if (!str_starts_with($hex, '#')) {
                    $hex = '#' . $hex;
                }
                if (preg_match('/^#[0-9A-F]{6}$/', $hex)) {
                    $familyColors[$hex] = $hex;
                }
            }

            self::$familyColorCache[$familyId] = array_values($familyColors);
        }

        foreach (self::$familyColorCache[$familyId] as $hex) {
            $colors[$hex] = $hex;
        }

        return array_values($colors);
    }

    public function getResolvedCardColorVariantsAttribute(): array
    {
        if (self::$hasColorParentColumn === null) {
            $table = $this->getTable();
            self::$hasColorParentColumn = Schema::hasColumn($table, 'color_parent_id');
            self::$hasColorColumn = Schema::hasColumn($table, 'color');
        }

        $ownColor = strtoupper(trim((string) $this->color));
        if ($ownColor !== '' && !str_starts_with($ownColor, '#')) {
            $ownColor = '#' . $ownColor;
        }

        if (!self::$hasColorParentColumn || !self::$hasColorColumn) {
            return preg_match('/^#[0-9A-F]{6}$/', $ownColor)
                ? [['id' => (int) $this->id, 'slug' => $this->slug, 'color' => $ownColor]]
                : [];
        }

        $familyId = (int) ($this->color_parent_id ?: $this->id);
        if ($familyId <= 0) {
            return [];
        }

        if (self::$cardColorVariantMap === null) {
            self::$cardColorVariantMap = Cache::remember(
                'storefront_product_card_color_variants_visible_catalog_v3',
                now()->addMinutes(10),
                function () {
                    $map = [];
                    $columns = ['id', 'slug', 'color', 'color_parent_id'];
                    if (self::supportsMultipleColors()) $columns[] = 'colors';

                    $variants = VisibleCatalogProductsService::builder()
                        ->select($columns)
                        ->orderBy('id')
                        ->get();

                    foreach ($variants as $variant) {
                        $color = strtoupper(trim((string) $variant->color));
                        if ($color !== '' && !str_starts_with($color, '#')) {
                            $color = '#' . $color;
                        }

                        if (!preg_match('/^#[0-9A-F]{6}$/', $color)) {
                            continue;
                        }

                        $variantFamilyId = (int) ($variant->color_parent_id ?: $variant->id);
                        $compositionKey = implode(',', $variant->product_colors);
                        $map[$variantFamilyId][$compositionKey] ??= [
                            'id' => (int) $variant->id,
                            'slug' => $variant->slug,
                            'color' => $color,
                            'colors' => $variant->product_colors,
                            'swatch_style' => $variant->color_swatch_style,
                        ];
                    }

                    return array_map('array_values', $map);
                }
            );
        }

        return self::$cardColorVariantMap[$familyId] ?? [];
    }

    public $timestamps = true;
}
