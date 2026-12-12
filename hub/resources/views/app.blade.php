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
    {{-- Configuración del servidor (Reverb, versión y marca): el build de la SPA es el mismo para todas las instalaciones. --}}
    <script>window.igrRuntime = @json(\App\Support\SpaRuntime::config($brand));</script>
    {{-- El tema antes del primer pintado: el que eligió la persona (stores/ui.ts) o, si nunca eligió, el de la plataforma.
         Y el manifiesto del modo que se ve, en todas las páginas: Chrome pinta la barra de gestos de la app instalada con su
         color y lo revisa al abrirla, que es en Inicio (lib/systemBars.ts, 0.36.2). --}}
    <script>(function(){var k=false;try{var d=(window.igrRuntime.brand||{}).default_theme||'system',s=(JSON.parse(localStorage.getItem('igr-ui')||'{}')||{}).state||{},t=(s.themeChosen||(s.theme&&s.theme!=='system'))?s.theme:d;k=t==='dark'||(t!=='light'&&window.matchMedia('(prefers-color-scheme: dark)').matches);}catch(e){}if(k){document.documentElement.classList.add('dark');}var m=document.createElement('link');m.rel='manifest';m.href=k?'/inbox-dark.webmanifest':'/inbox-light.webmanifest';document.head.appendChild(m);})();</script>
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
