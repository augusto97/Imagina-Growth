@extends('bookings.layout')
@section('title', $service['name'])
@section('content')
    @php
        $text = fn (string $field) => is_string($old[$field] ?? null) ? $old[$field] : '';
        $invalid = fn (string $field) => isset($errors[$field]) ? 'aria-invalid=true aria-describedby='.str_replace('.', '-', $field).'-error' : '';
    @endphp
    <div class="shell">
        @if ($cover)<div class="cover" style="background-image: url('{{ $cover }}')" role="img" aria-label="{{ $business }}"></div>@endif
        @include('bookings._side', $step === 'details' ? ['chosenBox' => ['day' => $chosenDay, 'time' => $chosenTime, 'change' => $changeUrl]] : [])

        <section class="pane" aria-labelledby="pane-title">
            @if ($step === 'pick')
                <div class="pane-head">
                    <h2 id="pane-title">{{ __('Elige el día y la hora') }}</h2>
                    @if (count($staffOptions) > 0)
                        <form method="get" action="{{ $selfUrl }}" class="staff">
                            @foreach ($carry as [$name, $value])
                                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                            @endforeach
                            <input type="hidden" name="mes" value="{{ $monthValue }}">
                            <label for="persona">{{ __('¿Con quién?') }}</label>
                            <select id="persona" name="persona" data-autosubmit>
                                <option value="">{{ __('Con quien esté disponible') }}</option>
                                @foreach ($staffOptions as $id => $name)
                                    <option value="{{ $id }}" @selected($persona === $id)>{{ $name }}</option>
                                @endforeach
                            </select>
                            <noscript><button type="submit" class="secondary">{{ __('Ver horarios') }}</button></noscript>
                        </form>
                    @endif
                </div>
                @if ($settings['intro'])<p class="lead">{{ $settings['intro'] }}</p>@endif
                @if ($packageNote)<p class="info">@include('bookings._icon', ['name' => 'calendar'])<span>{{ $packageNote }}</span></p>@endif
                @if (isset($errors['start']))<p class="alert" role="alert">@include('bookings._icon', ['name' => 'alert']){{ $errors['start'] }}</p>@endif
                @include('bookings._picker')
                @include('bookings._packages')
                @include('bookings._ask')
            @else
                <div class="pane-head"><h2 id="pane-title">{{ $who ? __('Confirma tu cita') : __('Tus datos') }}</h2></div>
                @if (isset($errors['form']))<p class="alert" role="alert">@include('bookings._icon', ['name' => 'alert']){{ $errors['form'] }}</p>@endif
                @if (count($errors) > 0 && ! isset($errors['form']))<p class="alert" role="alert" tabindex="-1" id="form-errors">@include('bookings._icon', ['name' => 'alert']){{ __('Revisa los campos marcados.') }}</p>@endif
                <form method="post" action="{{ $action }}" id="booking-form" class="form" novalidate data-once>
                    @foreach ($carry as [$name, $value])
                        @if ($name !== 'vista')<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endif
                    @endforeach
                    <input type="hidden" name="start" value="{{ $start }}">
                    @if ($persona)<input type="hidden" name="persona" value="{{ $persona }}">@endif
                    <input type="hidden" name="t" value="{{ $stamp }}">
                    <div class="sr" aria-hidden="true"><label for="website">{{ __('No llenes este campo') }}</label><input type="text" id="website" name="website" tabindex="-1" autocomplete="off"></div>

                    @include('bookings._person', ['whoText' => __('La cita queda a nombre de :who.', ['who' => $who])])

                    @foreach ($questions as $q)
                        @php($field = 'answers.'.$q['id'])
                        @php($value = is_string($old['answers'][$q['id']] ?? null) ? $old['answers'][$q['id']] : '')
                        <label class="field" for="q-{{ $q['id'] }}">{{ $q['label'] }}@unless ($q['required']) <span class="opt">({{ __('opcional') }})</span>@endunless</label>
                        @if ($q['type'] === 'textarea')
                            <textarea id="q-{{ $q['id'] }}" name="answers[{{ $q['id'] }}]" maxlength="500" @required($q['required']) {!! $invalid($field) !!}>{{ $value }}</textarea>
                        @elseif ($q['type'] === 'select')
                            <select id="q-{{ $q['id'] }}" name="answers[{{ $q['id'] }}]" @required($q['required']) {!! $invalid($field) !!}>
                                <option value="">{{ __('Elige una opción') }}</option>
                                @foreach ($q['options'] as $option)
                                    <option value="{{ $option }}" @selected($value === $option)>{{ $option }}</option>
                                @endforeach
                            </select>
                        @else
                            <input type="text" id="q-{{ $q['id'] }}" name="answers[{{ $q['id'] }}]" maxlength="500" value="{{ $value }}" @required($q['required']) {!! $invalid($field) !!}>
                        @endif
                        @if (isset($errors[$field]))<p class="error" id="{{ str_replace('.', '-', $field) }}-error">{{ $errors[$field] }}</p>@endif
                    @endforeach

                    @if ($settings['ask_notes'])
                        <label class="field" for="notes">{{ $settings['notes_label'] ?: __('¿Algo que debamos saber?') }} <span class="opt">({{ __('opcional') }})</span></label>
                        <textarea id="notes" name="notes" maxlength="500">{{ $text('notes') }}</textarea>
                    @endif

                    @include('bookings._consents')

                    @if ($settings['policy'])<p class="policy">{{ $settings['policy'] }}</p>@endif

                    <div class="submit">
                        <button type="submit" class="block" data-busy="{{ $payment ? __('Un momento…') : __('Agendando…') }}" @disabled($preview)>{{ $payment ? __('Continuar al pago') : __('Agendar cita') }}</button>
                        @if ($payment)<p class="note">@include('bookings._icon', ['name' => 'clock'])<span>{{ $payment['hold'] }} @if ($payment['split'])<strong>{{ $payment['split'] }}</strong> @endif{{ $payment['refund'] }}</span></p>@endif
                        @if ($packageNote)<p class="note">@include('bookings._icon', ['name' => 'calendar'])<span>{{ __('Usas una sesión de tu paquete.') }} {{ $packageNote }}</span></p>@endif
                        <p class="note">@include('bookings._icon', ['name' => 'shield']){{ __('Te enviamos la confirmación y los recordatorios por WhatsApp o correo. Puedes reprogramar o cancelar desde el enlace que te llega.') }}</p>
                    </div>
                </form>
            @endif
        </section>
    </div>
@endsection
@section('scripts')
    @include('bookings._script')
@endsection
