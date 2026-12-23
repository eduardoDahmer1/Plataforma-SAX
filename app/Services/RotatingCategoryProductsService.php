<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class RotatingCategoryProductsService
{
    public const DEFAULT_ROTATION_DAYS = 3;

    /**
     * Return a stable random-looking selection that changes every few days.
     */
    public function forCategory(
        Category $category,
        int $limit = 8,
        int $rotationDays = self::DEFAULT_ROTATION_DAYS,
    ): Collection {
        $rotationDays = max(1, $rotationDays);
        $slot = self::rotationSlot(now(), $rotationDays);
        $storeProfile = app(StoreControlService::class)->storeProfile();
        $cacheKey = "rotating_category_products_v1_{$storeProfile}_{$category->id}_{$limit}_{$rotationDays}_{$slot}";

        return Cache::remember($cacheKey, now()->addDays($rotationDays + 1), function () use ($category, $limit, $slot) {
            $products = VisibleCatalogProductsService::builder()
                ->with(['brand', 'category', 'translations'])
                ->where(function ($query) use ($category): void {
                    $query->where('products.category_id', $category->id)
                        ->orWhereHas('additionalCategories', fn ($assignmentQuery) => $assignmentQuery
                            ->where('category_id', $category->id));
                })
                ->orderBy('products.id')
                ->get();

            return self::selectForSlot($products, $slot, $limit);
        });
    }

    public static function rotationSlot(
        CarbonInterface $date,
        int $rotationDays = self::DEFAULT_ROTATION_DAYS,
    ): int {
        $rotationDays = max(1, $rotationDays);
        $epoch = CarbonImmutable::create(2020, 1, 1, 0, 0, 0, $date->getTimezone());
        $elapsedDays = (int) floor($epoch->diffInDays($date->toImmutable()->startOfDay(), true));

        return intdiv($elapsedDays, $rotationDays);
    }

    public static function selectForSlot(Collection $products, int $slot, int $limit): Collection
    {
        return $products
            ->filter(fn ($product) => $product instanceof Product && $product->getKey() !== null)
            ->sortBy(fn (Product $product) => hash('sha256', $slot.'|'.$product->getKey()))
            ->take(max(0, $limit))
            ->values();
    }
}
