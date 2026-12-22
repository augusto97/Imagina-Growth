<!DOCTYPE html>
<html lang="es">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ __('Tu enlace para agendar') }}</title></head>
<body style="margin:0;padding:24px;background:#f9fafb;font-family:Inter,system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;color:#111827;">
<div style="max-width:480px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;padding:28px;">
    <p style="margin:0 0 8px;font-size:13px;color:#6b7280;">{{ $business }}</p>
    <h1 style="margin:0 0 12px;font-size:20px;line-height:1.3;">{{ $name !== null ? __('Hola, :name', ['name' => $name]) : __('Tu enlace para agendar') }}</h1>
    <p style="margin:0 0 20px;font-size:15px;line-height:1.55;">{{ __('Con este enlace eliges el día y la hora de tu cita, sin escribir tus datos.') }}</p>
    <p style="margin:0 0 20px;"><a href="{{ $url }}" style="display:inline-block;background:{{ $color }};color:#ffffff;text-decoration:none;font-weight:600;padding:12px 20px;border-radius:8px;">{{ __('Agendar mi cita') }}</a></p>
    <p style="margin:0;font-size:13px;line-height:1.5;color:#6b7280;">{{ __('Es solo para ti: no lo compartas. Sirve hasta el :date.', ['date' => $until]) }}@if ($requested) {{ __('Si no lo pediste, ignora este correo.') }}@endif</p>
</div>
</body>
</html>
