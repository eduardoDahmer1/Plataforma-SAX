@php
    $defaults = [
        ['year' => '2008', 'label' => $copy('inst_origin', 'Origem'), 'title' => $copy('inst_first_title', 'O nascimento de uma visão'), 'text' => $copy('inst_first_text', 'A SAX nasce no Paraguai para reunir curadoria internacional, arquitetura e hospitalidade.')],
        ['year' => '2012', 'label' => 'Ciudad del Este', 'title' => $copy('inst_second_title', 'Um destino ganha forma'), 'text' => $copy('inst_second_text', 'A experiência se consolida como referência regional em moda, beleza, casa e lifestyle.')],
        ['year' => '2023', 'label' => $copy('inst_chapters', 'Novos capítulos'), 'title' => $copy('inst_third_title', 'Experiências para momentos únicos'), 'text' => $copy('inst_third_text', 'Bridal, Palace e Café & Bistrô ampliam as possibilidades do universo SAX.')],
        ['year' => $copy('inst_today', 'Hoje'), 'label' => $copy('inst_legacy', 'Legado em movimento'), 'title' => $copy('inst_today_title', 'Sempre uma nova descoberta'), 'text' => $copy('inst_today_text', 'A mesma assinatura continua evoluindo com novas marcas, sabores e encontros.')],
    ];
    $milestones = collect($institucional->history_milestones ?: $defaults)->map(function ($item) use ($dbLocale) {
        if (isset($item[$dbLocale])) {
            $item['title'] = data_get($item, "$dbLocale.title") ?: data_get($item, 'pt-br.title');
            $item['text'] = data_get($item, "$dbLocale.text") ?: data_get($item, 'pt-br.text');
        }
        return $item;
    });
@endphp
<section class="inst-history">
    <div class="container">
        <header class="inst-section-head" data-aos="fade-up">
            <div><p class="inst-kicker">{{ $copy('inst_history_eyebrow', 'Nosso legado') }}</p><h2>{{ $copy('inst_history_title', 'Uma trajetória movida por visão') }}</h2></div>
            <p>{{ $copy('inst_history_intro', 'Do primeiro projeto ao ecossistema de experiências de hoje, nossa história é feita de encontros, descobertas e um olhar permanente para o futuro.') }}</p>
        </header>
        <div class="inst-history__track">
            @foreach($milestones as $milestone)
                <article class="inst-history__item" data-aos="fade-up" data-aos-delay="{{ ($loop->index % 4) * 80 }}">
                    <span class="inst-history__year">{{ $milestone['year'] ?? '' }}</span>
                    <span class="inst-history__dot"></span>
                    <small>{{ $milestone['label'] ?? 'SAX' }}</small>
                    <h3>{{ $milestone['title'] ?? '' }}</h3>
                    <p>{{ $milestone['text'] ?? '' }}</p>
                </article>
            @endforeach
        </div>
    </div>
</section>
