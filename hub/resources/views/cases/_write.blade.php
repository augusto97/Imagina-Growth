{{--
    Escribir en un caso: `$action` (`CasePageController::ACTIONS`), `$ask` (qué se pide), `$need` (qué decir si falta) y `$button`. Lo que la persona
    ya había escrito vuelve aunque el caso haya cambiado mientras tanto.
--}}
<form method="post" action="{{ $self }}/{{ $action }}" enctype="multipart/form-data" novalidate data-case-form data-draft="igr-caso:{{ $self }}/{{ $action }}" data-upload="{{ $self }}/archivo" data-texts="{{ json_encode($texts, JSON_UNESCAPED_UNICODE) }}">
    <input type="hidden" name="t" value="{{ $stamp }}">
    <div class="field">
        <label for="{{ $action }}-body">{{ $ask }}</label>
        <textarea id="{{ $action }}-body" name="body" rows="4" maxlength="{{ $maxText }}" data-need="{{ $need }}" @if ($action !== 'otro') data-files-too @endif aria-describedby="{{ $action }}-body-error">{{ $body ?? '' }}</textarea>
        <p class="err" id="{{ $action }}-body-error"></p>
    </div>
    @include('cases._files', ['id' => $action.'-photos', 'error' => null])
    <div class="send">
        <p class="err" data-say role="alert"></p>
        <button type="{{ $preview ? 'button' : 'submit' }}" class="btn" data-send>{{ $button }}</button>
    </div>
</form>
