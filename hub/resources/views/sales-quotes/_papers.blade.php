{{-- La copia en papel: el PDF si lo hay; si no, imprimir (que en el celular también guarda un PDF). --}}
@if ($pdfUrl)
    <p class="links no-print {{ $class }}"><a class="link" href="{{ $pdfUrl }}">@include('sales-quotes._icon', ['name' => 'download']){{ __('Descargar en PDF') }}</a></p>
@else
    <p class="links no-print {{ $class }}" data-print hidden><button type="button" class="link">@include('sales-quotes._icon', ['name' => 'download']){{ __('Imprimir o guardar en PDF') }}</button></p>
@endif
