@extends('reviews.layout')

@section('title', __('Enlace vencido'))

@section('content')
    <h1>{{ __('Este enlace ya no está disponible') }}</h1>
    <p class="muted">{{ __('Escríbenos por WhatsApp y te decimos cómo va tu pedido.') }}</p>
@endsection
