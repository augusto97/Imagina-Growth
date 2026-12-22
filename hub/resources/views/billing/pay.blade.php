{{-- Pagar una factura de la plataforma (0.74.0): sin sesión, con el enlace firmado. Claro y oscuro, sin JavaScript ni cookies. --}}
@php
    $money = fn ($value) => $invoice->currency.' '.number_format((float) $value, $invoice->currency === 'COP' ? 0 : 2, ',', '.');
    $day = fn ($date) => $date?->copy()->locale('es')->isoFormat('D [de] MMMM [de] YYYY');
    $paid = $invoice->status === 'paid';
    $closed = in_array($invoice->status, ['void', 'refunded'], true);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('Factura :number', ['number' => $invoice->number]) }} · {{ $brand->name }}</title>
    <link rel="icon" href="/favicon.ico">
    <style>
        :root { color-scheme: light dark; --fg: #111827; --muted: #6b7280; --bg: #f9fafb; --card: #ffffff; --line: #e5e7eb; --ok: #047857; --ok-bg: #ecfdf5; --warn: #92400e; --warn-bg: #fffbeb; --bad: #b91c1c; --bad-bg: #fef2f2; }
        @media (prefers-color-scheme: dark) { :root { --fg: #f3f4f6; --muted: #9ca3af; --bg: #0b0f17; --card: #111827; --line: #1f2937; --ok: #6ee7b7; --ok-bg: #06281e; --warn: #fcd34d; --warn-bg: #2a1f06; --bad: #fca5a5; --bad-bg: #2b1111; } }
        * { box-sizing: border-box; }
        body { margin: 0; font: 15px/1.55 system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: var(--bg); color: var(--fg); }
        main { max-width: 520px; margin: 0 auto; padding: 32px 16px 48px; }
        .brand { display: flex; align-items: center; gap: 10px; font-weight: 600; margin-bottom: 16px; min-height: 28px; }
        .brand img { height: 28px; width: auto; max-width: 180px; }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 14px; padding: 24px; }
        h1 { font-size: 18px; margin: 0; line-height: 1.3; }
        .amount { font-size: 32px; font-weight: 700; letter-spacing: -.02em; margin: 4px 0 0; font-variant-numeric: tabular-nums; }
        .muted { color: var(--muted); font-size: 13px; margin: 0; }
        ul.lines { list-style: none; margin: 20px 0 0; padding: 0; border-top: 1px solid var(--line); }
        ul.lines li { display: flex; justify-content: space-between; gap: 16px; padding: 12px 0; border-bottom: 1px solid var(--line); }
        ul.lines .num { font-variant-numeric: tabular-nums; white-space: nowrap; }
        .note { border-radius: 10px; padding: 12px 14px; margin: 20px 0 0; font-size: 14px; }
        .ok { background: var(--ok-bg); color: var(--ok); } .warn { background: var(--warn-bg); color: var(--warn); } .bad { background: var(--bad-bg); color: var(--bad); }
        form { margin: 12px 0 0; } .pay { margin-top: 20px; }
        button, a.button { display: flex; align-items: center; justify-content: center; width: 100%; min-height: 48px; border: 1px solid var(--line); border-radius: 10px; padding: 12px 16px; font: inherit; font-weight: 600; cursor: pointer; text-decoration: none; background: var(--card); color: var(--fg); }
        button.first, a.button.first { background: #111827; border-color: #111827; color: #fff; }
        @media (prefers-color-scheme: dark) { button.first, a.button.first { background: #f3f4f6; border-color: #f3f4f6; color: #111827; } }
        button:focus-visible, a:focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }
        .foot { margin-top: 16px; text-align: center; } .foot a { color: var(--muted); }
        @media (max-width: 480px) { main { padding-top: 20px; } .card { padding: 20px; } .amount { font-size: 28px; } }
    </style>
</head>
<body>
<main>
    <div class="brand">
        @if ($brand->logoUrl)<img src="{{ $brand->logoUrl }}" alt="{{ $brand->name }}">@else{{ $brand->name }}@endif
    </div>
    <div class="card">
        <h1>{{ __('Factura :number', ['number' => $invoice->number]) }}</h1>
        <p class="muted">{{ $account->name }} · {{ $invoice->periodText() }}</p>
        <p class="amount">{{ $money($invoice->total) }}</p>
        @if (! $paid && ! $closed && $invoice->due_at)
            <p class="muted">{{ $invoice->status === 'overdue' ? __('Venció el :date', ['date' => $day($invoice->due_at)]) : __('Vence el :date', ['date' => $day($invoice->due_at)]) }}</p>
        @endif

        <ul class="lines">
            @foreach ($invoice->lines as $line)
                <li><span>{{ $line['concept'] }}@if ((float) $line['quantity'] != 1.0) <span class="muted">× {{ rtrim(rtrim(number_format((float) $line['quantity'], 2, ',', '.'), '0'), ',') }}</span>@endif</span><span class="num">{{ $money($line['total']) }}</span></li>
            @endforeach
        </ul>

        @if ($paid)
            <p class="note ok" role="status">{{ __('Esta factura está pagada. ¡Gracias!') }}@if ($invoice->paid_at) {{ __('Pago del :date.', ['date' => $day($invoice->paid_at)]) }}@endif</p>
        @elseif ($closed)
            <p class="note warn" role="status">{{ $invoice->status === 'void' ? __('Esta factura se anuló: no tienes que pagarla.') : __('El pago de esta factura se devolvió.') }}</p>
        @elseif ($retrying)
            <p class="note warn" role="status">{{ __('El cobro automático lo va a intentar de nuevo en los próximos días. Para pagar con otra tarjeta, cambia el medio de pago en «Plan y facturación».') }}</p>
        @else
            @if ($error)
                <p class="note bad" role="alert">{{ $error }}</p>
            @elseif ($pending)
                <p class="note warn" role="status">{{ __('Tu pago está en proceso. Cuando se confirme, la factura queda pagada y te llega el recibo por correo: no pagues otra vez.') }}</p>
            @elseif ($cancelled)
                <p class="note warn" role="status">{{ __('No se hizo ningún cobro. Puedes intentarlo de nuevo.') }}</p>
            @elseif ($rejected !== null)
                <p class="note bad" role="alert">{{ $rejected !== '' ? __('El pago no pasó: :why. Prueba con otro medio de pago.', ['why' => $rejected]) : __('El pago no pasó. Prueba con otro medio de pago.') }}</p>
            @elseif ($returned)
                <p class="note warn" role="status">{{ __('Todavía no vemos el pago. Si ya pagaste, espera unos minutos: te llega el recibo por correo.') }}</p>
            @endif
            <div class="pay">
                @forelse ($options as $option)
                    <form method="post" action="{{ $option['action'] }}">
                        <button type="submit" class="{{ $loop->first ? 'first' : '' }}">{{ __('Pagar con :provider', ['provider' => $option['label']]) }}</button>
                    </form>
                    @if ($option['test'])
                        <p class="muted" style="margin-top: 6px; text-align: center;">{{ __(':provider está en modo de pruebas: no se cobra de verdad.', ['provider' => $option['label']]) }}</p>
                    @endif
                @empty
                    @if ($manual)
                        <a class="button first" href="{{ $manual }}" rel="noopener noreferrer">{{ __('Pagar en línea') }}</a>
                    @else
                        <p class="note warn">{{ __('Esta factura no se puede pagar en línea. Escríbenos y te decimos cómo pagarla.') }}@if ($brand->supportEmail) <a href="mailto:{{ $brand->supportEmail }}">{{ $brand->supportEmail }}</a>@endif</p>
                    @endif
                @endforelse
            </div>
        @endif
    </div>
    <p class="foot muted"><a href="{{ $panel }}">{{ __('Ver mis facturas en el panel') }}</a></p>
</main>
</body>
</html>
