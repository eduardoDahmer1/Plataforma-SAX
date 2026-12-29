@extends('layout.admin')

@section('content')
@php
    $phoneDigits = preg_replace('/\D+/', '', (string) ($client->phone_country.$client->phone_number));
    $phoneDisplay = trim(($client->phone_country ? '+'.$client->phone_country : '').' '.($client->phone_number ?? ''));
    $whatsappText = rawurlencode('Olá, '.$client->name.'. Entramos em contato pela SAX Department.');
    $emailSubject = rawurlencode('Contato SAX Department');
    $address = collect([trim(($client->address ?? '').' '.($client->number ?? '')), $client->complement, $client->district])
        ->filter(fn ($value) => filled($value))->implode(', ');
    $paidTotal = (float) ($client->paid_orders_total ?? 0);
    $discountTotal = (float) ($client->orders_discount_total ?? 0);
    $profileFields = [
        'Telefone' => $phoneDisplay,
        'E-mail' => $client->email,
        'Documento' => $client->document,
        'Data de nascimento' => $client->birth_date?->format('d/m/Y'),
        'Endereço' => $address,
        'Cidade' => $client->city,
        'Estado' => $client->state,
        'País' => \App\Support\CountrySupport::name($client->country),
        'CEP / Código postal' => $client->cep,
        'Informações adicionais' => $client->additional_info,
    ];
    $filledProfileFields = collect($profileFields)->filter(fn ($value) => filled($value))->count();
    $profileCompletion = (int) round(($filledProfileFields / count($profileFields)) * 100);
@endphp

