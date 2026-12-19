<?php

namespace Tests\Unit;

use App\Services\BrandCarousel;
use Tests\TestCase;

class BrandCarouselTest extends TestCase
{
    public function test_only_selected_names_appear_once_and_valid_logo_wins(): void
    {
        $brands = collect([
            (object) ['name' => 'Hugo Boss', 'image' => ' '],
            (object) ['name' => 'Other', 'image' => 'https://example.org/other.png'],
            (object) ['name' => 'HUGO BOSS', 'image' => 'https://example.org/logo.png'],
            (object) ['name' => 'Hugo Boss', 'image' => null],
            (object) ['name' => 'Ray-Ban', 'image' => '/storage/brands/missing-file.png'],
            (object) ['name' => 'Hugo', 'image' => '/storage/'],
        ]);

        $results = BrandCarousel::select($brands);

        $this->assertSame(['HUGO BOSS', 'Ray-Ban', 'Hugo'], $results->pluck('name')->all());
        $this->assertSame(['https://example.org/logo.png', null, null], $results->pluck('image')->all());
    }

    public function test_shop_uses_dedicated_images_then_logos_and_skips_missing_images(): void
    {
        $brands = collect([
            (object) ['name' => 'Céline', 'image' => null, 'home_carousel_image' => 'https://example.org/photo.png'],
            (object) ['name' => 'Armani Casa', 'image' => 'https://example.org/logo.png', 'home_carousel_image' => '/storage/missing.png'],
            (object) ['name' => 'Miu Miu', 'image' => '', 'home_carousel_image' => null],
        ]);

        $this->assertSame(['https://example.org/photo.png', 'https://example.org/logo.png'],
            BrandCarousel::select($brands, true)->pluck('home_carousel_image')->all());
    }
}
