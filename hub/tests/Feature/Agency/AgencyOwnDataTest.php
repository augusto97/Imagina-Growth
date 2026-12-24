<?php

use App\Domain\Agency\Portable\OwnData;
use App\Domain\Agency\Portable\OwnValues;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;
use Tests\Feature\Agency\AgencyWorld;

/*
 * 0.94.0, docs/diseno/para-la-agencia.md §2: lo que es de cada negocio no viaja nunca. Al salir queda una marca que se entiende; al llegar,
 * la marca se llena con lo de quien la recibe, así que volver a exportar da lo mismo en los dos.
 */

function agrOwnBusiness(Workspace $ws, string $host, string $color, array $profile = []): OwnData
{
    $ws->forceFill(['settings' => ['business_profile' => $profile + ['name' => $ws->name, 'address' => 'Calle 14 #20-35, Medellín', 'contact' => 'hola@'.$host, 'whatsapp' => '+57 300 123 4567']],
        'brand_kit' => ['color' => $color]])->save();
    Site::query()->create(['workspace_id' => $ws->id, 'platform' => 'woocommerce', 'name' => $ws->name, 'url' => 'https://'.$host, 'host' => $host, 'domains' => [$host, 'www.'.$host],
        'public_key' => 'igr_pk_'.Str::random(20), 'secret' => Str::random(40), 'status' => 'connected']);
    BookingStaff::query()->create(['workspace_id' => $ws->id, 'name' => 'Rosa Medina', 'timezone' => 'America/Bogota', 'active' => true]);

    return OwnData::of($ws->refresh());
}

beforeEach(function () {
    $this->w = AgencyWorld::make($this);
    $this->pinturas = agrOwnBusiness($this->w->a, 'pinturasla14.com', '#C81E1E');
    $this->cafe = agrOwnBusiness($this->w->b, 'cafesierra.co', '#0F766E', ['address' => 'Carrera 7 #45-10, Bogotá', 'contact' => 'hola@cafesierra.co', 'whatsapp' => '+57 311 765 4321']);
});

it('deja una marca que se entiende donde había algo del negocio', function (string $text, string $expected) {
    expect($this->pinturas->neutral($text))->toBe($expected);
})->with([
    'su nombre' => ['Hola, soy de Pinturas La 14', 'Hola, soy de [negocio]'],
    'el teléfono' => ['Escríbenos al +57 300 123 4567 y te ayudamos', 'Escríbenos al [teléfono] y te ayudamos'],
    'el correo' => ['O a ventas@pinturasla14.com.', 'O a [correo].'],
    'su sitio' => ['Mira todo en https://pinturasla14.com/ cuando quieras', 'Mira todo en [sitio] cuando quieras'],
    'un enlace' => ['Compra en https://www.pinturasla14.com/ofertas?x=1.', 'Compra en [enlace].'],
    'su WhatsApp' => ['Aquí: https://wa.me/573001234567?text=Hola', 'Aquí: [enlace]'],
    'el precio' => ['El galón vale $85.000 y el envío 12.000 pesos', 'El galón vale [precio] y el envío [precio]'],
    'el horario' => ['Atendemos de lunes a viernes de 8:00 a. m. a 6:00 p. m. y sábados de 9 a 13:00', 'Atendemos [horario] y [horario]'],
    'la dirección' => ['Estamos en la Calle 14 #20-35, Medellín', 'Estamos en la [dirección]'],
    'otra dirección que no está en la ficha' => ['La otra sede queda en la Cra. 15 No. 93A-60, local 5, y abre igual', 'La otra sede queda en la [dirección], y abre igual'],
    'una dirección de México' => ['Visítanos en Av. Insurgentes Sur 1602, piso 3.', 'Visítanos en [dirección].'],
    'una esquina' => ['Estamos en la Calle 85 con Carrera 15', 'Estamos en la [dirección]'],
    'alguien del equipo' => ['Pregunta por Rosa Medina', 'Pregunta por [persona]'],
    'el color' => ['background:#c81e1e', 'background:[color]'],
]);

