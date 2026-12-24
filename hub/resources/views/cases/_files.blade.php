{{--
    Fotos y PDF: `$uploads`, los que ya subieron (`CaseUploads::find`); `$limits` (`CaseFiles::limits`), `$error` y, si hay más de un formulario en la
    página, `$id`. Sin JavaScript se envían con el formulario (`photos[]`, y entre todos caben 20 MB: `post_max_size`); con JavaScript cada uno sube
    solo y aquí queda su clave (`files[]`).
--}}
@php
    $id ??= 'photos';
    $uploads ??= [];
@endphp
<div class="field" data-files data-max="{{ $limits['files'] }}" data-mb="{{ $limits['fileMb'] }}">
    <label for="{{ $id }}">{{ __('Fotos o PDF') }} <span class="opt">{{ __('(opcional)') }}</span></label>
    <div class="drop{{ count($uploads) >= $limits['files'] ? ' full' : '' }}">
        <div class="drop-text">
            @include('cases._icon', ['i' => 'photo'])
            <span><strong aria-hidden="true">{{ __('Agregar fotos o un PDF') }}</strong><span class="hint" id="{{ $id }}-hint">{{ __('Hasta :files archivos de :mb cada uno.', ['files' => $limits['files'], 'mb' => $limits['fileMb']."\u{00A0}MB"]) }}<span class="nojs"> {{ __('Entre todos, hasta :mb.', ['mb' => "20\u{00A0}MB"]) }}</span></span></span>
        </div>
        <input type="file" id="{{ $id }}" name="photos[]" multiple accept="{{ implode(',', $limits['types']) }}" aria-describedby="{{ $id }}-hint {{ $id }}-error">
    </div>
    <ul class="files" aria-label="{{ __('Archivos que agregaste') }}">@foreach ($uploads as $upload)<li>
        <span class="pic" aria-hidden="true">{{ strtoupper(pathinfo($upload['name'], PATHINFO_EXTENSION)) }}</span>
        <span class="name"><b>{{ $upload['name'] }}</b><span>{{ \App\Domain\Cases\Http\Public\CaseFilesField::size($upload['size']) }} · {{ __('Listo') }}</span></span>
        <input type="hidden" name="files[]" value="{{ $upload['key'] }}">
    </li>@endforeach</ul>
    <p class="err" id="{{ $id }}-error" role="alert">{{ $error ?? '' }}</p>
</div>
