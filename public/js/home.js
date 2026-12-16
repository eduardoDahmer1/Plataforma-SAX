document.addEventListener('DOMContentLoaded', function () {
    if (typeof Swiper === 'undefined') return;

    new Swiper('.mySwiper', {
        slidesPerView: 2,
        spaceBetween: 10,
        grabCursor: true,
        navigation: {
            nextEl: '.swiper-button-next',
            prevEl: '.swiper-button-prev',
        },
        breakpoints: {
            768:  { slidesPerView: 3, spaceBetween: 15 },
            1024: { slidesPerView: 4, spaceBetween: 20 },
            1400: { slidesPerView: 5, spaceBetween: 20 },
        },
    });

    document.querySelectorAll('[data-vista-product-carousel]').forEach(section => {
        const slider = section.querySelector('.vista-product-swiper');
        if (!slider) return;

        new Swiper(slider, {
            slidesPerView: 1.45,
            spaceBetween: 8,
            grabCursor: true,
            watchOverflow: true,
            navigation: {
                nextEl: section.querySelector('.vista-product-arrow--next'),
                prevEl: section.querySelector('.vista-product-arrow--prev'),
            },
            breakpoints: {
                576: { slidesPerView: 2.2, spaceBetween: 8 },
                768: { slidesPerView: 3.2, spaceBetween: 10 },
                1024: { slidesPerView: 4.2, spaceBetween: 10 },
                1400: { slidesPerView: 5.2, spaceBetween: 6 },
            },
        });
    });

    new Swiper('.blogSwiper', {
        slidesPerView: 3,
        spaceBetween: 20,
        loop: true,
        grabCursor: true,
        navigation: {
            nextEl: '.swiper-button-next',
            prevEl: '.swiper-button-prev',
        },
        breakpoints: {
            320: { slidesPerView: 1 },
            576: { slidesPerView: 1 },
            768: { slidesPerView: 2 },
            992: { slidesPerView: 3 },
        },
    });

    new Swiper('.productSwiper', {
        slidesPerView: 2,
        spaceBetween: 20,
        navigation: {
            nextEl: '.swiper-button-next',
            prevEl: '.swiper-button-prev',
        },
        breakpoints: {
            768:  { slidesPerView: 3 },
            1024: { slidesPerView: 5 },
        },
    });

    const mainSwiperEl = document.querySelector('.mainSwiper');
    if (mainSwiperEl && mainSwiperEl.querySelectorAll('.swiper-slide').length > 1) {
        const updateMainCounter = function (swiper) {
            const counter = mainSwiperEl.querySelector('[data-slider-current]');
            if (counter) counter.textContent = String(swiper.realIndex + 1).padStart(2, '0');
        };

        new Swiper(mainSwiperEl, {
            loop: true,
            speed: 1100,
            effect: 'fade',
            fadeEffect: { crossFade: true },
            autoplay: {
                delay: 5000,
                disableOnInteraction: false,
            },
            pagination: {
                el: '.swiper-pagination',
                clickable: true,
            },
            navigation: {
                nextEl: '.swiper-nav-click.next',
                prevEl: '.swiper-nav-click.prev',
            },
            keyboard: { enabled: true },
            a11y: { enabled: true },
            on: {
                init: updateMainCounter,
                slideChange: updateMainCounter,
            },
        });
    }

    const editorialSwiperEl = document.querySelector('.editorialBannerSwiper');
    if (editorialSwiperEl) {
        new Swiper(editorialSwiperEl, {
            slidesPerView: 1.08,
            spaceBetween: 12,
            speed: 850,
            grabCursor: true,
            watchOverflow: true,
            navigation: { nextEl: '.editorial-next', prevEl: '.editorial-prev' },
            pagination: { el: '.editorial-pagination', clickable: true },
            breakpoints: {
                576: { slidesPerView: 1.35, spaceBetween: 16 },
                768: { slidesPerView: 1.7, spaceBetween: 18 },
                992: { slidesPerView: 2.15, spaceBetween: 22 },
                1440: { slidesPerView: 2.35, spaceBetween: 24 },
            },
        });
    }

    const categorySwiperEl = document.querySelector('.sax-category-swiper');
    if (categorySwiperEl) {
        const mobileCategories = window.matchMedia('(max-width: 767.98px)');
        let categorySwiper = null;

        const syncCategorySwiper = () => {
            const slideCount = categorySwiperEl.querySelectorAll('.category-item').length;

            if (mobileCategories.matches && slideCount > 2 && !categorySwiper) {

                categorySwiper = new Swiper(categorySwiperEl, {
                    slidesPerView: 2,
                    spaceBetween: 8,
                    loop: slideCount > 2,
                    speed: 550,
                    grabCursor: true,
                    watchOverflow: false,
                    observer: true,
                    observeParents: true,
                    autoplay: false,
                });
            } else if (!mobileCategories.matches && categorySwiper) {
                categorySwiper.destroy(true, true);
                categorySwiper = null;
            }
        };

        syncCategorySwiper();

        if (typeof mobileCategories.addEventListener === 'function') {
            mobileCategories.addEventListener('change', syncCategorySwiper);
        } else {
            mobileCategories.addListener(syncCategorySwiper);
        }
    }

    document.querySelectorAll('.accordion-trigger').forEach(trigger => {
        trigger.addEventListener('click', function () {
            const content = this.nextElementSibling;
            const icon    = this.querySelector('i');
            content.classList.toggle('show');
            icon.classList.replace(
                content.classList.contains('show') ? 'fa-plus' : 'fa-minus',
                content.classList.contains('show') ? 'fa-minus' : 'fa-plus'
            );
        });
    });
});

