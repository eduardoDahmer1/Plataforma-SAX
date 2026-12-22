@php
    // Estes dois players restringem a reprodução aos sites dos respectivos provedores.
    $bridge = $institucional->iframe_ponte_amizade;
    $center = $institucional->iframe_centro_cde;
    $portal = str_contains((string) $bridge, 'fozpontedaamizadesentidoparaguai');
    $atacado = str_contains((string) $center, 'izidisplay.com/AoVivo/Ponte')
        || str_contains((string) $center, 'camatg01.stream');
    $cameras = [
        [
            'embed' => $bridge,
            'title' => $copy('inst_bridge', 'Ponte da Amizade'),
            'provider' => 'Portal da Cidade',
            'url' => $portal ? 'https://foz.portaldacidade.com/cameras-ao-vivo/ponte-da-amizade-sentido-paraguai' : null,
        ],
        [
            'embed' => $center,
            'title' => $atacado ? $copy('inst_bridge', 'Ponte da Amizade') : $copy('inst_center', 'Centro de Ciudad del Este'),
            'provider' => 'Atacado Connect',
            'url' => $atacado ? 'https://atacadoconnect.com/camera-da-ponte-da-amizade-ao-vivo' : null,
        ],
    ];
@endphp
@if(filled($bridge) || filled($center))
<section class="inst-videos">
    <div class="container">
        <header class="inst-section-head" data-aos="fade-up">
            <div><p class="inst-kicker">{{ $copy('inst_videos_eyebrow', 'Paraguai ao vivo') }}</p><h2>{{ $copy('inst_videos_title', 'Conectados com Ciudad del Este') }}</h2></div>
            @if(!$portal && !$atacado)
                <p>{{ $copy('inst_videos_description', 'Acompanhe as principais vias de acesso.') }}</p>
            @endif
        </header>
        <div class="inst-videos__grid">
            @foreach($cameras as $camera)
                @continue(blank($camera['embed']))
                <article class="inst-video-card" data-aos="fade-up" data-aos-delay="{{ $loop->index * 100 }}">
                    <div class="inst-video-card__head">
                        <span><i class="fa-solid fa-video"></i> {{ $copy('inst_live', 'Ao vivo') }}</span>
                        <h3>{{ $camera['title'] }}</h3>
                    </div>
                    @if($camera['url'])
                        <a class="inst-video-card__link" href="{{ $camera['url'] }}" target="_blank" rel="noopener noreferrer">
                            {{ $camera['provider'] }}
                            <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>
                        </a>
                    @else
                        <div class="inst-video-card__frame">{!! $camera['embed'] !!}</div>
                    @endif
                </article>
            @endforeach
        </div>
    </div>
</section>
@endif
