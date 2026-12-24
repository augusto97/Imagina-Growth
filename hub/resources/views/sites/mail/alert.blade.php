<x-mail::message :brand="$brand ?? null">
@if ($state === 'address')
# {{ __('¿Es una copia de prueba o cambiaste de dirección?') }}

{{ __('En :address hay un sitio que envía datos con las claves de :site.', ['address' => $data['address'], 'site' => $host]) }}
@if ($data['former'])
{{ __('Es la dirección que tenías antes.') }}
@endif
{{ __('Los guardamos aparte: no cambió nada en tus clientes, productos ni ventas.') }}

{{ __('Responde con un clic:') }}

- **{{ __('Es una copia de prueba.') }}** {{ __('Borramos lo que envió y no recibimos más datos de ahí.') }}
- **{{ __('Cambié de dirección.') }}** {{ __('Seguimos en la dirección nueva y pasamos lo guardado, sin repetir ventas.') }}

{{ __('Guardamos esos datos :days días.', ['days' => (int) config('igr.ingest.held_days')]) }}
@if ($data['alone'])
{{ __('Si en un día no llega nada desde :site, seguimos en la dirección nueva y te avisamos.', ['site' => $host]) }}
@endif
@elseif ($state === 'moved')
# {{ __('Tu sitio ahora está en :address', ['address' => $data['address']]) }}

{{ $data['why'] }} {{ __('Por eso ya seguimos ahí: conserva sus clientes, sus ventas y sus ajustes, y sumamos lo que estaba esperando sin contar nada dos veces.') }}

{{ __('¿Era una copia de prueba? Ábrelo y elige «No, era una copia de prueba»: volvemos a :from y le pedimos otra vez sus pedidos y productos.', ['from' => $data['from']]) }}

{{ __('Si :from vuelve a enviar datos, lo devolvemos sin que hagas nada.', ['from' => $data['from']]) }}
@elseif ($state === 'returned')
# {{ __('Tu sitio sigue en :site', ['site' => $host]) }}

{{ __('Volvió a enviar datos, así que deshicimos el cambio a :address y le pedimos otra vez sus pedidos y productos.', ['address' => $data['address']]) }}

{{ __('Lo que llegue de :address queda aparte. Dinos si es una copia de prueba o si las dos son tu sitio.', ['address' => $data['address']]) }}
@elseif ($state === 'silent')
# {{ __(':site dejó de enviar datos', ['site' => $host]) }}

{{ __('Hace :hours horas que no recibimos nada: ni pedidos, ni clientes, ni formularios. Los mensajes automáticos que dependen de ellos tampoco salen.', ['hours' => $data['hours']]) }}

{{ __('Revisa esto en tu sitio:') }}

- {{ __('Que abra bien.') }}
- {{ __('Que el plugin «:plugin» siga activo.', ['plugin' => 'Imagina Growth Connector']) }}
- {{ __('Si cambiaste de hosting o instalaste un firewall (Wordfence, por ejemplo), que no nos bloquee.') }}

{{ __('Si el plugin sigue activo, guarda lo que pase y lo envía cuando vuelva la conexión.') }}
@elseif ($state === 'back')
# {{ __(':site volvió a enviar datos', ['site' => $host]) }}

{{ __('Ya estamos recibiendo sus datos otra vez. No tienes que hacer nada.') }}
@elseif ($state === 'coupons')
# {{ __(':site no nos deja crear cupones', ['site' => $host]) }}

{{ __('Lo intentamos :count veces seguidas.', ['count' => $data['fails']]) }} {{ \App\Domain\Sites\Alerts\SiteAlerts::couponReason($data['reason']) }}

@if ($data['reason'] === 'blocked')
{{ __('En la pantalla del sitio están la IP que debes permitir y los pasos para Cloudflare y Wordfence.') }}

@endif
{{ __('Seguimos intentando por tres días. Cuando se pueda, cada persona recibe su cupón por el canal que dejó.') }}
@elseif ($state === 'coupon_cap')
# {{ __('«:widget» ya repartió :cap cupones hoy', ['widget' => $data['widget'], 'cap' => $data['cap']]) }}

{{ __('Es el tope de un día. Los siguientes se crean más despacio y les llegan a las personas por el canal que dejaron.') }}

{{ __('Si no esperabas tanto movimiento, revisa el formulario: lo puedes pausar cuando quieras.') }}
@elseif ($state === 'line_gone')
# {{ __(':site ya no tiene el código', ['site' => $host]) }}

{{ __('Lo miramos dos días seguidos y no está en tus páginas. Desde entonces nadie ha visto ahí el chat ni tus formularios.') }}

{{ $data['why'] }}

{{ __('En la pantalla de tu web están los pasos y el código para copiarlo. Al terminar, toca «Ya lo pegué» y te decimos si quedó.') }}
@elseif ($state === 'line_back')
# {{ __(':site ya tiene el código otra vez', ['site' => $host]) }}

{{ __('El chat y tus formularios vuelven a aparecer. No tienes que hacer nada.') }}
@endif

<x-mail::button :url="$url">
{{ match ($state) { 'address', 'returned' => __('Responder'), 'coupon_cap' => __('Ver el formulario'), 'line_gone' => __('Ver los pasos'), default => __('Ver mi sitio') } }}
</x-mail::button>

{{ __('Te avisamos una sola vez por cada cambio. Si ya lo resolviste, ignora este correo.') }}

{{ $brand->name }}
</x-mail::message>
