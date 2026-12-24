{{-- Preguntar o decir que no. Sin WhatsApp del negocio, cómo encontrarlo con lo que escribió en su perfil. --}}
@if ($question || $reach || $can)
    <section class="card no-print" aria-labelledby="t-hablar">
        <h2 id="t-hablar">{{ $can ? __('¿Quieres hablarlo antes?') : __('¿Tienes una duda?') }}</h2>
        @if ($question)
            <form method="post" action="{{ $base }}/pregunta"><button class="btn quiet">@include('sales-quotes._icon', ['name' => 'chat']){{ in_array($state, ['cancelled', 'expired'], true) ? __('Escribirle a :business', ['business' => $business]) : __('Tengo una pregunta') }}</button></form>
        @elseif ($reach)
            <p>{{ __('Escríbele a :business: :reach', ['business' => $business, 'reach' => $reach]) }}</p>
        @else
            <p>{{ __('Escríbele a :business por donde te mandó este enlace.', ['business' => $business]) }}</p>
        @endif
        @if ($state === 'open')
            <details style="margin-top:8px">
                <summary class="btn quiet">{{ __('No por ahora') }}</summary>
                <form method="post" action="{{ $base }}/ahora-no" data-once>
                    <fieldset class="reasons">
                        <legend>{{ __('¿Nos cuentas por qué? Es opcional.') }}</legend>
                        @foreach ($reasons as $key => $label)<label><input type="radio" name="motivo" value="{{ $key }}">{{ $label }}</label>@endforeach
                    </fieldset>
                    <button class="btn quiet" style="margin-top:10px" data-busy="{{ __('Enviando…') }}">{{ __('Decir que no por ahora') }}</button>
                </form>
            </details>
        @endif
    </section>
@endif
