<!DOCTYPE html>
<html lang="es">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ __('Tu código para el chat de :business', ['business' => $business]) }}</title></head>
<body style="margin:0;padding:24px;background:#f9fafb;font-family:Inter,system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;color:#111827;">
<div style="max-width:480px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;padding:28px;">
    <p style="margin:0 0 8px;font-size:13px;color:#6b7280;">{{ $business }}</p>
    <h1 style="margin:0 0 12px;font-size:20px;line-height:1.3;">{{ __('Tu código para el chat') }}</h1>
    <p style="margin:0 0 20px;font-size:15px;line-height:1.55;">{{ __('Escríbelo en el chat de :business para seguir con lo que preguntaste.', ['business' => $business]) }}</p>
    <p style="margin:0 0 20px;padding:16px;border-radius:8px;background:#f3f4f6;border-left:4px solid {{ $color }};font-size:32px;line-height:1.2;font-weight:700;letter-spacing:6px;font-variant-numeric:tabular-nums;">{{ $code }}</p>
    <p style="margin:0;font-size:13px;line-height:1.5;color:#6b7280;">{{ __('Vence en :minutes minutos. No se lo des a nadie, tampoco por teléfono. Si no lo pediste, ignora este correo: sin el código nadie puede ver tus datos.', ['minutes' => $minutes]) }}</p>
</div>
</body>
</html>
