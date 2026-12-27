{{-- Política de privacidad de la plataforma (0.42.0). Texto de partida [validar con el abogado]: docs/guias-conexiones.md §5. --}}
@extends('legal.layout', ['page' => 'privacy'])

@php
    $law = \App\Domain\Platform\Legal\Support\LegalPages::law($company['country']);
    // El proveedor de los servidores y su país: config/igr.php (`igr.legal.hosting_*`) o Plataforma → Ajustes → Páginas legales.
    $hosting = \App\Domain\Platform\Legal\Support\LegalPages::hosting();
    // El correo que entra (0.96.0): solo se dice si la plataforma ya lo recibe.
    $receives = \App\Domain\Messaging\Email\Reception\Reception::ready();
    $byAmazon = $receives && \App\Domain\Messaging\Email\Reception\Reception::via() === \App\Domain\Messaging\Email\Reception\Reception::AMAZON;
    $updated = \App\Domain\Platform\Legal\Support\LegalPages::privacyUpdated();
    $email = $company['email'];
    $domain = parse_url($pages['privacy'], PHP_URL_HOST);
@endphp

@section('title', __('Política de privacidad'))

@section('content')
    <h1>{{ __('Política de privacidad') }}</h1>
    @if ($company['effective_date'])
        <p class="muted">{{ __('Vigente desde el :date.', ['date' => $company['effective_date']->locale('es')->translatedFormat('j \d\e F \d\e Y')]) }}</p>
    @endif

    <p>{{ __('Esta política explica qué datos personales trata :company cuando usas :brand (el panel en :domain, sus aplicaciones y sus conexiones con Meta, Google y TikTok), para qué los usa, con quién los comparte, cuánto tiempo los guarda y cómo ejerces tus derechos. Se rige por :law.', ['company' => $company['name'], 'brand' => $brand, 'domain' => $domain, 'law' => $law['law']]) }}</p>

    <h2>{{ __('1. Quién es el responsable') }}</h2>
    <p>
        {{ __(':company opera :brand.', ['company' => $company['name'], 'brand' => $brand]) }}
        @if ($company['address']) {{ __('Dirección: :address.', ['address' => $company['address']]) }} @endif
        @if ($email) {{ __('Para todo lo relacionado con tus datos personales escríbenos a') }} <a href="mailto:{{ $email }}">{{ $email }}</a>. @endif
    </p>

    <h2>{{ __('2. Dos papeles distintos') }}</h2>
    <ul>
        <li>{{ __('Somos responsables de los datos de las personas que usan la plataforma: dueños, administradores y equipos de los negocios.') }}</li>
        <li>{{ __('Cada negocio es responsable de los datos de sus propios clientes (contactos, conversaciones, pedidos). Nosotros los tratamos por su cuenta, como encargados, según el contrato de transmisión y encargo que el negocio acepta al crear su espacio de trabajo. Si eres cliente de uno de esos negocios, ejerce tus derechos ante él; si nos escribes, le pasamos tu solicitud.') }}</li>
    </ul>

    <h2>{{ __('3. Qué datos tratamos') }}</h2>
    <ul>
        <li>{{ __('De tu cuenta: nombre, correo, contraseña (guardada con un hash, nunca en claro), la verificación en dos pasos, el idioma y tus preferencias.') }}</li>
        <li>{{ __('Del uso y la seguridad: registros de acceso y de actividad, con la dirección IP guardada con hash o recortada, el navegador y el dispositivo.') }}</li>
        <li>{{ __('De las cuentas que conectas en Meta, Google o TikTok: tu identificador en esa plataforma, tu nombre, los permisos que autorizaste, los identificadores y nombres de las cuentas, páginas, números de WhatsApp o cuentas publicitarias que elegiste, y un token de acceso que guardamos cifrado.') }}</li>
        <li>{{ __('De la facturación: el plan, las facturas y los pagos. Si pagas en línea, los datos de tu tarjeta los escribes en la página de Mercado Pago o PayPal: no los recibimos ni los guardamos.') }}</li>
        <li>{{ __('Por cuenta de cada negocio: sus contactos, los mensajes de WhatsApp, Messenger, Instagram, correo y el chat de su sitio, sus pedidos, la actividad en su sitio y los consentimientos. Los correos, teléfonos y nombres se guardan cifrados.') }}</li>
        @if ($receives)
            <li>{{ __('Si un negocio nos reenvía su correo, el mensaje completo con sus archivos, guardado cifrado. No entramos a su buzón: recibimos solo lo que nos reenvía.') }}</li>
        @endif
    </ul>
    <p>{{ __('No pedimos números de documento de identidad ni datos sensibles.') }}</p>

    <h2>{{ __('4. Para qué los usamos') }}</h2>
    <ul>
        <li>{{ __('Prestar el servicio: tu cuenta, el panel, las conversaciones, las automatizaciones, las campañas y los informes.') }}</li>
        <li>{{ __('Usar las cuentas que conectas, solo para lo que activaste: enviar y recibir mensajes de WhatsApp, Messenger e Instagram; enviar conversiones y audiencias a tus cuentas publicitarias; leer el gasto de tus anuncios y tus clientes potenciales; usar tu calendario para la agenda, y llenar las hojas de Google que elijas.') }}</li>
        <li>{{ __('Proteger la plataforma, prevenir accesos indebidos y fraudes, y cumplir la ley.') }}</li>
        <li>{{ __('Darte soporte y avisarte de cambios, fallas y vencimientos del servicio.') }}</li>
        <li>{{ __('Facturar tu plan.') }}</li>
    </ul>
    <p>{{ __('No vendemos datos personales ni los usamos para nuestra propia publicidad.') }}</p>

    <h2>{{ __('5. Datos de Meta (Facebook, Instagram y WhatsApp)') }}</h2>
    <p>{{ __('Usamos lo que recibimos de Meta solo para las funciones que activas en la plataforma y no lo compartimos con nadie más. Puedes quitar el acceso cuando quieras desde Conexiones en la plataforma o desde la configuración de tu cuenta de Facebook (Configuración y privacidad → Configuración → Integraciones comerciales). Para pedir que borremos esos datos, sigue las instrucciones de') }} <a href="{{ $pages['deletion'] }}">{{ __('Borrado de datos') }}</a>.</p>

    <h2>{{ __('6. Datos de Google') }}</h2>
    <p>{{ __('Si conectas Google, usamos Google Ads y Data Manager (conversiones y audiencias), Google Analytics (medición), Google Calendar (la agenda) y Google Sheets (las hojas que creas o eliges aquí, y ninguna otra) solo para esas funciones. No usamos los datos de las API de Google para publicidad, no los vendemos y ninguna persona los lee, salvo con tu permiso, por seguridad o por ley.') }}</p>
    <p>{{ __('El uso que hace :brand de la información recibida de las API de Google, y su transferencia a cualquier otra app, se ajusta a la', ['brand' => $brand]) }} <a href="https://developers.google.com/terms/api-services-user-data-policy" rel="noopener">{{ __('Política de Datos del Usuario de los Servicios de API de Google') }}</a>{{ __(', incluidos los requisitos de Uso Limitado.') }}</p>

    <h2>{{ __('7. Inteligencia artificial') }}</h2>
    <p>{{ __('Para el agente que atiende los chats, la clasificación de los mensajes y los resúmenes, enviamos a nuestro proveedor de IA (Anthropic) solo el texto necesario para cada respuesta. Según sus términos comerciales, no lo usa para entrenar sus modelos. No usamos los datos de los clientes de los negocios para entrenar modelos propios.') }}</p>

    <h2>{{ __('8. Con quién compartimos datos') }}</h2>
    <p>{{ __('Solo con proveedores que los tratan por nuestra cuenta, con contratos que les exigen confidencialidad y seguridad:') }}</p>
    <ul>
        @if ($hosting['provider'])
            <li>{{ $hosting['country']
                ? __(':provider: los servidores y las copias de seguridad (:country).', ['provider' => $hosting['provider'], 'country' => $hosting['country']])
                : __(':provider: los servidores y las copias de seguridad.', ['provider' => $hosting['provider']]) }}</li>
        @endif
        <li>{{ $byAmazon ? __('Amazon Web Services: el envío de correos y la recepción de los que nos reenvían los negocios (Amazon SES).') : __('Amazon Web Services: el envío de correos (Amazon SES).') }}</li>
        <li>{{ __('Anthropic: la inteligencia artificial.') }}</li>
        <li>{{ __('Cloudflare: la seguridad y la entrega del panel.') }}</li>
        <li>{{ __('Meta, Google y TikTok: solo cuando conectas tus cuentas y para lo que autorizaste.') }}</li>
        <li>{{ __('Mercado Pago y PayPal: los pagos en línea de tu plan, solo si pagas con ellos.') }}</li>
        <li>{{ __('Twilio (SMS), Imagina Whats o Zender: solo si el negocio los usa.') }}</li>
    </ul>
    <p>{{ __('Si conectas Claude, ChatGPT u otro asistente con tu negocio, le entregamos lo que tú le pidas, con los permisos de tu rol: por ejemplo, tus leads con sus notas y sus tareas, un cliente o las cifras de tus ventas. Los correos y los teléfonos van tapados, salvo que tu rol pueda exportarlos. Lo que ese asistente haga con esos datos lo rige lo que aceptaste con él, y puedes desconectarlo cuando quieras.') }}</p>
    <p>{{ __('También los entregamos a una autoridad cuando la ley lo exige.') }}</p>

    <h2>{{ __('9. Transferencia internacional') }}</h2>
    <p>
        @if ($hosting['where']) {{ __('Nuestros servidores y las copias de seguridad están en :where.', ['where' => $hosting['where']]) }} @endif
        {{ __('Algunos de nuestros proveedores están en los Estados Unidos (por ejemplo, Amazon Web Services, Anthropic, Cloudflare, Meta y Google).') }}
        {{ __('Por eso tus datos pueden tratarse fuera de tu país. Solo trabajamos con proveedores que ofrecen protecciones adecuadas para tus datos.') }}
    </p>

    <h2>{{ __('10. Cuánto tiempo los guardamos') }}</h2>
    <ul>
        <li>{{ __('Los datos de tu cuenta, mientras esté activa. Al cerrarla los borramos o anonimizamos, salvo lo que la ley nos obliga a conservar (como las facturas).') }}</li>
        <li>{{ __('Los mensajes de las conversaciones, hasta :days días.', ['days' => number_format($messagesDays, 0, ',', '.')]) }}</li>
        @if ($receives)
            <li>{{ __('Los correos que nos reenvía un negocio y no abren una conversación (boletines, avisos automáticos, spam), :days días.', ['days' => \App\Domain\Messaging\Models\InboundEmail::KEEP_DAYS]) }}</li>
        @endif
        <li>{{ __('Los tokens de las cuentas conectadas, hasta que las desconectas.') }}</li>
        <li>{{ __('Las copias de seguridad van cifradas y se renuevan: lo borrado sale de ellas a medida que vencen.') }}</li>
    </ul>

    <h2>{{ __('11. Seguridad') }}</h2>
    <p>{{ __('Todo viaja cifrado (HTTPS). Los correos, teléfonos, nombres y tokens se guardan cifrados. Hay verificación en dos pasos, permisos por rol, registro de actividad y copias de seguridad cifradas.') }}</p>

    <h2>{{ __('12. Tus derechos') }}</h2>
    <p>{{ __('Tienes derecho a :rights.', ['rights' => $law['rights']]) }}
        @if ($email) {{ __('Para ejercerlos, escríbenos a') }} <a href="mailto:{{ $email }}">{{ $email }}</a> {{ __('con tu nombre, el correo de tu cuenta y lo que pides.') }} @endif
    </p>
    @if ($law['deadlines'])<p>{{ $law['deadlines'] }}</p>@endif
    @if ($law['authority'])<p>{{ $law['authority'] }}</p>@endif

    <h2>{{ __('13. Menores de edad') }}</h2>
    <p>{{ __('La plataforma es para negocios y no está dirigida a menores de 18 años.') }}</p>

    <h2>{{ __('14. Cookies') }}</h2>
    <p>{{ __('El panel usa solo las cookies necesarias para la sesión y la seguridad. Estas páginas no usan cookies.') }}</p>

    <h2>{{ __('15. Cambios') }}</h2>
    <p>{{ __('Si cambiamos esta política, publicaremos aquí la versión nueva y, si el cambio es importante, te avisaremos por correo o en el panel.') }}</p>

    <p class="muted">{{ __('Última actualización: :date.', ['date' => $updated->locale('es')->translatedFormat('j \d\e F \d\e Y')]) }}</p>
@endsection
