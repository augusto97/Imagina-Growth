@extends('reviews.layout')
@section('title', __('¡Gracias!'))
@section('sent', '1')
@section('content')
    <h1>{{ __('¡Gracias por tu reseña!') }}</h1>
    <p class="muted">{{ __('La tienda la revisa antes de publicarla. Así todas las opiniones que ves son de verdad.') }}</p>
    @if ($back)
        <a class="btn secondary block" href="{{ $back }}" rel="noopener">{{ __('Volver a la tienda') }}</a>
    @endif
@endsection
