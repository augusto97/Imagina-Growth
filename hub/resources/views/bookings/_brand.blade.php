{{-- La marca del negocio arriba del resumen: el logo de la página (o el de Tu negocio) o la inicial con el nombre. --}}
<div class="biz">
    @if ($logo)
        <img src="{{ $logo }}" alt="{{ $business }}" referrerpolicy="no-referrer">
    @else
        <span class="mono" aria-hidden="true">{{ $initial }}</span><span class="name">{{ $business }}</span>
    @endif
</div>