(function () {
    window.addEventListener('load', function () {
        const brands       = window.saxBrandsData;
        if (!brands || brands.length === 0) return;

        const container    = document.getElementById('brandsCarousel');
        const nameDisplay  = document.getElementById('saxBrandName');
        const dotsContainer = document.getElementById('saxDots');
        if (!container || !nameDisplay || !dotsContainer) return;

        const storageBase    = container.dataset.storageBase   || '/storage';
        const marcasUrl      = container.dataset.marcasUrl     || '/marcas';
        const fallbackBanner = container.dataset.fallbackBanner || `${storageBase}/uploads/noimage.webp`;

        const normalizeImagePath = (rawPath) => {
            if (!rawPath || !String(rawPath).trim()) return fallbackBanner;

            const clean = String(rawPath).trim().replace(/^\/+/, '');
            if (/^https?:\/\//i.test(clean)) return clean;

            const withoutStoragePrefix = clean.replace(/^storage\//i, '');
            return `${storageBase}/${withoutStoragePrefix}`;
        };

        brands.forEach((brand, i) => {
            const imgPath = normalizeImagePath(brand.home_carousel_image || brand.image);

            const div = document.createElement('div');
            div.className = 'sax-item hidden';
            div.dataset.name = brand.name;
            div.innerHTML = `<a href="${marcasUrl}/${brand.slug || brand.id}"><img src="${imgPath}" alt="${brand.name}" loading="lazy" decoding="async" onerror="this.src='${fallbackBanner}'"></a>`;
            container.appendChild(div);

            const dot = document.createElement('div');
            dot.className = 'sax-dot';
            dotsContainer.appendChild(dot);
        });

        const items = container.querySelectorAll('.sax-item');
        const dots  = dotsContainer.querySelectorAll('.sax-dot');
        let currentIndex = 0;

        function updateCarousel() {
            if (!items.length) return;
            const half = brands.length / 2;

            items.forEach((item, i) => {
                item.className = 'sax-item hidden';
                dots[i]?.classList.remove('active');

                let diff = i - currentIndex;
                if (diff >  half) diff -= brands.length;
                if (diff < -half) diff += brands.length;

                if      (diff ===  0) { item.className = 'sax-item active'; nameDisplay.textContent = item.dataset.name; dots[i]?.classList.add('active'); }
                else if (diff === -1) item.className = 'sax-item p1';
                else if (diff ===  1) item.className = 'sax-item n1';
                else if (diff === -2) item.className = 'sax-item p2';
                else if (diff ===  2) item.className = 'sax-item n2';
            });
        }

        document.getElementById('saxNext').addEventListener('click', () => {
            currentIndex = (currentIndex + 1) % brands.length;
            updateCarousel();
        });

        document.getElementById('saxPrev').addEventListener('click', () => {
            currentIndex = (currentIndex - 1 + brands.length) % brands.length;
            updateCarousel();
        });

        items.forEach((item, index) => {
            item.addEventListener('click', e => {
                if (!item.classList.contains('active')) {
                    e.preventDefault();
                    currentIndex = index;
                    updateCarousel();
                }
            });
        });

        updateCarousel();
    });
})();
