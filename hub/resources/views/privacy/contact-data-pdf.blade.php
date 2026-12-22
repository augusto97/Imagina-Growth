<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>{{ __('Tus datos en :business', ['business' => $business]) }}</title>
<style>
    @page { margin: 36px 40px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 10.5px; line-height: 1.45; color: #1f2937; }
    h1 { font-size: 19px; margin: 0 0 4px; }
    h2 { font-size: 13px; margin: 22px 0 6px; padding-bottom: 4px; border-bottom: 1px solid #d1d5db; }
    .muted { color: #6b7280; }
    table { width: 100%; border-collapse: collapse; }
    th { text-align: left; font-size: 9px; color: #6b7280; padding: 4px 6px 4px 0; border-bottom: 1px solid #e5e7eb; }
    td { vertical-align: top; padding: 5px 6px 5px 0; border-bottom: 1px solid #f3f4f6; word-wrap: break-word; }
    td.label { width: 150px; color: #6b7280; }
    .message { padding: 6px 0; border-bottom: 1px solid #f3f4f6; }
</style>
</head>
<body>
<h1>{{ __('Tus datos en :business', ['business' => $business]) }}</h1>
<p class="muted">{{ $person }} · {{ __('Copia del :date', ['date' => $generated]) }}</p>

<h2>{{ __('Tu perfil') }}</h2>
<table>
    @foreach ($facts as [$label, $value])
        <tr><td class="label">{{ $label }}</td><td>{{ $value }}</td></tr>
    @endforeach
</table>

@foreach ($sections as $section)
    <h2>{{ $section['title'] }}</h2>
    @if ($section['shown'] < $section['total'])
        <p class="muted">{{ __('Aquí van :shown de :total. El archivo técnico los trae todos.', ['shown' => number_format($section['shown'], 0, ',', '.'), 'total' => number_format($section['total'], 0, ',', '.')]) }}</p>
    @endif
    <table>
        <thead><tr>@foreach ($section['head'] as $head)<th>{{ $head }}</th>@endforeach</tr></thead>
        <tbody>
        @foreach ($section['rows'] as $row)
            <tr>@foreach ($row as $cell)<td>{!! nl2br(e($cell)) !!}</td>@endforeach</tr>
        @endforeach
        </tbody>
    </table>
@endforeach

@if ($messages !== [])
    <h2>{{ __('Mensajes') }}</h2>
    @if (count($messages) < $messages_total)
        <p class="muted">{{ __('Aquí van los :shown más recientes de :total. El archivo técnico los trae todos.', ['shown' => number_format(count($messages), 0, ',', '.'), 'total' => number_format($messages_total, 0, ',', '.')]) }}</p>
    @endif
    @foreach ($messages as $message)
        <div class="message"><span class="muted">{{ $message['at'] }} · {{ $message['who'] }}</span><br>{!! nl2br(e($message['text'])) !!}</div>
    @endforeach
@endif

<p class="muted" style="margin-top: 24px;">{{ __('Las notas internas del equipo no se incluyen. Si quieres corregir o borrar algo, escríbele a :business.', ['business' => $business]) }}</p>
</body>
</html>
