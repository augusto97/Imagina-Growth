{{-- El enlace personal (0.79.0): pedirlo (`ask`), «revisa tu correo» (`sent`) o uno que ya no sirve (`gone`). --}}
@extends('bookings.layout')
@section('title', __('Tu enlace para agendar'))
@section('content')
    <div class="shell" style="display:block;min-height:0">
        @if ($step === 'ask')
            <div class="solo">
                @include('bookings._brand')
                <span class="mark">@include('bookings._icon', ['name' => 'calendar'])</span>
                <h1>{{ __('Pide tu enlace para agendar') }}</h1>
                <p class="muted">{{ ! empty($askPackages) ? __('Si tienes un paquete, citas incluidas o un precio especial, te mandamos a tu correo un enlace para agendar con eso.') : __('Si ya eres cliente y tienes citas incluidas o un precio especial, te mandamos a tu correo un enlace para agendar con eso.') }}</p>
                @if ($error)<p class="alert" role="alert" style="text-align:left">@include('bookings._icon', ['name' => 'alert']){{ $error }}</p>@endif
                <form method="post" action="{{ $action }}" class="form" style="margin:0 auto;text-align:left" data-once>
                    <input type="hidden" name="t" value="{{ $stamp }}">
                    <div class="sr" aria-hidden="true"><label for="website">{{ __('No llenes este campo') }}</label><input type="text" id="website" name="website" tabindex="-1" autocomplete="off"></div>
                    <label class="field" for="email">{{ __('Tu correo') }}</label>
                    <input type="email" id="email" name="email" value="{{ $email ?? '' }}" autocomplete="email" inputmode="email" maxlength="255" required placeholder="{{ __('tu@correo.com') }}">
                    <div class="submit"><button type="submit" class="block" data-busy="{{ __('Un momento…') }}" @disabled(! empty($preview))>{{ __('Enviarme el enlace') }}</button></div>
                </form>
                @if ($backUrl)<p style="margin:6px 0 0"><a href="{{ $backUrl }}" class="link">{{ __('Volver a la agenda') }}</a></p>@endif
            </div>
        @elseif ($step === 'sent')
            <div class="solo">
                @include('bookings._brand')
                <span class="mark">@include('bookings._icon', ['name' => 'check'])</span>
                <h1>{{ __('Revisa tu correo') }}</h1>
                <p class="muted">{{ __('Si ese correo tiene acceso, en unos minutos te llega un enlace para agendar.') }}</p>
                <p style="margin:6px 0 0"><a href="{{ $backUrl }}" class="link">{{ __('Volver a la agenda') }}</a></p>
            </div>
        @else
            <div class="solo">
                <span class="mark">@include('bookings._icon', ['name' => 'calendar'])</span>
                <h1>{{ __('Este enlace ya no sirve') }}</h1>
                <p class="muted">{{ __('Pide otro o escríbenos.') }}</p>
                @if ($askUrl)<p style="margin:14px 0 0"><a class="btn" href="{{ $askUrl }}">{{ __('Pedir otro enlace') }}</a></p>@endif
            </div>
        @endif
    </div>
@endsection
@section('scripts')
    @include('bookings._script')
@endsection
