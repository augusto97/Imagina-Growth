{{--
    Página de error para quien no usa el panel (0.84.0): el cliente de un negocio que abre un enlace desde un mensaje. Sin marca de la
    plataforma (sale también en los dominios de los negocios), sin base de datos, sesión ni archivos compilados, y sin guiones.
    `retry` es el texto del botón que vuelve a abrir la misma página, o la del formulario si falló al enviarlo; sin él no hay botón,
    porque repetir no sirve.
--}}
@php
    $status = isset($exception) && method_exists($exception, 'getStatusCode') ? $exception->getStatusCode() : 500;
    // El motivo que escribió el hub se muestra; el detalle de una falla nuestra, nunca.
    $reason = isset($exception) && $status < 500 ? \App\Support\Http\ErrorTexts::own($exception->getMessage()) : null;
    $from = (string) request()->headers->get('referer');
    $same = request()->isMethod('GET') ? request()->fullUrl() : (parse_url($from, PHP_URL_HOST) === request()->getHost() ? $from : null);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title')</title>
    <style>
        :root { color-scheme: light dark; --bg: #f5f6f9; --card: #fff; --fg: #0f172a; --muted: #5b6474; --line: #e3e7ee; --btn: #0f172a; --btn-fg: #fff; }
        @media (prefers-color-scheme: dark) { :root { --bg: #0b0d12; --card: #14171f; --fg: #f3f4f6; --muted: #a3abba; --line: #262b36; --btn: #f3f4f6; --btn-fg: #0f172a; } }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; min-height: 100dvh; display: grid; place-items: center; padding: 24px 16px; background: var(--bg); color: var(--fg);
            font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; -webkit-text-size-adjust: 100%; }
        main { width: 100%; max-width: 440px; padding: 28px 24px; background: var(--card); border: 1px solid var(--line); border-radius: 18px; }
        h1 { margin: 0 0 8px; font-size: 22px; line-height: 1.25; }
        p { margin: 0; color: var(--muted); }
        a { display: inline-flex; align-items: center; justify-content: center; min-height: 48px; margin-top: 20px; padding: 0 20px; border-radius: 12px;
            background: var(--btn); color: var(--btn-fg); font-weight: 600; text-decoration: none; }
        a:focus-visible { outline: 3px solid var(--muted); outline-offset: 2px; }
        @media (max-width: 480px) { a { width: 100%; } }
    </style>
</head>
<body>
<main>
    <h1>@yield('title')</h1>
    <p>@if ($reason !== null){{ $reason }}@else @yield('body')@endif</p>
    @if ($same !== null && trim($__env->yieldContent('retry')) !== '')
        <a href="{{ $same }}">@yield('retry')</a>
    @endif
</main>
</body>
</html>
