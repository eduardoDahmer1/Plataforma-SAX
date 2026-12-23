<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Palace;
use App\Services\RotatingCategoryProductsService;
use Illuminate\Support\Facades\Cache;

class PalaceController extends Controller
{
    public function index(RotatingCategoryProductsService $rotatingProducts)
    {
        $palace = Cache::remember('palace_data', 28800, function () {
            return Palace::with('translations')->first() ?? new Palace();
        });

        $beverageCategory = Cache::remember('palace_beverage_category_v1', now()->addHours(6), fn () =>
            Category::query()
                ->where('slug', 'bebidas')
                ->where('status', 1)
                ->first()
        );

        $palaceProducts = $beverageCategory
            ? $rotatingProducts->forCategory($beverageCategory, 8)
            : collect();

        $beveragesUrl = $beverageCategory
            ? route('categories.show', $beverageCategory->slug)
            : route('search', ['search' => 'bebidas']);

        return view('palace.index', compact('palace', 'palaceProducts', 'beveragesUrl'));
    }
}
