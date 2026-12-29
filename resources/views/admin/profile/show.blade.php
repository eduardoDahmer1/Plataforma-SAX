@extends('layout.admin')

@section('content')
<x-admin.card>
    <x-admin.page-header
        title="Meu perfil"
        description="Atualize sua identificação no painel e acompanhe suas ações administrativas." />

    <x-admin.alert />

    <div class="row g-4">
        <div class="col-xl-5">
            <form action="{{ route('admin.profile.update') }}" method="POST" enctype="multipart/form-data" class="card border-0 shadow-sm h-100">
                @csrf
                @method('PUT')
                <div class="card-body p-4">
                    <div class="d-flex align-items-center gap-3 mb-4 pb-4 border-bottom">
                        <x-user-avatar :user="$admin" :size="96" />
                        <div>
                            <h4 class="fw-bold mb-1">{{ $admin->name }}</h4>
                            <span class="badge bg-dark">{{ $admin->user_role }}</span>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="admin-name" class="form-label fw-bold">Nome</label>
                        <input id="admin-name" name="name" class="form-control" value="{{ old('name', $admin->name) }}" required>
                    </div>
                    <div class="mb-3">
                        <label for="admin-email" class="form-label fw-bold">E-mail</label>
                        <input id="admin-email" type="email" name="email" class="form-control" value="{{ old('email', $admin->email) }}" required>
                    </div>
                    <div class="mb-3">
                        <label for="admin-birth-date" class="form-label">Data de nascimento</label>
                        <input id="admin-birth-date" type="date" name="birth_date" class="form-control" value="{{ old('birth_date', $admin->birth_date?->format('Y-m-d')) }}" max="{{ now()->toDateString() }}" autocomplete="bday">
                    </div>
                    <div class="mb-3">
                        <label for="admin-photo" class="form-label fw-bold">Foto de perfil</label>
                        <input id="admin-photo" type="file" name="profile_photo" class="form-control" accept="image/jpeg,image/png,image/webp">
                        <div class="form-text">JPG, PNG ou WebP de até 5 MB. A foto será centralizada, recortada em 1:1 e otimizada automaticamente.</div>
                    </div>
                    @if($admin->profile_photo_path)
                        <label class="form-check mb-4">
                            <input class="form-check-input" type="checkbox" name="remove_profile_photo" value="1">
                            <span class="form-check-label">Remover a foto atual</span>
                        </label>
                    @endif
                    <button class="btn btn-dark px-4" type="submit">
                        <i class="fa-solid fa-floppy-disk me-2"></i>Salvar perfil
                    </button>
                </div>
            </form>
        </div>

        <div class="col-xl-7">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white d-flex justify-content-between align-items-center gap-3 py-3">
                    <div>
                        <h5 class="fw-bold mb-1">Minhas ações recentes</h5>
                        <p class="text-muted small mb-0">Somente alterações importantes são registradas.</p>
                    </div>
                    <a href="{{ route('admin.activities.index') }}" class="btn btn-outline-dark btn-sm">Ver todos os administradores</a>
                </div>
                <div class="list-group list-group-flush">
                    @forelse($recentActivities as $activity)
                        <div class="list-group-item px-4 py-3 d-flex align-items-start gap-3">
                            <span class="rounded-circle bg-light border d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width:38px;height:38px;">
                                <i class="fa-solid fa-pen-to-square text-secondary"></i>
                            </span>
                            <div class="flex-grow-1">
                                <strong class="d-block">{{ $activity->description }}</strong>
                                <span class="small text-muted">{{ $activity->category }} · {{ $activity->created_at->format('d/m/Y H:i') }}</span>
                            </div>
                        </div>
                    @empty
                        <div class="text-center text-muted py-5 px-3">Nenhuma ação importante registrada ainda.</div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</x-admin.card>
@endsection
