<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class BrandCarousel
{
    private const NAMES = [
        'American Tourister', 'Armani Casa', 'Armani Exchange', 'Baccarat', 'Balmain',
        'Boggi', 'Bottega Veneta', 'Bvlgari', 'Cartier', 'Celine', 'Christofle',
        'D.v Collection', 'Diesel', 'Emporio Armani', 'Emporio Armani 7', 'Gianvito Rossi',
        'Golden Goose', 'Hugo', 'Hugo Boss', 'Jw Pei', 'Karl Lagerfeld', 'Kenzo', 'Lalique',
        'Le Creuset', 'Loewe', 'Michael Kors', 'Miu Miu', 'Palm Angels', 'Paul & Shark',
        'Persol', 'Pronovias', 'Ralph Lauren', 'Ray Ban', 'Saint Laurent', 'Salvatore Ferragamo',
        'Samsonite', 'Tom Ford', 'Valentino', 'Veja', 'Versace', 'Vilebrequin',
        'Yves Saint Laurent', 'Zegna',
    ];

    public static function select(Collection $brands, bool $home = false): Collection
    {
        $allowed = array_flip(array_map([Str::class, 'slug'], self::NAMES));
        $selected = [];
        foreach ($brands as $brand) {
            $key = Str::slug($brand->name);
            if (!isset($allowed[$key]) || isset($selected[$key]->image)) {
                continue;
            }

            $image = $home ? self::image($brand->home_carousel_image) : null;
            $image ??= self::image($brand->image);
            if ($home && !$image) {
                continue;
            }

            $selected[$key] = clone $brand;
            $selected[$key]->image = $image;
            if ($home) {
                $selected[$key]->home_carousel_image = $image;
            }
        }

        return collect(array_values($selected));
    }

    private static function image(?string $value): ?string
    {
        $path = trim((string) $value);
        if (preg_match('#^https?://#i', $path)) {
            return filter_var($path, FILTER_VALIDATE_URL) ? $path : null;
        }

        $path = preg_replace('#^storage/#i', '', ltrim($path, '/'));
        if (!$path || in_array('..', explode('/', $path), true)) {
            return null;
        }

        return is_file(public_path('storage/'.$path)) ? $path : null;
    }
}
