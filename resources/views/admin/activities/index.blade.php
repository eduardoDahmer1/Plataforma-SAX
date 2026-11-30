@extends('layout.admin')

@section('content')
<x-admin.card>
    <x-admin.page-header
        title="Atividades dos administradores"
        description="Acompanhe alterações importantes em produtos, usuários, vendas, conteúdo e configurações." />

    <div class="alert alert-light border d-flex align-items-start gap-2 mb-4">
        <i class="fa-solid fa-circle-info mt-1"></i>
        <div><strong>Histórico enxuto.</strong> Consultas e abertura de páginas não são gravadas; cada alteração relevante gera apenas um registro, mantido por até 18 meses.</div>
    </div>

    <form method="GET" action="{{ route('admin.activities.index') }}" class="row g-3 align-items-end mb-4">
        <div class="col-md-4">
            <label for="activity-admin" class="form-label small fw-bold text-uppercase">Administrador</label>
            <select id="activity-admin" name="admin_id" class="form-select">
                <option value="">Todos os administradores</option>
                @foreach($admins as $item)
                    <option value="{{ $item->id }}" @selected((string) request('admin_id') === (string) $item->id)>{{ $item->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-4">
            <label for="activity-category" class="form-label small fw-bold text-uppercase">Área</label>
            <select id="activity-category" name="category" class="form-select">
                <option value="">Todas as áreas</option>
                @foreach($categories as $category)
                    <option value="{{ $category }}" @selected(request('category') === $category)>{{ $category }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-4 d-flex gap-2">
            <button class="btn btn-dark flex-grow-1" type="submit"><i class="fa-solid fa-filter me-2"></i>Filtrar</button>
            <a href="{{ route('admin.activities.index') }}" class="btn btn-outline-secondary">Limpar</a>
        </div>
    </form>

    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="bg-light">
                    <tr>
                        <th class="ps-4">Administrador</th>
                        <th>Ação</th>
                        <th>Área</th>
                        <th class="text-end pe-4">Data</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($activities as $activity)
                        <tr>
                            <td class="ps-4">
                                <div class="d-flex align-items-center gap-2">
                                    <x-user-avatar :user="$activity->admin" :size="36" />
                                    <span class="fw-semibold">{{ $activity->admin?->name ?? $activity->admin_name }}</span>
                                </div>
                            </td>
                            <td><strong>{{ $activity->description }}</strong></td>
                            <td><span class="badge bg-light text-dark border">{{ $activity->category }}</span></td>
                            <td class="text-end pe-4 text-nowrap">
                                {{ $activity->created_at->format('d/m/Y H:i') }}
                                <small class="d-block text-muted">{{ $activity->created_at->diffForHumans() }}</small>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-center text-muted py-5">Nenhuma atividade encontrada com estes filtros.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-4">{{ $activities->links() }}</div>
</x-admin.card>
@endsection
