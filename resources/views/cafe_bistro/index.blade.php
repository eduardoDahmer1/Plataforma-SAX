@extends('layout.cafe_bistro')

@php
    // Traducción del idioma actual; fallback a la tabla principal si no existe
    $t = $cafeBistro->translations->firstWhere('locale', translation_locale());
    $isAsuncion = $cafeBistro->slug === 'asuncion';
    $cafeAddress = trim($t?->cafe_direccion ?: $cafeBistro->direccion ?? '');
    // La ficha de Asunción heredó la dirección de la sede de Pedro Juan Caballero.
    if ($isAsuncion && Str::contains($cafeAddress, ['Shopping Dubai', 'Pedro Juan Caballero'], true)) {
        $cafeAddress = '';
    }
    $locationLabel = $cafeAddress ?: ($isAsuncion ? $cafeBistro->name : __('messages.cafe_address_fallback'));
@endphp

@section('title', ($t?->cafe_meta_title ?? $cafeBistro->meta_title) ?? __('messages.seo_cafe_bistro_title'))

@section('content')
    @include('cafe_bistro.componentes.hero')
    @include('cafe_bistro.componentes.sobre')
    @include('cafe_bistro.componentes.carta')
    @include('cafe_bistro.componentes.eventos')
    @include('cafe_bistro.componentes.horarios')
@endsection
