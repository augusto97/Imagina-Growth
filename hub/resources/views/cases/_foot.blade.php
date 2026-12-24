{{-- El pie: pedir el enlace que se perdió, los datos personales y la autoridad del país (`CaseForm::authority`). --}}
<ul class="noprint">
    @if ($lost ?? true)
        <li><a href="{{ $base }}/pqr/mi-caso">{{ __('¿Ya tienes un caso? Pide tu enlace') }}</a></li>
    @endif
    <li><a href="{{ $dataUrl }}">{{ __('Conocer, corregir o borrar tus datos personales') }}</a></li>
</ul>
@if ($authority)
    <p>{{ __('La autoridad que protege a los consumidores es la :name:', ['name' => $authority['name']]) }} <a href="{{ $authority['url'] }}" target="_blank" rel="noopener noreferrer">{{ parse_url($authority['url'], PHP_URL_HOST) }}</a></p>
@endif
