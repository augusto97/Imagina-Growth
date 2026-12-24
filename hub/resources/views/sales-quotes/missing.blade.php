@extends('sales-quotes.layout')
@section('title', __('Cotización'))
@section('content')
    @include('sales-quotes._brand')
    <div class="card solo">
        <h1>{{ __('Esta cotización no está disponible') }}</h1>
        <p>{{ __('Revisa que el enlace esté completo o pídeselo otra vez a quien te lo mandó.') }}</p>
    </div>
@endsection
