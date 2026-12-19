{{-- Vuelta del enlace de aprobación del administrador de Microsoft (0.69.7): sin sesión, sin JavaScript ni cookies. --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $approved ? __('App aprobada') : __('No quedó aprobada') }} · {{ $brand }}</title>
    <link rel="icon" href="/favicon.ico">
    <style>
        :root { color-scheme: light dark; --fg: #111827; --muted: #6b7280; --bg: #f9fafb; --card: #ffffff; --line: #e5e7eb; --ok: #047857; --warn: #b45309; }
        @media (prefers-color-scheme: dark) { :root { --fg: #f3f4f6; --muted: #9ca3af; --bg: #0b0f17; --card: #111827; --line: #1f2937; --ok: #34d399; --warn: #fbbf24; } }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100dvh; display: grid; place-items: center; padding: 24px 16px; font: 15px/1.6 system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: var(--bg); color: var(--fg); }
        main { width: 100%; max-width: 480px; background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 28px; }
        .mark { width: 40px; height: 40px; border-radius: 999px; display: grid; place-items: center; font-size: 20px; font-weight: 700; margin-bottom: 14px; }
        .mark.ok { color: var(--ok); border: 2px solid var(--ok); }
        .mark.warn { color: var(--warn); border: 2px solid var(--warn); }
        h1 { font-size: 20px; line-height: 1.3; margin: 0 0 8px; }
        p { margin: 0 0 10px; }
        .muted { color: var(--muted); font-size: 13px; }
        code { font-size: 13px; }
    </style>
</head>
<body>
<main>
    @if ($approved)
        <div class="mark ok" aria-hidden="true">✓</div>
        <h1>{{ __('Listo: tu empresa aprobó :brand', ['brand' => $brand]) }}</h1>
        <p>{{ __('Las personas de tu organización ya pueden conectar su calendario de Outlook en la agenda sin pedir permiso. Puedes cerrar esta ventana.') }}</p>
    @elseif ($cancelled)
        <div class="mark warn" aria-hidden="true">!</div>
        <h1>{{ __('No se aprobó la app') }}</h1>
        <p>{{ __('Cancelaste la aprobación. Si quieres darla, vuelve a abrir el enlace y elige «Aceptar».') }}</p>
    @else
        <div class="mark warn" aria-hidden="true">!</div>
        <h1>{{ __('No quedó aprobada') }}</h1>
        <p>{{ __('Este enlace lo debe abrir un administrador de Microsoft Entra de tu empresa (administrador global, de aplicaciones en la nube o de aplicaciones) con su cuenta de trabajo.') }}</p>
        @if ($code)
            <p class="muted">{{ __('Código de Microsoft: :code', ['code' => $code]) }}</p>
        @endif
    @endif
    <p class="muted">{{ $brand }}</p>
</main>
</body>
</html>
