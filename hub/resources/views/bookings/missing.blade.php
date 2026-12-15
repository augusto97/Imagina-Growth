@extends('bookings.layout')
@section('title', __('Agenda'))
@section('content')
    <div class="shell" style="display:block;min-height:0">
        <div class="solo">
            <span class="mark">@include('bookings._icon', ['name' => 'calendar'])</span>
            <h1>{{ __('Esta página no está disponible') }}</h1>
            <p class="muted">{{ __('Revisa el enlace o escríbele directamente al negocio.') }}</p>
        </div>
    </div>
@endsection
