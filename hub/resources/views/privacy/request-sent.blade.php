@extends('messaging.layout')
@section('title', __('Solicitud recibida'))
@section('content')
    <h1>{{ __('Recibimos tu solicitud') }}</h1>
    <p class="ok" role="status">{{ $kind === 'delete' ? __('Pediste que borren tus datos.') : __('Pediste una copia de tus datos.') }}</p>
    @if ($due)
        <p>{{ __(':brand tiene hasta el :date para responderte.', ['brand' => $brand, 'date' => $due]) }}</p>
    @endif
@endsection
