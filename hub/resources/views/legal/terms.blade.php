{{-- Términos del servicio de la plataforma (0.42.0). Texto de partida [validar con el abogado]: docs/guias-conexiones.md §5. --}}
@extends('legal.layout', ['page' => 'terms'])

@php
    $email = $company['email'];
    $countryName = match ($company['country']) {
        'CO' => __('Colombia'),
        'MX' => __('México'),
        'VE' => __('Venezuela'),
        default => null,
    };
@endphp

@section('title', __('Términos del servicio'))

@section('content')
    <h1>{{ __('Términos del servicio') }}</h1>
    @if ($company['effective_date'])
        <p class="muted">{{ __('Vigentes desde el :date.', ['date' => $company['effective_date']->locale('es')->translatedFormat('j \d\e F \d\e Y')]) }}</p>
    @endif

    <p>{{ __('Estos términos rigen el uso de :brand, la plataforma que opera :company para que los negocios atiendan y vendan por WhatsApp y otros canales, conozcan a sus clientes y midan sus resultados. Al crear una cuenta o usar la plataforma los aceptas. Si la usas en nombre de un negocio, declaras que puedes aceptarlos por él.', ['brand' => $brand, 'company' => $company['name']]) }}</p>

    <h2>{{ __('1. El servicio') }}</h2>
    <p>{{ __('La plataforma ofrece, según el plan contratado: bandeja de conversaciones y agente con inteligencia artificial, datos de los clientes, automatizaciones y campañas, medición de anuncios, captación en el sitio, fidelización e informes. Podemos mejorar, cambiar o retirar funciones; si retiramos una función importante de tu plan, te avisaremos con anticipación.') }}</p>

    <h2>{{ __('2. Tu cuenta') }}</h2>
    <ul>
        <li>{{ __('Da datos verdaderos y mantenlos al día.') }}</li>
        <li>{{ __('Cuida tu contraseña y activa la verificación en dos pasos. Eres responsable de lo que se haga con tu cuenta y la de tu equipo.') }}</li>
        <li>{{ __('Avísanos enseguida si crees que alguien entró sin permiso.') }}</li>
    </ul>

    <h2>{{ __('3. Los datos de tus clientes') }}</h2>
    <p>{{ __('Tú eres el responsable de los datos de tus clientes y nosotros los tratamos por tu cuenta, como encargados, según nuestra') }} <a href="{{ $pages['privacy'] }}">{{ __('Política de privacidad') }}</a> {{ __('y el contrato de transmisión y encargo. Te comprometes a:') }}</p>
    <ul>
        <li>{{ __('Tener la autorización de cada persona antes de escribirle con fines comerciales y respetar cuando la retire.') }}</li>
        <li>{{ __('Publicar tu propia política de privacidad y atender los derechos de tus clientes.') }}</li>
        <li>{{ __('No cargar datos sensibles ni datos que no tengas derecho a usar.') }}</li>
    </ul>
    <p>{{ __('La plataforma ayuda con casillas de consentimiento, horarios legales y límites de envío, pero cumplir la ley con tus clientes sigue siendo tu responsabilidad.') }}</p>

    <h2>{{ __('4. Uso permitido') }}</h2>
    <p>{{ __('No puedes usar la plataforma para:') }}</p>
    <ul>
        <li>{{ __('Enviar mensajes no solicitados (spam), engañosos o ilegales.') }}</li>
        <li>{{ __('Incumplir las políticas de WhatsApp, Meta, Google, TikTok u otros servicios que conectes.') }}</li>
        <li>{{ __('Vender productos o servicios prohibidos por la ley o por esas políticas.') }}</li>
        <li>{{ __('Intentar acceder a datos de otros negocios, atacar la plataforma o saltarte sus límites.') }}</li>
    </ul>
    <p>{{ __('Si lo haces, podemos suspender tu cuenta o los envíos para proteger a las personas, a otros clientes y a la plataforma.') }}</p>

    <h2>{{ __('5. Servicios de terceros') }}</h2>
    <p>{{ __('WhatsApp, Messenger, Instagram, Google, TikTok y otros servicios que conectas tienen sus propias condiciones y precios. Meta cobra directamente a tu cuenta los mensajes de WhatsApp que correspondan. No respondemos por cambios, caídas o bloqueos que decidan esos terceros.') }}</p>

    <h2>{{ __('6. Inteligencia artificial') }}</h2>
    <p>{{ __('El agente y las demás funciones con IA pueden equivocarse. Revisa la información de tu negocio que le das (precios, inventario, políticas) y la configuración de lo que puede hacer. Las cifras que ves en los informes salen de tus datos; la IA solo las redacta.') }}</p>

    <h2>{{ __('7. Planes y pagos') }}</h2>
    <p>{{ __('El servicio se paga por suscripción según el plan elegido. Los precios, los límites y la forma de pago se muestran al contratar. Si no pagas a tiempo, podemos limitar o suspender el servicio después de avisarte.') }}</p>

    <h2>{{ __('8. Tu contenido') }}</h2>
    <p>{{ __('Lo que cargas (textos, imágenes, catálogo, conversaciones) sigue siendo tuyo. Nos das permiso para usarlo solo para prestarte el servicio.') }}</p>

    <h2>{{ __('9. Disponibilidad y responsabilidad') }}</h2>
    <p>{{ __('Trabajamos para que la plataforma esté disponible y segura, con copias de seguridad, pero no podemos garantizar que nunca falle. En la medida que la ley lo permita, no respondemos por ganancias dejadas de percibir ni por daños indirectos, y nuestra responsabilidad total se limita a lo que pagaste en los últimos tres meses.') }}</p>

    <h2>{{ __('10. Terminación') }}</h2>
    <p>{{ __('Puedes cancelar cuando quieras. Antes de cerrar tu espacio de trabajo puedes exportar tus datos. Al cerrarlo, los borramos según la') }} <a href="{{ $pages['privacy'] }}">{{ __('Política de privacidad') }}</a>.</p>

    <h2>{{ __('11. Cambios a estos términos') }}</h2>
    <p>{{ __('Si los cambiamos, publicaremos aquí la versión nueva y, si el cambio es importante, te avisaremos por correo o en el panel. Si sigues usando la plataforma, aceptas los términos nuevos.') }}</p>

    <h2>{{ __('12. Ley aplicable') }}</h2>
    <p>
        @if ($countryName)
            {{ __('Estos términos se rigen por las leyes de :country.', ['country' => $countryName]) }}
        @else
            {{ __('Estos términos se rigen por las leyes del país donde está registrada :company.', ['company' => $company['name']]) }}
        @endif
        @if ($email) {{ __('Si tienes una duda o un reclamo, escríbenos a') }} <a href="mailto:{{ $email }}">{{ $email }}</a>. @endif
    </p>
@endsection
