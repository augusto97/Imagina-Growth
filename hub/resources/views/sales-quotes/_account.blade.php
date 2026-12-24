{{-- La cuenta: la misma al abrir la página y al marcar un opcional (`QuotePage::account`). --}}
<dl class="rows">
    @foreach ($account['rows'] as [$label, $value])
        <div><dt>{{ $label }}</dt><dd class="num">{{ $value }}</dd></div>
    @endforeach
    @if ($account['saved'])<div class="save"><dt>{{ __('Te ahorras') }}</dt><dd class="num">{{ $account['saved'] }}</dd></div>@endif
    <div class="total"><dt>{{ __('Total') }}</dt><dd class="num">{{ $account['total'] }}</dd></div>
    @if ($account['deposit'])
        <div class="plan"><dt>{{ __('Anticipo para empezar') }}</dt><dd class="num"><b>{{ $account['deposit'] }}</b></dd></div>
        <div class="plan"><dt>{{ __('Lo que queda después') }}</dt><dd class="num">{{ $account['balance'] }}</dd></div>
    @endif
</dl>
@if ($account['note'])<p class="muted small">{{ $account['note'] }}</p>@endif
