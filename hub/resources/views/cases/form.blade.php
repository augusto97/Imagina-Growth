@extends('cases.layout')
@section('title', ($errors !== [] || $notice ? __('Falta algo').' · ' : '').$title)
@section('head')
    @if ($index)
        <meta name="description" content="{{ $intro ?: __('Escríbele a :business: te da un número, te dice para cuándo te responde y te deja un enlace para ver en qué va.', ['business' => $business]) }}">
        <link rel="canonical" href="{{ $canonical }}">
    @endif
@endsection
@section('style')
    <style>
        form > * + * { margin-top: 22px; }
        .kinds { margin-top: 8px; }
        .kind { position: relative; display: block; margin: 0 0 8px; cursor: pointer; }
        .kind input { position: absolute; top: 14px; left: 14px; width: 24px; height: 24px; margin: 0; accent-color: var(--mark); cursor: pointer; }
        .kind .box { display: block; min-height: 52px; padding: 9px 14px 10px 50px; border: 1.5px solid var(--line); border-radius: 12px; }
        .kind:hover .box { border-color: var(--field); }
        .kind input:checked + .box { border-color: var(--mark); box-shadow: inset 0 0 0 1px var(--mark); }
        .kind .box b { display: block; font-weight: 600; }
        .kind .box span { display: block; color: var(--muted); font-size: 14px; line-height: 1.4; }
        .who .field + .field, .two > .field + .field { margin-top: 16px; }
        .who > .hint { margin-bottom: 14px; }
        .send .btn { width: 100%; }
        .send > * + * { margin-top: 10px; }
        @media (min-width: 620px) {
            .kinds, .two { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); grid-column-gap: 10px; }
            .kind .box { height: 100%; }
            .two > .field + .field { margin-top: 0; }
        }
    </style>