<x-admin.card>
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
        <div>
            <h3 class="fw-bold text-dark mb-1">Detalhes do usuário</h3>
            <nav aria-label="breadcrumb"><ol class="breadcrumb m-0">
                <li class="breadcrumb-item small"><a href="{{ route('admin.clients.index') }}">Clientes</a></li>
                <li class="breadcrumb-item active small">{{ $client->name }}</li>
            </ol></nav>
        </div>
        <a href="{{ route('admin.clients.index') }}" class="btn btn-outline-dark px-4"><i class="fas fa-arrow-left me-2"></i>Voltar</a>
    </div>

    <x-admin.alert />

    <div class="row g-4 mb-4">
        <div class="col-xl-4">
            <div class="card h-100 border-0 shadow-sm"><div class="card-body p-4 text-center">
                <x-user-avatar :user="$client" :size="112" class="mx-auto mb-3" />
                <h4 class="fw-bold mb-1 text-break">{{ $client->name }}</h4>
                <p class="text-muted small mb-3 text-break">{{ $client->email }}</p>

                <div class="d-flex justify-content-center flex-wrap gap-2 mb-4">
                    @if(strlen($phoneDigits) >= 8)
                        <a href="https://wa.me/{{ $phoneDigits }}?text={{ $whatsappText }}" target="_blank" rel="noopener" class="btn btn-success btn-sm"><i class="fa-brands fa-whatsapp me-1"></i>WhatsApp</a>
                    @endif
                    <a href="mailto:{{ $client->email }}?subject={{ $emailSubject }}" class="btn btn-outline-dark btn-sm"><i class="fa-regular fa-envelope me-1"></i>Enviar e-mail</a>
                </div>

                <div class="border-top pt-3 text-start small">
                    <div class="d-flex justify-content-between mb-2"><span class="text-muted fw-bold">ID</span><strong>#{{ $client->id }}</strong></div>
                    <div class="d-flex justify-content-between mb-2"><span class="text-muted fw-bold">CADASTRO</span><span>{{ $client->created_at->format('d/m/Y H:i') }}</span></div>
                    <div class="d-flex justify-content-between mb-2"><span class="text-muted fw-bold">E-MAIL</span><span class="badge {{ $client->email_verified_at ? 'text-bg-success' : 'text-bg-warning' }}">{{ $client->email_verified_at ? 'Verificado' : 'Pendente' }}</span></div>
                    <div class="d-flex justify-content-between mb-3"><span class="text-muted fw-bold">TIPO</span><span class="badge bg-light text-dark border">{{ $client->user_role }}</span></div>

                    <form action="{{ route('admin.users.updateType', $client->id) }}" method="POST" class="border-top pt-3">
                        @csrf
                        <label for="client-user-type" class="d-block text-muted small fw-bold mb-1">{{ __('messages.change_user_type') }}</label>
                        <div class="input-group">
                            <select id="client-user-type" name="user_type" class="form-select" {{ auth()->id() === $client->id ? 'disabled' : '' }}>
                                <option value="1" @selected((int) $client->user_type === 1)>{{ __('messages.admin_master') }}</option>
                                <option value="4" @selected((int) $client->user_type === 4)>{{ __('messages.admin_editor') }}</option>
                                <option value="2" @selected((int) $client->user_type === 2)>{{ __('messages.usuario_comum') }}</option>
                                <option value="3" @selected((int) $client->user_type === 3)>{{ __('messages.usuario_curso') }}</option>
                            </select>
                            <button class="btn btn-dark" type="submit" {{ auth()->id() === $client->id ? 'disabled' : '' }}>{{ __('messages.save_btn') }}</button>
                        </div>
                    </form>
                </div>
            </div></div>
        </div>

        <div class="col-xl-8">
            <div class="row g-3 mb-3">
                <div class="col-sm-6 col-lg-3"><div class="card border-0 shadow-sm h-100"><div class="card-body"><span class="small text-muted text-uppercase fw-bold">Pedidos</span><strong class="d-block fs-4 mt-1">{{ $client->orders_count }}</strong></div></div></div>
                <div class="col-sm-6 col-lg-3"><div class="card border-0 shadow-sm h-100"><div class="card-body"><span class="small text-muted text-uppercase fw-bold">Total pago</span><strong class="d-block fs-5 mt-1">US$ {{ number_format($paidTotal, 2, '.', ',') }}</strong></div></div></div>
                <div class="col-sm-6 col-lg-3"><div class="card border-0 shadow-sm h-100"><div class="card-body"><span class="small text-muted text-uppercase fw-bold">Economia</span><strong class="d-block fs-5 mt-1 text-success">US$ {{ number_format($discountTotal, 2, '.', ',') }}</strong></div></div></div>
                <div class="col-sm-6 col-lg-3"><div class="card border-0 shadow-sm h-100"><div class="card-body"><span class="small text-muted text-uppercase fw-bold">Perfil preenchido</span><strong class="d-block fs-4 mt-1">{{ $profileCompletion }}%</strong></div></div></div>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white d-flex justify-content-between align-items-center py-3">
                    <h6 class="fw-bold text-uppercase m-0 text-secondary">Informações de perfil</h6>
                    @if($client->last_order_at)<span class="small text-muted">Último pedido: {{ \Illuminate\Support\Carbon::parse($client->last_order_at)->format('d/m/Y') }}</span>@endif
                </div>
                <div class="card-body p-4"><div class="row g-4">
                    @foreach($profileFields as $label => $value)
                        <div class="col-md-6"><label class="d-block text-muted text-uppercase fw-bold mb-1" style="font-size:.7rem;">{{ $label }}</label><div class="fw-semibold text-dark text-break">{{ filled($value) ? $value : 'Não informado' }}</div></div>
                    @endforeach
                </div>
                @if(auth()->user()->isMasterAdmin())
                    <form action="{{ route('admin.clients.birth-date.update', $client) }}" method="POST" class="border-top mt-4 pt-3">
                        @csrf @method('PUT')
                        <label for="client-birth-date" class="form-label fw-bold">Editar data de nascimento</label>
                        <div class="input-group"><input id="client-birth-date" type="date" name="birth_date" class="form-control" value="{{ old('birth_date', $client->birth_date?->format('Y-m-d')) }}" max="{{ now()->toDateString() }}"><button class="btn btn-dark" type="submit">Salvar</button></div>
                        @error('birth_date') <small class="text-danger">{{ $message }}</small> @enderror
                    </form>
                @endif
                </div>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-header bg-white p-0">
            <button class="btn w-100 d-flex align-items-center justify-content-between text-start px-4 py-3 collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#client-abandoned-carts" aria-expanded="false" aria-controls="client-abandoned-carts">
                <span><strong class="d-block fs-5">Carrinhos abandonados</strong><small class="text-muted">{{ $client->abandoned_carts_count }} {{ $client->abandoned_carts_count === 1 ? 'carrinho encontrado' : 'carrinhos encontrados' }} · clique para visualizar</small></span>
                <i class="fa-solid fa-chevron-down"></i>
            </button>
        </div>
        <div id="client-abandoned-carts" class="collapse" data-lazy-panel data-url="{{ route('admin.clients.abandoned-carts', $client) }}">
            <div data-lazy-content class="border-top p-4 text-center text-muted"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Carregando carrinhos...</div>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white p-0">
            <button class="btn w-100 d-flex align-items-center justify-content-between text-start px-4 py-3 collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#client-order-history" aria-expanded="false" aria-controls="client-order-history">
                <span><strong class="d-block fs-5">Histórico de pedidos</strong><small class="text-muted">{{ $client->orders_count }} {{ $client->orders_count === 1 ? 'pedido encontrado' : 'pedidos encontrados' }} · clique para visualizar</small></span>
                <i class="fa-solid fa-chevron-down"></i>
            </button>
        </div>
        <div id="client-order-history" class="collapse" data-lazy-panel data-url="{{ route('admin.clients.orders', $client) }}">
            <div data-lazy-content class="border-top p-4 text-center text-muted"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Carregando pedidos...</div>
        </div>
    </div>
</x-admin.card>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const panels = document.querySelectorAll('[data-lazy-panel]');
    async function loadPanel(panel, url) {
        const content = panel.querySelector('[data-lazy-content]');
        content.innerHTML = '<div class="p-4 text-center text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Carregando...</div>';
        try {
            const response = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' } });
            if (!response.ok) throw new Error('request_failed');
            content.innerHTML = await response.text();
            panel.dataset.loaded = 'true';
        } catch (error) {
            content.innerHTML = '<div class="alert alert-danger m-3">Não foi possível carregar estes dados. <button type="button" class="btn btn-sm btn-outline-danger ms-2" data-retry>Tentar novamente</button></div>';
        }
    }
    panels.forEach(function (panel) {
        panel.addEventListener('show.bs.collapse', function () { if (panel.dataset.loaded !== 'true') loadPanel(panel, panel.dataset.url); });
        panel.addEventListener('click', function (event) {
            const link = event.target.closest('.pagination a');
            const retry = event.target.closest('[data-retry]');
            if (link) { event.preventDefault(); loadPanel(panel, link.href); }
            else if (retry) loadPanel(panel, panel.dataset.url);
        });
    });
});
</script>
@endpush
