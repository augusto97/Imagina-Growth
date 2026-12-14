{{-- Borrado de datos (0.42.0): las instrucciones que pide Meta y el estado de un pedido por su código. [validar con el abogado] --}}
@extends('legal.layout', ['page' => 'deletion'])

@php($email = $company['email'])

@section('title', __('Borrado de datos'))

@section('content')
    <h1>{{ __('Borrado de datos') }}</h1>
    <p>{{ __('Puedes pedir que :company borre los datos personales que tiene de ti en :brand. Así se hace:', ['company' => $company['name'], 'brand' => $brand]) }}</p>

    @if ($lookup)
        <div class="box" role="status">
            @if ($lookup['request'] === null)
                <p class="warn">{{ __('No encontramos un pedido con el código :code.', ['code' => $lookup['code']]) }}</p>
                <p class="muted">{{ __('Revisa que lo escribiste igual que como aparece en Facebook.') }}</p>
            @elseif ($lookup['request']->status === \App\Domain\Platform\Legal\Models\PlatformDeletionRequest::COMPLETED)
                <p class="ok">{{ __('Listo: borramos tus datos.') }}</p>
                <p class="muted">{{ __('Pedido :code, recibido el :received y cumplido el :done.', ['code' => $lookup['request']->confirmation_code, 'received' => $lookup['request']->created_at->locale('es')->translatedFormat('j \d\e F \d\e Y'), 'done' => $lookup['request']->completed_at?->locale('es')->translatedFormat('j \d\e F \d\e Y') ?? '']) }}</p>
            @else
                <p><strong>{{ __('Recibimos tu pedido y lo estamos cumpliendo.') }}</strong></p>
                <p class="muted">{{ __('Pedido :code, recibido el :received. Queda listo en un máximo de :days días.', ['code' => $lookup['request']->confirmation_code, 'received' => $lookup['request']->created_at->locale('es')->translatedFormat('j \d\e F \d\e Y'), 'days' => $days]) }}</p>
            @endif
        </div>
    @endif

    <h2>{{ __('Si conectaste tu cuenta de Facebook') }}</h2>
    <ol>
        <li>{{ __('En Facebook, entra a Configuración y privacidad → Configuración → Integraciones comerciales (o «Apps y sitios web»).') }}</li>
        <li>{{ __('Busca :brand y elige «Eliminar».', ['brand' => $brand]) }}</li>
        <li>{{ __('Marca la opción para borrar lo que la app recibió y confirma.') }}</li>
    </ol>
    <p>{{ __('Facebook nos avisa enseguida y te da un código de confirmación. Desconectamos y borramos las conexiones que hiciste con esa cuenta (tu identificador, tu nombre, los permisos y los tokens de acceso) en un máximo de :days días. Con el código puedes ver aquí en qué va tu pedido.', ['days' => $days]) }}</p>

    <form class="row" method="get" action="{{ $pages['deletion'] }}">
        <label class="muted" for="codigo" style="width:100%">{{ __('Código de confirmación') }}</label>
        <input id="codigo" name="codigo" type="text" maxlength="24" autocomplete="off" value="{{ $lookup['code'] ?? '' }}" placeholder="K7QM-2XRD-9PTA">
        <button type="submit">{{ __('Ver el estado') }}</button>
    </form>

    <h2>{{ __('Si usas la plataforma o eres cliente de un negocio') }}</h2>
    @if ($email)
        <p>{{ __('Escríbenos a') }} <a href="mailto:{{ $email }}">{{ $email }}</a> {{ __('con tu nombre y el correo o el teléfono con el que te conocemos. Para proteger tus datos, podemos pedirte que confirmes que eres tú.') }}</p>
    @else
        <p>{{ __('Escríbenos con tu nombre y el correo o el teléfono con el que te conocemos. Para proteger tus datos, podemos pedirte que confirmes que eres tú.') }}</p>
    @endif
    <ul>
        <li>{{ __('Si tienes una cuenta en la plataforma, borramos tu cuenta y tus datos personales.') }}</li>
        <li>{{ __('Si eres cliente de uno de los negocios que usan la plataforma, ese negocio decide sobre tus datos: le pasamos tu pedido y lo cumplimos por su cuenta. También puedes pedírselo a él directamente.') }}</li>
    </ul>

    <h2>{{ __('Qué guardamos aunque pidas el borrado') }}</h2>
    <p>{{ __('Solo lo que la ley nos obliga a conservar, como las facturas, durante el tiempo que exige. Las copias de seguridad van cifradas y se renuevan: lo borrado sale de ellas a medida que vencen.') }}</p>

    <p class="muted">{{ __('Más detalles en la') }} <a href="{{ $pages['privacy'] }}">{{ __('Política de privacidad') }}</a>.</p>
@endsection
