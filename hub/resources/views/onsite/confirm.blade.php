@extends('messaging.layout')
@section('title', match ($state) { 'invalid' => __('Enlace no válido'), 'pending' => __('Confirma tu suscripción'), 'busy' => __('Espera un momento'), default => __('Suscripción confirmada') })
@section('content')
    @if ($state === 'pending')
        <h1>{{ __('Confirma tu suscripción') }}</h1>
        <p>{{ __('Toca el botón para empezar a recibir nuestras ofertas y novedades por correo. Si no te suscribiste, cierra esta página y no pasará nada.') }}</p>
        <form method="post" action="{{ $action }}">
            <button type="submit">{{ __('Confirmar mi suscripción') }}</button>
        </form>
    @elseif ($state === 'busy')
        <h1>{{ __('Espera un momento') }}</h1>
        <p>{{ __('Recibimos muchas solicitudes seguidas. Vuelve a abrir el enlace en un minuto.') }}</p>
    @elseif ($state === 'confirmed')
        <h1 class="ok" role="status">{{ __('¡Listo! Confirmaste tu suscripción') }}</h1>
        <p>{{ __('Desde ahora recibirás nuestras ofertas y novedades por correo. Puedes darte de baja cuando quieras desde cualquier correo.') }}</p>
    @elseif ($state === 'already')
        <h1 class="ok" role="status">{{ __('Tu suscripción ya estaba confirmada') }}</h1>
        <p>{{ __('No tienes que hacer nada más. Puedes darte de baja cuando quieras desde cualquier correo.') }}</p>
    @else
        <h1>{{ __('Este enlace ya no funciona') }}</h1>
        <p>{{ __('Puede que esté incompleto o que haya vencido. Vuelve a suscribirte en la tienda y te enviaremos un enlace nuevo.') }}</p>
    @endif
    @if (! empty($shop))
        <p><a class="btn" href="{{ $shop }}">{{ __('Volver a la tienda') }}</a></p>
    @endif
@endsection