@endsection
@section('content')
    <div class="card">
        <div>
            <h1>{{ $title }}</h1>
            <p class="muted intro text">{{ $intro ?: __('Cuéntanos y te respondemos. Al enviarlo ves tu número, para cuándo tienes respuesta y un enlace para seguirlo.') }}</p>
        </div>

        @if ($errors !== [] || $notice)
            <div class="note {{ $notice ? 'warn' : 'bad' }}" role="alert" id="summary">
                <p>{{ $notice ?: __('Falta algo para poder enviarlo:') }}</p>
                @if ($errors !== [])
                    <ul>
                        @foreach ($errors as $field => $message)
                            <li><a href="#{{ ['kind' => 'kind-1', 'files' => 'photos'][$field] ?? $field }}">{{ $message }}</a></li>
                        @endforeach
                    </ul>
                @endif
                @include('cases._ways', ['ways' => $ways])
            </div>
        @endif

        <form method="post" action="{{ $base }}/pqr" enctype="multipart/form-data" novalidate data-case-form data-draft="igr-pqr:{{ $base }}" data-upload="{{ $base }}/pqr/archivo" data-texts="{{ json_encode($texts, JSON_UNESCAPED_UNICODE) }}">
            <input type="hidden" name="t" value="{{ $stamp }}">
            {{-- Trampa para robots: una persona no ve este campo. Si el navegador lo llena, el formulario vuelve con lo escrito. --}}
            <div class="sr" aria-hidden="true"><label for="website">{{ __('No llenes este campo') }}</label><input type="text" id="website" name="website" tabindex="-1" autocomplete="off"></div>

            <fieldset data-need="{{ __('Elige de qué se trata.') }}" data-error="kind-error">
                <legend>{{ __('¿De qué se trata?') }}</legend>
                <div class="kinds">
                    @foreach ($kinds as $kind)
                        <label class="kind"><input type="radio" name="kind" value="{{ $kind['value'] }}" id="kind-{{ $loop->iteration }}" aria-describedby="kind-error" @checked($picked === $kind['value'])><span class="box"><b>{{ $kind['label'] }}</b><span>{{ $kind['help'] }}</span></span></label>
                    @endforeach
                </div>
                <p class="err" id="kind-error">{{ $errors['kind'] ?? '' }}</p>
            </fieldset>

            <div class="field">
                <label for="what">{{ __('¿Qué pasó?') }}</label>
                <p class="hint" id="what-hint">{{ __('Con tus palabras. Ayuda saber cuándo fue y de qué producto o servicio hablas.') }}</p>
                <textarea id="what" name="what" rows="5" maxlength="{{ $maxText }}" data-need="{{ __('Cuéntanos qué pasó.') }}" aria-required="true" aria-describedby="what-hint what-error" @isset($errors['what']) aria-invalid="true" @endisset>{{ $old['what'] ?? '' }}</textarea>
                <p class="err" id="what-error">{{ $errors['what'] ?? '' }}</p>
            </div>

            @if (! empty($old['firma']))
                {{-- Llega desde un pedido de su cuenta en la tienda: el número lo firmó ella. Si la firma vence antes de enviar, queda el número. --}}
                <input type="hidden" name="firma" value="{{ $old['firma'] }}"><input type="hidden" name="order" value="{{ $old['order'] }}">
                <p class="field">{{ __('Número de pedido') }}: <b>{{ $old['order'] }}</b></p>
            @else
                <div class="field">
                    <label for="order">{{ __('Número de pedido o de factura') }} <span class="opt">{{ __('(opcional)') }}</span></label>
                    <input type="text" id="order" name="order" maxlength="60" value="{{ $old['order'] ?? '' }}" autocomplete="off">
                </div>
            @endif

            @include('cases._files', ['error' => $errors['files'] ?? null])

            <fieldset class="who">
                <legend>{{ __('¿A dónde te respondemos?') }}</legend>
                <p class="hint">{{ $whatsapp ? __('Escribe tu correo o tu WhatsApp: con uno de los dos basta.') : __('Escribe tu correo o tu teléfono: con uno de los dos basta.') }}</p>
                <div class="field">
                    <label for="name">{{ __('Tu nombre') }}</label>
                    <input type="text" id="name" name="name" maxlength="80" value="{{ $old['name'] ?? '' }}" autocomplete="name" data-need="{{ __('Escribe tu nombre.') }}" aria-required="true" aria-describedby="name-error" @isset($errors['name']) aria-invalid="true" @endisset>
                    <p class="err" id="name-error">{{ $errors['name'] ?? '' }}</p>
                </div>
                <div class="field two">
                    <div class="field">
                        <label for="email">{{ __('Tu correo') }}</label>
                        <input type="email" id="email" name="email" maxlength="190" value="{{ $old['email'] ?? '' }}" autocomplete="email" autocapitalize="off" spellcheck="false" data-need="{{ $whatsapp ? __('Escribe tu correo o tu WhatsApp: con uno de los dos basta.') : __('Escribe tu correo o tu teléfono: con uno de los dos basta.') }}" data-or="phone" aria-describedby="email-error" @isset($errors['email']) aria-invalid="true" @endisset>
                        <p class="err" id="email-error">{{ $errors['email'] ?? '' }}</p>
                    </div>
                    <div class="field">
                        <label for="phone">{{ $whatsapp ? __('Tu WhatsApp') : __('Tu teléfono') }}</label>
                        <input type="tel" id="phone" name="phone" maxlength="30" value="{{ $old['phone'] ?? '' }}" autocomplete="tel" aria-describedby="phone-error" @isset($errors['phone']) aria-invalid="true" @endisset>
                        <p class="err" id="phone-error">{{ $errors['phone'] ?? '' }}</p>
                    </div>
                </div>
            </fieldset>

            <div class="send">
                <p class="err" data-say role="alert"></p>
                <button type="{{ $preview ? 'button' : 'submit' }}" class="btn" data-send>{{ __('Enviar') }}</button>
                <p class="muted small">{{ __('Usamos tus datos para responderte.') }} @if ($policyUrl)<a href="{{ $policyUrl }}" target="_blank" rel="noopener noreferrer">{{ __('Política de tratamiento de datos') }}</a>@endif</p>
            </div>
        </form>
    </div>
@endsection
@section('foot')
    @include('cases._foot')
@endsection
@section('scripts')
    @unless ($preview)
        @include('cases._script')
    @endunless
@endsection
