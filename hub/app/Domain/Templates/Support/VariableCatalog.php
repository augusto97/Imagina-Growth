<?php

declare(strict_types=1);

namespace App\Domain\Templates\Support;

use App\Domain\Templates\Liquid\TemplateFilters;
use App\Domain\Templates\Rendering\SampleData;
use App\Domain\Templates\Rendering\TemplateVariables;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Variables para el selector del editor (modulos.md M08). Cada una trae su
 * expresión Liquid lista para insertar y un ejemplo. `phase` marca las que se
 * llenan cuando llegue su módulo. Los ejemplos salen de `SampleData` con el país,
 * la moneda y el idioma del espacio de trabajo (sin él, los de Colombia). Los del negocio (nombre, dirección de
 * la tienda, WhatsApp, dirección física y contacto) son los suyos cuando los tiene (0.59.0), los mismos que pone la
 * vista previa: antes la ficha decía «Pinturas La 14» y la vista previa, el nombre del negocio.
 */
final class VariableCatalog
{
    /** @return list<array{key: string, label: string, items: list<array{expr: string, label: string, example: string, phase?: int}>}> */
    public static function groups(?Workspace $workspace = null): array
    {
        $country = (string) ($workspace?->country ?: 'CO');
        $currency = (string) ($workspace?->currency ?: 'COP');
        $locale = str_replace('-', '_', (string) ($workspace?->locale ?: 'es_CO'));
        $place = SampleData::country($country);
        $price = SampleData::prices($country, $currency);
        $money = fn (int $amount): string => TemplateFilters::money($amount, $currency, $locale);
        $store = $workspace !== null ? TemplateVariables::store($workspace) : [];
        $own = fn (string $key, string $sample): string => ($value = (string) ($store[$key] ?? '')) !== '' ? $value : $sample;
        $url = $own('url', $place['url']);
        $host = (string) parse_url($url, PHP_URL_HOST);

        return [
            ['key' => 'contacto', 'label' => __('Contacto'), 'items' => [
                ['expr' => "{{ contacto.nombre | default: 'hola' }}", 'label' => __('Nombre (con respaldo)'), 'example' => 'Laura'],
                ['expr' => '{{ contacto.apellido }}', 'label' => __('Apellido'), 'example' => 'Gómez'],
                ['expr' => '{{ contacto.ciudad }}', 'label' => __('Ciudad'), 'example' => $place['ciudad']],
                ['expr' => '{{ contacto.pedidos }}', 'label' => __('Pedidos'), 'example' => '3'],
                ['expr' => '{{ contacto.puntos }}', 'label' => __('Puntos'), 'example' => '1250', 'phase' => 3],
                ['expr' => '{{ contacto.nivel }}', 'label' => __('Nivel VIP'), 'example' => 'Oro', 'phase' => 3],
            ]],
            ['key' => 'tienda', 'label' => __('Tienda'), 'items' => [
                ['expr' => '{{ tienda.nombre }}', 'label' => __('Nombre del negocio'), 'example' => $own('nombre', $place['negocio'])],
                ['expr' => '{{ tienda.url }}', 'label' => __('Dirección de la tienda'), 'example' => $url],
                ['expr' => '{{ tienda.whatsapp_url }}', 'label' => __('Enlace de WhatsApp'), 'example' => $own('whatsapp_url', 'https://wa.me/'.$place['whatsapp'])],
                ['expr' => '{{ tienda.direccion }}', 'label' => __('Dirección física'), 'example' => $own('direccion', $place['direccion'])],
                ['expr' => '{{ tienda.contacto }}', 'label' => __('Contacto del negocio'), 'example' => $own('contacto', $place['contacto'])],
            ]],
            ['key' => 'carrito', 'label' => __('Carrito'), 'items' => [
                ['expr' => '{{ carrito.subtotal | moneda }}', 'label' => __('Subtotal'), 'example' => $money(2 * $price['pintura'] + $price['rodillo'])],
                ['expr' => '{{ carrito.cantidad_items }}', 'label' => __('Cantidad de productos'), 'example' => '3'],
                ['expr' => '{{ carrito.url_restaurar }}', 'label' => __('Enlace para recuperar el carrito'), 'example' => $url.'/?igr_cart=…'],
                ['expr' => "{% for item in carrito.items %}{{ item.nombre }} × {{ item.cantidad }}\n{% endfor %}", 'label' => __('Lista de productos'), 'example' => 'Pintura Azul × 2'],
            ]],
            ['key' => 'cupon', 'label' => __('Cupón'), 'items' => [
                ['expr' => '{{ cupon.codigo }}', 'label' => __('Código'), 'example' => 'VUELVE-7K2Q9XAB'],
                ['expr' => '{{ cupon.descuento }}', 'label' => __('Descuento'), 'example' => '10%'],
                ['expr' => '{{ cupon.vence | fecha }}', 'label' => __('Vence'), 'example' => '25 de noviembre de 2026'],
            ]],
            ['key' => 'pedido', 'label' => __('Pedido'), 'items' => [
                ['expr' => '{{ pedido.numero }}', 'label' => __('Número'), 'example' => '10620'],
                ['expr' => '{{ pedido.total | moneda }}', 'label' => __('Total'), 'example' => $money(2 * $price['pintura'] + $price['rodillo'])],
                ['expr' => '{{ pedido.url_pago }}', 'label' => __('Enlace de pago'), 'example' => $url.'/pagar/10620'],
                ['expr' => '{{ pedido.datos_pago }}', 'label' => __('Datos para transferir'), 'example' => $place['datos_pago']],
                ['expr' => '{{ pedido.metodo_pago }}', 'label' => __('Medio de pago'), 'example' => $place['metodo_pago']],
            ]],
            ['key' => 'producto', 'label' => __('Producto'), 'items' => [
                ['expr' => '{{ producto.nombre }}', 'label' => __('Nombre'), 'example' => 'Pintura Azul Cielo'],
                ['expr' => '{{ producto.precio | moneda }}', 'label' => __('Precio'), 'example' => $money($price['oferta'])],
                ['expr' => '{{ producto.url }}', 'label' => __('Enlace'), 'example' => $url.'/producto/pintura-azul'],
            ]],
            // El envío del pedido (flujo 37, 0.49.0).
            ['key' => 'envio', 'label' => __('Envío'), 'items' => [
                ['expr' => '{{ envio.estado }}', 'label' => __('Estado del envío'), 'example' => __('Despachado')],
                ['expr' => "{{ envio.transportadora | default: 'la transportadora' }}", 'label' => __('Transportadora'), 'example' => 'Servientrega'],
                ['expr' => '{{ envio.guia }}', 'label' => __('Número de guía'), 'example' => '2154876932'],
                ['expr' => '{{ envio.url }}', 'label' => __('Página del envío'), 'example' => $url.'/envio/…'],
                ['expr' => '{{ envio.url_transportadora }}', 'label' => __('Seguimiento en la transportadora'), 'example' => 'https://www.servientrega.com/…'],
                ['expr' => '{{ envio.novedad }}', 'label' => __('Novedad'), 'example' => __('Dirección incompleta')],
            ]],
            ['key' => 'recomendaciones', 'label' => __('Recomendaciones'), 'items' => [
                ['expr' => "{% for p in recomendaciones.para_ti limit: 3 %}{{ p.nombre }} — {{ p.precio | moneda }}\n{% endfor %}", 'label' => __('Para ti (3)'), 'example' => 'Rodillo profesional — '.$money($price['rodillo'])],
                ['expr' => "{% for p in recomendaciones.mas_vendidos limit: 3 %}{{ p.nombre }}\n{% endfor %}", 'label' => __('Más vendidos (3)'), 'example' => 'Pintura Blanca 1 galón'],
            ]],
            // El catálogo de la tienda al enviar (el carrusel del correo, 0.34.0): igual para todos los destinatarios.
            ['key' => 'catalogo', 'label' => __('Catálogo de la tienda'), 'items' => [
                ['expr' => "{% for p in catalogo.novedades limit: 4 %}{{ p.nombre }} — {{ p.precio | moneda }}\n{% endfor %}", 'label' => __('Novedades (4)'), 'example' => 'Pintura Azul Cielo — '.$money($price['oferta'])],
                ['expr' => "{% for p in catalogo.en_oferta limit: 4 %}{{ p.nombre }} — {{ p.precio | moneda }}\n{% endfor %}", 'label' => __('En oferta (4)'), 'example' => 'Rodillo profesional — '.$money($price['rodillo'])],
            ]],
            ['key' => 'cita', 'label' => __('Cita'), 'items' => [
                ['expr' => '{{ cita.servicio }}', 'label' => __('Servicio'), 'example' => 'Valoración inicial', 'phase' => 5],
                ['expr' => '{{ cita.fecha }}', 'label' => __('Fecha'), 'example' => 'jueves 3 de diciembre', 'phase' => 5],
                ['expr' => '{{ cita.hora }}', 'label' => __('Hora'), 'example' => '10:30 am', 'phase' => 5],
                ['expr' => '{{ cita.lugar }}', 'label' => __('Lugar'), 'example' => __('presencial'), 'phase' => 5],
                ['expr' => '{{ cita.enlace }}', 'label' => __('Enlace para reprogramar o cancelar'), 'example' => $url.'/cita/…', 'phase' => 5],
                ['expr' => '{{ cita.reunion }}', 'label' => __('Enlace de la reunión (Meet o Teams)'), 'example' => 'https://meet.google.com/abc-defg-hij', 'phase' => 5],
                // Con un anticipo (0.82.0). Vacía si no debe nada: con el valor de respaldo sirve en una plantilla de WhatsApp,
                // que no acepta variables vacías. Se paga en el enlace de la cita.
                ['expr' => "{{ cita.saldo | moneda | default: '\$0' }}", 'label' => __('Lo que falta por pagar ($0 si no debe nada)'), 'example' => $money($price['pintura']), 'phase' => 5],
                // Con un paquete de sesiones (0.83.0): la frase completa, porque sin paquete no hay nada que decir. Con el respaldo sirve en
                // una plantilla de WhatsApp.
                ['expr' => "{{ cita.paquete | default: '".__('Te esperamos.')."' }}", 'label' => __('Qué sesión de su paquete es (o «Te esperamos.»)'), 'example' => __('Es la 4 de 10 de tu paquete.'), 'phase' => 5],
            ]],
            // En las automatizaciones de un paquete de sesiones (0.83.0).
            ['key' => 'paquete', 'label' => __('Paquete de sesiones'), 'items' => [
                ['expr' => "{{ paquete.nombre | default: 'tu paquete' }}", 'label' => __('Nombre del paquete'), 'example' => '10 clases de yoga', 'phase' => 5],
                ['expr' => '{{ paquete.sesiones }}', 'label' => __('Cuántas sesiones trae'), 'example' => '10', 'phase' => 5],
                ['expr' => '{{ paquete.quedan }}', 'label' => __('Cuántas le quedan'), 'example' => '1', 'phase' => 5],
                ['expr' => "{{ paquete.vence | default: '".__('sin fecha límite')."' }}", 'label' => __('Hasta cuándo le sirve (o «sin fecha límite»)'), 'example' => '21 de marzo', 'phase' => 5],
            ]],
            ['key' => 'lead', 'label' => __('Lead'), 'items' => [
                ['expr' => "{{ lead.servicio | default: 'tu solicitud' }}", 'label' => __('Lo que pidió'), 'example' => 'Valoración inicial', 'phase' => 5],
                ['expr' => '{{ lead.etapa }}', 'label' => __('Etapa'), 'example' => 'Contactado', 'phase' => 5],
            ]],
            ['key' => 'cotizacion', 'label' => __('Cotización'), 'items' => [
                ['expr' => "{{ cotizacion.servicio | default: 'tu cotización' }}", 'label' => __('Qué se cotizó'), 'example' => 'Plan de tratamiento', 'phase' => 5],
                ['expr' => '{{ cotizacion.valor | moneda }}', 'label' => __('Valor'), 'example' => $money(15 * $price['pintura']), 'phase' => 5],
                // El enlace, de una mandada por el chat (0.92.0) o del cotizador (0.78.0). Pasar un lead a «Propuesta» no tiene ninguno.
                ['expr' => '{{ cotizacion.enlace }}', 'label' => __('Enlace para verla'), 'example' => $url.'/cotizacion/…', 'phase' => 5],
                ['expr' => '{{ cotizacion.numero }}', 'label' => __('Número de la cotización'), 'example' => '1042', 'phase' => 5],
                ['expr' => '{{ cotizacion.vence }}', 'label' => __('Hasta cuándo vale'), 'example' => '19 de enero', 'phase' => 5],
                ['expr' => '{{ cotizacion.rango }}', 'label' => __('Rango del cotizador'), 'example' => $money(14 * $price['pintura']).' – '.$money(16 * $price['pintura']), 'phase' => 5],
            ]],
            // En las automatizaciones de un cobro por enlace (0.80.0).
            ['key' => 'cobro', 'label' => __('Cobro por enlace'), 'items' => [
                ['expr' => "{{ cobro.concepto | default: 'tu compra' }}", 'label' => __('Qué se cobró'), 'example' => 'Consulta inicial', 'phase' => 5],
                ['expr' => '{{ cobro.valor | moneda }}', 'label' => __('Valor'), 'example' => $money($price['pintura']), 'phase' => 5],
                ['expr' => '{{ cobro.enlace }}', 'label' => __('Enlace para pagarlo (si sigue sin pagar)'), 'example' => $url.'/pagar/…', 'phase' => 5],
            ]],
            // En las automatizaciones de una suscripción de la tienda (0.93.0). Sin fecha si está en pausa o cancelada.
            ['key' => 'suscripcion', 'label' => __('Suscripción'), 'items' => [
                ['expr' => "{{ suscripcion.fecha | default: '".__('pronto')."' }}", 'label' => __('Cuándo se le cobra otra vez'), 'example' => '29 de diciembre', 'phase' => 5],
                ['expr' => '{{ suscripcion.valor | moneda }}', 'label' => __('Cuánto se le cobra'), 'example' => $money($price['pintura']), 'phase' => 5],
            ]],
            // En las novedades y las automatizaciones de un caso (0.91.0). Ninguna queda vacía: sirven en una plantilla de WhatsApp.
            ['key' => 'caso', 'label' => __('Caso'), 'items' => [
                ['expr' => '{{ caso.numero }}', 'label' => __('Número del caso'), 'example' => '1042'],
                ['expr' => '{{ caso.novedad }}', 'label' => __('Qué pasó, en pocas palabras'), 'example' => __('ya tiene respuesta')],
                ['expr' => '{{ caso.fecha }}', 'label' => __('Hasta cuándo se le responde'), 'example' => '19 de enero'],
                ['expr' => '{{ caso.enlace }}', 'label' => __('Página del caso'), 'example' => $url.'/caso/…'],
            ]],
            ['key' => 'evento', 'label' => __('Evento'), 'items' => [
                ['expr' => "{{ evento.nombre | default: 'nuestro evento' }}", 'label' => __('Nombre del evento'), 'example' => 'Charla abierta', 'phase' => 5],
                ['expr' => '{{ evento.fecha }}', 'label' => __('Fecha'), 'example' => 'jueves 3 de diciembre', 'phase' => 5],
                ['expr' => '{{ evento.hora }}', 'label' => __('Hora'), 'example' => '6:00 pm', 'phase' => 5],
                ['expr' => '{{ evento.enlace }}', 'label' => __('Enlace para entrar'), 'example' => $url.'/evento', 'phase' => 5],
            ]],
            ['key' => 'enlaces', 'label' => __('Enlaces'), 'items' => [
                ['expr' => '{{ enlaces.baja }}', 'label' => __('Darse de baja'), 'example' => 'https://go.'.$host.'/u/…'],
                ['expr' => '{{ enlaces.preferencias }}', 'label' => __('Preferencias'), 'example' => 'https://go.'.$host.'/preferencias/…'],
                ['expr' => '{{ enlaces.agendar | default: tienda.url }}', 'label' => __('Página para agendar'), 'example' => $url.'/reservar', 'phase' => 5],
                ['expr' => '{{ enlaces.resena_google | default: tienda.url }}', 'label' => __('Reseña en Google'), 'example' => 'https://g.page/r/…/review', 'phase' => 5],
            ]],
        ];
    }
}
