{{-- Las casillas de «Novedades y ofertas», con el texto legal de cada canal; ninguna viene marcada. --}}
@if (count($consents) > 0)
    <div class="consents">
        <p>{{ __('Novedades y ofertas (opcional)') }}</p>
        @foreach ($consents as $c)
            <label class="check">
                <input type="checkbox" name="consent[{{ $c['channel'] }}]" value="1" @checked(! empty($old['consent'][$c['channel']] ?? null))>
                <span>{{ $c['label'] }}</span>
            </label>
        @endforeach
    </div>
@endif
