<div data-lazy-content>
    <div class="d-flex justify-content-end p-3 border-bottom"><a href="{{ route('admin.abandoned-carts.index', ['search' => $client->email]) }}" class="btn btn-sm btn-outline-dark">Ver relatório completo</a></div>
    <div class="table-responsive"><table class="table align-middle mb-0">
        <thead class="bg-light"><tr><th class="ps-4">Carrinho</th><th>Data</th><th>Itens</th><th>Total</th><th>Status</th><th class="text-end pe-4">Ação</th></tr></thead>
        <tbody>
            @forelse($carts as $cart)
                <tr><td class="ps-4 fw-bold">#{{ $cart->id }}</td><td>{{ $cart->abandoned_at?->format('d/m/Y H:i') ?? '—' }}</td><td>{{ $cart->items_count }}</td><td>{{ $cart->currency_sign }} {{ number_format($cart->total * $cart->currency_value, 2, '.', ',') }}</td><td><span class="badge {{ $cart->status === 'restored' ? 'bg-success' : 'bg-warning text-dark' }}">{{ $cart->status === 'restored' ? 'Restaurado' : 'Abandonado' }}</span></td><td class="text-end pe-4"><a href="{{ route('admin.abandoned-carts.show', $cart) }}" class="btn btn-sm btn-outline-dark">Visualizar</a></td></tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted py-5">Este usuário não possui carrinhos abandonados.</td></tr>
            @endforelse
        </tbody>
    </table></div>
    @if($carts->hasPages())<div class="p-3 border-top">{{ $carts->links() }}</div>@endif
</div>
