@php
    $eyebrow = $sectionContent['eyebrow'] ?? __('messages.curadoria_sax');
    $buttonText = $sectionContent['button_text'] ?? __('messages.explorar_colecao');
    $buttonUrl = isset($sectionContent['button_text'])
        ? ($banner9_link ?? '')
        : (($banner9_link ?? '') ?: route('categories.index'));
    $imagePath = !empty($banner9) ? public_path('storage/uploads/' . $banner9) : null;
    $imageVersion = $imagePath && is_file($imagePath) ? filemtime($imagePath) : null;
@endphp
<section class="sax-exclusive-section py-5">
    <div class="container-fluid px-lg-5">
        <div class="exclusive-shell row g-4 align-items-center">
            <div class="col-lg-5 exclusive-text-column">
                <div class="exclusive-panel h-100">
                    <div class="exclusive-panel-copy">
                    @if(filled($eyebrow))
                        <span class="exclusive-eyebrow">{{ $eyebrow }}</span>
                    @endif
                    @if(filled($sectionContent['title']))
                        <h2 class="exclusive-title">{{ $sectionContent['title'] }}</h2>
                    @endif
                    @if(filled($sectionContent['description']))
                        <p class="exclusive-copy">{{ $sectionContent['description'] }}</p>
                    @endif
                    </div>
                    @if(filled($buttonText) && filled($buttonUrl))
                        <div class="exclusive-actions">
                            <a href="{{ $buttonUrl }}" class="exclusive-btn exclusive-btn--dark">{{ $buttonText }}</a>
                        </div>
                    @endif
                </div>
            </div>
            <div class="col-lg-7 exclusive-media-column">
                <div class="exclusive-media-wrap">
                    @if(!empty($banner9))
                        @if(filled($buttonUrl))
                            <a class="d-block" href="{{ $buttonUrl }}" aria-label="{{ $sectionContent['title'] ?: $buttonText }}">
                        @endif
                        <img src="{{ asset('storage/uploads/' . $banner9) }}{{ $imageVersion ? '?v=' . $imageVersion : '' }}" class="img-fluid w-100 exclusive-media"
                             alt="{{ $sectionContent['title'] }}" loading="lazy" decoding="async" onerror="this.style.display='none'">
                        @if(filled($buttonUrl))</a>@endif
                    @else
                        <div class="exclusive-media exclusive-media--placeholder">
                            <div><span class="exclusive-eyebrow">{{ __('messages.colecao_exclusiva') }}</span><p class="mb-0">{{ __('messages.adicione_banner_destaque') }}</p></div>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</section>
