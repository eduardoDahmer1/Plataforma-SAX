@props(['user', 'size' => 48, 'class' => ''])

@php
    $dimension = max((int) $size, 24);
    $initial = mb_strtoupper(mb_substr($user?->name ?: 'U', 0, 1));
@endphp

<span {{ $attributes->merge(['class' => 'd-inline-flex align-items-center justify-content-center rounded-circle overflow-hidden bg-dark text-white flex-shrink-0 '.$class]) }}
    style="width: {{ $dimension }}px; height: {{ $dimension }}px;">
    @if($user?->profile_photo_url)
        <img src="{{ $user->profile_photo_url }}" alt="Foto de {{ $user->name }}" width="{{ $dimension }}" height="{{ $dimension }}" style="width:100%;height:100%;object-fit:cover;" loading="lazy">
    @else
        <span aria-hidden="true" style="font-size: {{ max((int) round($dimension * .38), 12) }}px; font-weight:700;">{{ $initial }}</span>
    @endif
</span>
