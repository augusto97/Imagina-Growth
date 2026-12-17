<!DOCTYPE html>
<html lang="es-CO">
<head>
    <meta charset="utf-8">
    {{-- viewport-fit=cover: la app pinta su fondo también detrás de las barras del celular (systemBars.ts y el marco de guards.tsx). --}}
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Barras del celular del color del fondo de la app, no de la marca (resources/js/lib/systemBars.ts las cambia con el tema). --}}
    <meta name="theme-color" content="#f9f9fc" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#0e0e12" media="(prefers-color-scheme: dark)">
    <meta name="color-scheme" content="light dark">
    {{-- La marca (Plataforma → Marca o la marca blanca de la agencia): nombre, favicon y colores desde el primer pintado. --}}
    @php($brand = \App\Support\SpaRuntime::brand())
    <title>{{ $brand->name() }}</title>
    <link rel="icon" href="{{ $brand->faviconUrl() }}" id="igr-favicon">
    @if ($brand->touchIconUrl() !== null)
    <link rel="apple-touch-icon" href="{{ $brand->touchIconUrl() }}">
    @endif
    {{-- Configuración del servidor (Reverb, versión y marca): el build de la SPA es el mismo para todas las instalaciones.
         Los guiones en línea llevan el nonce de la petición: la CSP del panel no corre otros (FrameGuard, 0.67.0). --}}
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">window.igrRuntime = @json(\App\Support\SpaRuntime::config($brand));</script>
    {{-- El manifiesto de la app instalada: uno solo y sin color (0.39.0), así la barra de gestos de Android sigue el modo
         del celular. Chrome guarda el color del manifiesto al instalar y no lo cambia con el tema (lib/systemBars.ts). --}}
    <link rel="manifest" href="/inbox.webmanifest">
    {{-- El tema antes del primer pintado: el que eligió la persona (stores/ui.ts) o, si nunca eligió, el de la plataforma. --}}
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">(function(){try{var d=(window.igrRuntime.brand||{}).default_theme||'system',s=(JSON.parse(localStorage.getItem('igr-ui')||'{}')||{}).state||{},t=(s.themeChosen||(s.theme&&s.theme!=='system'))?s.theme:d;if(t==='dark'||(t!=='light'&&window.matchMedia('(prefers-color-scheme: dark)').matches)){document.documentElement.classList.add('dark');}}catch(e){}})();</script>
    {{-- Rendimiento (docs/rendimiento.md §4): la fuente y /api/me se piden en paralelo con el código, no después de que corra. --}}
    @foreach (\App\Support\SpaRuntime::fontPreloads() as $font)
    <link rel="preload" as="font" type="font/woff2" href="{{ $font }}" crossorigin>
    @endforeach
    @auth
    <link rel="preload" as="fetch" href="/api/me" crossorigin>
    @endauth
    @vite(['resources/css/app.css', 'resources/js/main.tsx'])
    {{-- Los colores y las esquinas de la marca (BrandPalette, con AA): después de app.css, con `html:root` y `html.dark`. --}}
    <style id="igr-brand" data-key="{{ $brand->cssKey() }}">{!! $brand->css() !!}</style>
</head>
<body>
    <div id="root"></div>
</body>
</html>
