@extends('cases.layout')
@section('title', $expired ? __('Este enlace venció') : __('Este enlace ya no funciona'))
@section('content')
    <div class="card">
        @if ($expired)
            <h1>{{ __('Este enlace venció') }}</h1>
            <p class="muted">{{ __('Dura :days días. Pídele uno nuevo a quien te lo mandó: es un momento.', ['days' => \App\Domain\Sites\Web\InstallLink::DAYS]) }}</p>
        @else
            <h1>{{ __('Este enlace ya no funciona') }}</h1>
            <p class="muted">{{ __('Puede estar incompleto o lo anularon. Pídele uno nuevo a quien te lo mandó.') }}</p>
        @endif
    </div>
@endsection
