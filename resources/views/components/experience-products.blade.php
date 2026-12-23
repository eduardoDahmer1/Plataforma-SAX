@props([
    'products',
    'sectionLabel' => null,
    'sectionTitle' => null,
    'ctaUrl' => null,
    'ctaLabel' => null,
    'theme' => 'bridal',
])

@php
    $products = collect($products)->values();
    $productCount = $products->count();
    $countClass = $productCount >= 5 ? 'many' : (string) max(1, $productCount);
    $titleId = 'experience-products-'.$theme.'-title';
@endphp

@if($products->isNotEmpty())
    <section class="experience-products experience-products--{{ $theme }}"
             aria-labelledby="{{ $titleId }}"
             data-product-count="{{ $productCount }}">
        <div class="experience-products__container">
            @if(filled($sectionLabel) || filled($sectionTitle))
                <header class="experience-products__heading">
                    @if(filled($sectionLabel))
                        <span class="experience-products__eyebrow">{{ $sectionLabel }}</span>
                    @endif
                    @if(filled($sectionTitle))
                        <h2 id="{{ $titleId }}" class="experience-products__title">{{ $sectionTitle }}</h2>
                    @endif
                </header>
            @endif

            <div class="experience-products__grid experience-products__grid--{{ $countClass }}">
                @foreach($products as $product)
                    <x-product-card :item="$product" gridClass="experience-products__item" />
                @endforeach
            </div>

            @if(filled($ctaUrl) && filled($ctaLabel))
                <div class="experience-products__action">
                    <a href="{{ $ctaUrl }}" class="experience-products__link">
                        <span>{{ $ctaLabel }}</span>
                        <i class="fa-solid fa-arrow-right-long" aria-hidden="true"></i>
                    </a>
                </div>
            @endif
        </div>
    </section>
@endif
