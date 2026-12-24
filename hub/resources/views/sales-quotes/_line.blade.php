{{-- Un renglón: qué es, cuántos y cuánto. `$l` lo arma `QuotePage::line`. --}}
<span class="what">
    <strong>{{ $l['name'] }}</strong>
    @if ($l['quantity'])<span class="calc num">{{ $l['price'] ? __(':quantity × :price', ['quantity' => $l['quantity'], 'price' => $l['price']]) : $l['quantity'] }}</span>@endif
    @if ($l['detail'])<span class="detail pre">{{ $l['detail'] }}</span>@endif
    @if ($l['saved'])<span class="save">{{ $l['percent'] ? __('Ahorras :amount (:percent)', ['amount' => $l['saved'], 'percent' => $l['percent']]) : __('Ahorras :amount', ['amount' => $l['saved']]) }}</span>@endif
</span>
<span class="cash">
    @if (array_key_exists('change', $l))
        <b class="num">{{ $l['change'] ? '+ '.$l['change'] : __('Sin costo') }}</b>
    @else
        @if ($l['before'])<s class="num"><span class="sr">{{ __('Antes') }} </span>{{ $l['before'] }}</s>@endif
        <b class="num">{{ $l['amount'] ?? __('Sin costo') }}</b>
    @endif
</span>
