<nav class="sax-mobile-category-nav" aria-label="{{ __('messages.categorias') }}">
    <a href="{{ route('home') }}" class="{{ request()->routeIs('home') ? 'active' : '' }}">
        <i class="fa-solid fa-house" aria-hidden="true"></i>
        <span>{{ __('messages.inicio') }}</span>
    </a>
    @foreach ($visibleMainCategories as $cat)
        <a href="{{ route('categories.show', $cat->slug ?? $cat->id) }}">
            <span>{{ $labelMap[$cat->slug] ?? $cat->name }}</span>
        </a>
    @endforeach
</nav>