it('no toca lo que no es de nadie', function (string $text) {
    expect($this->pinturas->neutral($text))->toBe($text);
})->with([
    'las variables' => ['Hola {{ contacto.nombre }}, tu pedido {{ pedido.numero }} por {{ pedido.total | money }} va en camino'],
    'un enlace con su variable' => ['https://wa.me/{{ tienda.whatsapp }}?text=Hola'],
    'un porcentaje cualquiera' => ['El 90 % de nuestros clientes vuelve'],
    'una cantidad' => ['Te respondemos en 5 minutos, 24 horas al día, y tenemos 1.232.100 clientes'],
    'una fecha' => ['2026-12-24T10:00:00Z'],
    'el negro y el blanco' => ['color:#000000;background:#FFFFFF'],
    'un evento' => ['order_completed'],
    'los días sueltos' => ['Tu cita es el martes'],
    'una calle sin número' => ['Llevamos el pedido hasta la calle principal de tu barrio en 2 horas'],
    'un televisor' => ['El TV 50 con 2 controles llega en 3 días'],
]);

it('la promesa de un descuento va con el de la pieza', function () {
    $own = $this->pinturas->withDiscounts(['PINTA10'], [10]);
    expect($own->neutral('Usa PINTA10 y llévate 10 % en tu primera compra'))->toBe('Usa [cupón] y llévate [descuento] en tu primera compra')
        ->and($own->neutral('El 100% es algodón'))->toBe('El 100% es algodón');
});

it('en un correo cambia sus direcciones, sus imágenes y su color, y deja lo que no es de nadie', function () {
    $html = '<html xmlns="http://www.w3.org/1999/xhtml"><head><style>.b{background:#C81E1E;background-image:url(https://pinturasla14.com/f.png)}</style></head>'
        .'<body><a href="https://pinturasla14.com/ofertas" style="color:#C81E1E">Ver en Pinturas La 14</a><img src="https://pinturasla14.com/logo.png" alt="Pinturas La 14"><p>Desde $20.000</p></body></html>';
    expect($this->pinturas->neutral($html))->toBe('<html xmlns="http://www.w3.org/1999/xhtml"><head><style>.b{background:[color];background-image:url([imagen])}</style></head>'
        .'<body><a href="[enlace]" style="color:[color]">Ver en [negocio]</a><img src="[imagen]" alt="[negocio]"><p>Desde [precio]</p></body></html>');
});

it('al llegar se llena con lo de quien la recibe y volver a exportar da lo mismo', function () {
    $real = ['title' => 'Bienvenido a Pinturas La 14', 'text' => 'Mira https://pinturasla14.com o escríbenos al +57 300 123 4567', 'design' => ['accent' => '#C81E1E', 'accent_text' => '#FFFFFF']];
    $portable = $this->pinturas->neutral($real);
    expect($portable)->toBe(['title' => 'Bienvenido a [negocio]', 'text' => 'Mira [sitio] o escríbenos al [teléfono]', 'design' => ['accent' => '[color]', 'accent_text' => '[color-texto]']]);
    $was = new OwnValues;
    $arrived = $this->cafe->fill($portable, $was);
    expect($arrived)->toBe(['title' => 'Bienvenido a Café Sierra', 'text' => 'Mira https://cafesierra.co o escríbenos al +57 311 765 4321', 'design' => ['accent' => '#0F766E', 'accent_text' => '#FFFFFF']])
        ->and($was->missing)->toBe([])
        ->and($this->cafe->neutral($arrived))->toBe($portable);
});

it('lo que ese cliente ya tenía en el mismo lugar se queda, y lo que no se sabe se dice', function () {
    $new = $this->pinturas->neutral('Desde $85.000. Compra en https://pinturasla14.com/ofertas y pregunta por Rosa Medina');
    $old = 'Desde $12.000 en https://cafesierra.co/cafes';
    $was = $this->cafe->values($old)->expect($new);
    expect($this->cafe->fill($new, $was))->toBe('Desde $12.000. Compra en https://cafesierra.co/cafes y pregunta por [persona]')
        ->and($was->missing)->toBe([OwnData::PERSON => 1]);
    // Un enlace solo, sin con qué llenarlo, queda vacío: nunca un botón que lleve a «[enlace]».
    $none = new OwnValues;
    expect($this->cafe->fill(['cta' => 'Ver', 'url' => '[enlace]'], $none))->toBe(['cta' => 'Ver', 'url' => ''])->and($none->missing)->toBe([OwnData::LINK => 1]);
});
