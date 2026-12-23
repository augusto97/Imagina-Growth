{{-- «Tus datos» (`BookingContactForm`): los pide igual la reserva y la compra de un paquete. Con el enlace personal no se piden: solo se dice a nombre de quién queda. --}}
@php
    $text = fn (string $field) => is_string($old[$field] ?? null) ? $old[$field] : '';
    $invalid = fn (string $field) => isset($errors[$field]) ? 'aria-invalid=true aria-describedby='.str_replace('.', '-', $field).'-error' : '';
    $phoneOptional = ! $settings['require_phone'] && $settings['require_email'];
@endphp
@if ($who)
    <p class="info">@include('bookings._icon', ['name' => 'user'])<span>{{ $whoText }}</span></p>
@else
<label class="field" for="name">{{ __('Nombre') }}</label>
<input type="text" id="name" name="name" autocomplete="name" required maxlength="80" value="{{ $text('name') }}" {!! $invalid('name') !!}>
@if (isset($errors['name']))<p class="error" id="name-error">{{ $errors['name'] }}</p>@endif

<div class="two">
    <div>
        <label class="field" for="phone">{{ __('WhatsApp') }}@if ($phoneOptional) <span class="opt">({{ __('opcional') }})</span>@endif</label>
        <input type="tel" id="phone" name="phone" autocomplete="tel" inputmode="tel" maxlength="30" placeholder="{{ __('Ej.: 300 123 4567') }}" value="{{ $text('phone') }}" {!! $invalid('phone') !!}>
        @if (isset($errors['phone']))<p class="error" id="phone-error">{{ $errors['phone'] }}</p>@endif
    </div>
    @if ($settings['ask_email'] || $settings['require_email'])
        <div>
            <label class="field" for="email">{{ __('Correo') }}@if (! $settings['require_email']) <span class="opt">({{ __('opcional') }})</span>@endif</label>
            <input type="email" id="email" name="email" autocomplete="email" inputmode="email" maxlength="255" placeholder="{{ __('tu@correo.com') }}" value="{{ $text('email') }}" {!! $invalid('email') !!}>
            @if (isset($errors['email']))<p class="error" id="email-error">{{ $errors['email'] }}</p>@endif
        </div>
    @endif
</div>
@endif
