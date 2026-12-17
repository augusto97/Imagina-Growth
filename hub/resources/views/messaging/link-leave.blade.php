@extends('messaging.layout')
@section('title', __('Vas a abrir otro sitio'))
@section('content')
    <h1>{{ __('Este enlace abre otro sitio') }}</h1>
    <p>{{ __('El enlace que te envió :brand abre :host. Si no lo esperabas, no escribas ahí tus contraseñas ni tus datos de pago.', ['brand' => $brand, 'host' => $host]) }}</p>
    <p><a class="btn" href="{{ $url }}" rel="noopener noreferrer nofollow">{{ __('Continuar a :host', ['host' => $host]) }}</a></p>
@endsection
