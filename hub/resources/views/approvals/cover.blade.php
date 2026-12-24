@extends('cases.layout')
@section('title', __('Te piden una aprobación'))
@section('head')
    @include('approvals._og')
@endsection
@section('content')
    <div class="card">
        <h1>{{ __('Te piden una aprobación') }}</h1>
        <p class="muted">{{ __('Ábrela para verla y responder.') }}</p>
        <a class="btn" href="{{ $self }}?ver=1" rel="nofollow">{{ __('Verla') }}</a>
    </div>
@endsection
