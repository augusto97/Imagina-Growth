@extends('reviews.layout')
@section('title', __('¡Gracias!'))
@section('sent', '1')
@section('content')
    <h1>{{ __('¡Gracias por tu reseña!') }}</h1>
    @if ($review !== null)
        <p class="muted">
            @if ($published)
                {{ __('Ya está publicada.') }}
            @else
                {{ __('La revisaremos y la publicaremos pronto.') }}
            @endif
        </p>
        @if ($points > 0)
            <p>{{ $published ? __('Sumaste :points puntos.', ['points' => $points]) : __('Tienes :points puntos en camino: se suman cuando la publiquemos.', ['points' => $points]) }}</p>
        @endif
    @endif

    @if ($referral)
        {{-- W7 (0.34.0): invitar a referir con el enlace de la persona, justo cuando está contenta. --}}
        <hr style="border:0;border-top:1px solid var(--line);margin:18px 0">
        <section class="refer" aria-labelledby="refer-title">
            <h2 id="refer-title">{{ __('Regálale a un amigo') }}</h2>
            <p class="muted">{{ __('Tu amigo recibe :friend y tú recibes :reward cuando compre.', ['friend' => $referral['friend_reward'], 'reward' => $referral['referrer_reward']]) }}</p>
            <p style="margin-bottom:8px"><a class="btn block" data-share="whatsapp" href="https://wa.me/?text={{ rawurlencode($referral['share_text']) }}" target="_blank" rel="noopener noreferrer">{{ __('Comparte por WhatsApp') }}</a></p>
            <label class="sr" for="refer-link">{{ __('Tu enlace') }}</label>
            <div style="display:flex;gap:8px">
                <input type="text" id="refer-link" value="{{ $referral['link'] }}" readonly style="flex:1;min-width:0">
                <button type="button" class="btn secondary" data-copy="{{ $referral['link'] }}">{{ __('Copiar enlace') }}</button>
            </div>
            <p class="muted small" role="status" aria-live="polite" id="refer-status" style="margin:6px 0 0"></p>
        </section>
    @endif

    @if ($google)
        <hr style="border:0;border-top:1px solid var(--line);margin:18px 0">
        <h2>{{ __('¿Nos ayudas también en Google?') }}</h2>
        <p class="muted">{{ __('Tu opinión en Google ayuda a que más personas nos encuentren.') }}</p>
        <a class="btn block" href="{{ $google }}" target="_blank" rel="noopener noreferrer">{{ __('Dejar una reseña en Google') }}</a>
    @endif

    @if (count($pending) > 0)
        <hr style="border:0;border-top:1px solid var(--line);margin:18px 0">
        <h2>{{ __('¿Calificas algo más de tu pedido?') }}</h2>
        @foreach ($pending as $p)
            <p style="margin-bottom:8px"><a class="btn secondary block" href="{{ $formUrl }}?p={{ urlencode($p['id']) }}">{{ $p['name'] }}</a></p>
        @endforeach
    @endif
@endsection

@if ($referral)
@section('scripts')
<script>
(function () {
    var url = @json($shareUrl), status = document.getElementById('refer-status');
    function tell(channel) {
        try { navigator.sendBeacon(url, new Blob([JSON.stringify({ channel: channel })], { type: 'text/plain' })); } catch (e) {}
    }
    var wa = document.querySelector('[data-share="whatsapp"]');
    if (wa) wa.addEventListener('click', function () { tell('whatsapp'); });
    var copy = document.querySelector('[data-copy]');
    if (copy) copy.addEventListener('click', function () {
        var link = copy.getAttribute('data-copy') || '';
        var done = function () { status.textContent = @json(__('¡Copiado! Pégalo donde quieras.')); tell('copy'); };
        // Si el navegador no deja copiar, el enlace queda seleccionado y se explica (0.81.0).
        var manual = function () { document.getElementById('refer-link').select(); status.textContent = @json(__('Tu navegador no dejó copiarlo: ya está seleccionado, cópialo a mano.')); };
        if (navigator.clipboard) { navigator.clipboard.writeText(link).then(done, manual); }
        else { manual(); }
    });
})();
</script>
@endsection
@endif
