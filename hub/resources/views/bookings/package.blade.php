{{-- Comprar un paquete (0.83.0, `PackagePageController`): qué trae y los mismos datos de una reserva; con el enlace personal no se piden. Funciona sin JavaScript. --}}
@extends('bookings.layout')
@section('title', $package['name'])
@section('content')
    <div class="shell">
        @if ($cover)<div class="cover" style="background-image: url('{{ $cover }}')" role="img" aria-label="{{ $business }}"></div>@endif
        @include('bookings._package-side')

        <section class="pane" aria-labelledby="pane-title">
            <div class="pane-head"><h2 id="pane-title">{{ $who ? __('Confirma tu compra') : __('Tus datos') }}</h2></div>
            @if (isset($errors['form']))<p class="alert" role="alert">@include('bookings._icon', ['name' => 'alert']){{ $errors['form'] }}</p>@endif
            @if (count($errors) > 0 && ! isset($errors['form']))<p class="alert" role="alert" tabindex="-1" id="form-errors">@include('bookings._icon', ['name' => 'alert']){{ __('Revisa los campos marcados.') }}</p>@endif
            <form method="post" action="{{ $action }}" class="form" novalidate data-once>
                @foreach ($carry as [$name, $value])
                    @if ($name !== 'vista')<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endif
                @endforeach
                <input type="hidden" name="t" value="{{ $stamp }}">
                <input type="hidden" name="client_id" value="{{ $clientId }}">
                <div class="sr" aria-hidden="true"><label for="website">{{ __('No llenes este campo') }}</label><input type="text" id="website" name="website" tabindex="-1" autocomplete="off"></div>

                @include('bookings._person', ['whoText' => __('El paquete queda a nombre de :who.', ['who' => $who])])
                @include('bookings._consents')

                @if ($settings['policy'])<p class="policy">{{ $settings['policy'] }}</p>@endif

                <div class="submit">
                    <button type="submit" class="block" data-busy="{{ __('Un momento…') }}" @disabled($preview)>{{ __('Continuar al pago') }}</button>
                    <p class="note">@include('bookings._icon', ['name' => 'calendar'])<span>{{ $who ? __('Apenas entre el pago puedes agendar la primera.') : __('Apenas entre el pago te mandamos un enlace para agendar cada sesión sin volver a escribir tus datos.') }}</span></p>
                </div>
            </form>
            @include('bookings._ask')
        </section>
    </div>
@endsection
@section('scripts')
    @include('bookings._script')
@endsection
