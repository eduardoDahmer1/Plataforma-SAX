<div data-lazy-content>
    <div class="table-responsive"><table class="table align-middle mb-0">
        <thead class="bg-light"><tr class="text-uppercase text-muted" style="font-size:.75rem;"><th class="py-3 ps-4">Pedido</th><th class="py-3">Data</th><th class="py-3">Status</th><th class="py-3">Pagamento</th><th class="py-3">Cupom</th><th class="py-3 text-end">Total</th><th class="py-3 text-end pe-4">Ação</th></tr></thead>
        <tbody>
            @forelse($orders as $order)
                @php
                    $statusColors = ['pending' => 'bg-warning text-dark', 'processing' => 'bg-info text-dark', 'shipped' => 'bg-primary', 'completed' => 'bg-success', 'canceled' => 'bg-danger'];
                    $paymentColor = match ($order->payment_status) { 'paid' => 'text-success', 'failed' => 'text-danger', 'refunded' => 'text-secondary', default => 'text-warning' };
                @endphp
                <tr><td class="ps-4 fw-bold">#{{ $order->order_number ?? $order->id }}</td><td>{{ $order->created_at->format('d/m/Y') }}</td><td><span class="badge {{ $statusColors[$order->status] ?? 'bg-secondary' }}">{{ __('messages.status_'.$order->status) }}</span></td><td class="small {{ $paymentColor }}">{{ __('messages.payment_status_'.$order->payment_status) }}</td><td>@if($order->cupon)<span class="badge bg-light text-dark border">{{ $order->cupon->codigo }}</span><small class="d-block text-success">- {{ order_money($order, $order->discount) }}</small>@else<span class="text-muted">—</span>@endif</td><td class="fw-bold text-end">{{ order_money($order, $order->total) }}</td><td class="text-end pe-4"><a href="{{ route('admin.orders.show', $order) }}" class="btn btn-sm btn-outline-dark"><i class="fa fa-eye me-1"></i>Visualizar</a></td></tr>
            @empty
                <tr><td colspan="7" class="text-center text-muted py-5">Nenhum pedido realizado por este usuário.</td></tr>
            @endforelse
        </tbody>
    </table></div>
    @if($orders->hasPages())<div class="p-3 border-top">{{ $orders->links() }}</div>@endif
</div>
