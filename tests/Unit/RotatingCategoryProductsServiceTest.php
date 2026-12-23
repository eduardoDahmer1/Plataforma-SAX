<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Services\RotatingCategoryProductsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

class RotatingCategoryProductsServiceTest extends TestCase
{
    public function test_rotation_is_stable_inside_each_three_day_window(): void
    {
        $start = CarbonImmutable::parse('2020-01-01 08:00:00', 'America/Asuncion');
        $slot = RotatingCategoryProductsService::rotationSlot($start, 3);

        $this->assertSame($slot, RotatingCategoryProductsService::rotationSlot($start->addDays(2), 3));
        $this->assertSame($slot + 1, RotatingCategoryProductsService::rotationSlot($start->addDays(3), 3));
    }

    public function test_selection_is_stable_limited_and_changes_in_the_next_slot(): void
    {
        $products = new Collection();

        foreach (range(1, 20) as $id) {
            $product = new Product();
            $product->setAttribute('id', $id);
            $products->push($product);
        }

        $first = RotatingCategoryProductsService::selectForSlot($products, 100, 8)->pluck('id')->all();
        $repeat = RotatingCategoryProductsService::selectForSlot($products, 100, 8)->pluck('id')->all();
        $next = RotatingCategoryProductsService::selectForSlot($products, 101, 8)->pluck('id')->all();

        $this->assertSame($first, $repeat);
        $this->assertCount(8, $first);
        $this->assertCount(8, array_unique($first));
        $this->assertNotSame($first, $next);
    }
}
