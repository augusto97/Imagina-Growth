<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
<meta charset="utf-8">
<title>{{ __('Caso :number', ['number' => $number]) }} · {{ $business }}</title>
<style>
    @page { margin: 40px 44px 54px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 10.5px; line-height: 1.5; color: #1f2937; }
    h1 { font-size: 22px; line-height: 1.2; margin: 0; }
    h2 { font-size: 13px; margin: 22px 0 6px; padding-bottom: 4px; border-bottom: 1px solid #d1d5db; page-break-after: avoid; }
    table { width: 100%; border-collapse: collapse; }
    td { vertical-align: top; padding: 5px 0; }
    .head { border-bottom: 3px solid {{ $color }}; margin-bottom: 14px; }
    .head td { padding: 0 0 12px; }
    .brand { font-size: 14px; font-weight: bold; }
    .right { text-align: right; }
    .muted { color: #4b5563; }
    .small { font-size: 9.5px; }
    .facts td { border-bottom: 1px solid #f3f4f6; }
    .facts td.label { width: 130px; color: #4b5563; padding-right: 10px; }
    .internal { margin: 0 0 14px; padding: 7px 10px; border: 1px solid #b45309; background: #fffbeb; color: #78350f; }
    .answer { padding: 9px 12px; border-left: 3px solid {{ $color }}; background: #f9fafb; }
    .step { padding: 7px 0; border-bottom: 1px solid #f3f4f6; }
    .step .when { width: 150px; color: #4b5563; padding-right: 10px; }
    .step td { padding: 0; }
    .said { margin-top: 3px; }
    .note { padding: 5px 9px; background: #fffbeb; border-left: 3px solid #d97706; }
    .foot { position: fixed; bottom: -34px; left: 0; right: 0; font-size: 9px; color: #6b7280; }
    .page:after { content: counter(page); }
</style>
</head>
<body>
<div class="foot"><table><tr><td>{{ __('Caso :number', ['number' => $number]) }} · {{ $business }}</td><td class="right">{{ __('Página') }} <span class="page"></span></td></tr></table></div>

<table class="head">
    <tr>
        <td>
            @if ($logo)<img src="{{ $logo }}" alt="{{ $business }}" style="max-height: 44px; max-width: 220px;">@else<div class="brand">{{ $business }}</div>@endif
        </td>
        <td class="right">
            <h1>{{ __('Caso :number', ['number' => $number]) }}</h1>
            <div class="muted">{{ $kind }} · {{ $status }}</div>
        </td>
    </tr>
</table>

@if ($notes)
    <div class="internal">{{ __('Con las notas y los nombres del equipo: es para uso interno.') }}</div>
@endif

<table class="facts">
    @foreach ($facts as [$label, $value])
        <tr><td class="label">{{ $label }}</td><td>{{ $value }}</td></tr>
    @endforeach
</table>

<h2>{{ __('Qué pasó') }}</h2>
@if ($subject)<div><strong>{{ $subject }}</strong></div>@endif
<div>{!! nl2br(e((string) $what)) !!}</div>
<div class="muted small">{{ $whose }}</div>

@if ($answer)
    <h2>{{ __('La respuesta') }}</h2>
    <div class="answer">{!! nl2br(e($answer)) !!}</div>
@endif
@if ($cancelled)
    <h2>{{ __('Por qué se anuló') }}</h2>
    <div>{!! nl2br(e($cancelled)) !!}</div>
@endif

@if ($checklist !== [])
    <h2>{{ __('Los pasos') }}</h2>
    <table class="facts">
        @foreach ($checklist as $step)
            <tr><td>{{ $step['label'] }}</td><td class="right">{{ $step['done'] ?? __('Pendiente') }}</td></tr>
        @endforeach
    </table>
@endif

<h2>{{ __('Lo que se hizo') }}</h2>
@foreach ($history as $event)
    <div class="step">
        <table><tr>
            <td class="when">{{ $event['at'] }}</td>
            <td>
                <strong>{{ $event['what'] }}</strong>@if ($event['by'])<span class="muted"> · {{ $event['by'] }}</span>@endif
                @if ($event['text'])<div class="said @if ($event['note']) note @endif">{!! nl2br(e($event['text'])) !!}</div>@endif
                @if ($event['files'] !== [])<div class="muted small">{{ trans_choice('{1} Archivo: :names|[2,*] Archivos: :names', count($event['files']), ['names' => implode(', ', $event['files'])]) }}</div>@endif
                @if ($event['sent'])<div class="muted small">{{ $event['sent'] }}</div>@endif
            </td>
        </tr></table>
    </div>
@endforeach

<p class="muted small" style="margin-top: 20px;">{{ __('Copia sacada el :moment. Las horas son las del negocio (:zone).', ['moment' => rtrim($copy, '.'), 'zone' => $zone]) }}</p>
</body>
</html>
