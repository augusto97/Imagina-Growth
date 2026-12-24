<?php

declare(strict_types=1);

namespace App\Domain\Templates\Data;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Datos de una plantilla Liquid (M08). Las variables que ve quien escribe son
 * en español; `contacto` y `tienda` las arma el renderizador, el resto llega en
 * `vars` desde el flujo o la campaña:
 *
 * - `contacto`: nombre, apellido, ciudad, puntos, nivel (nunca correo ni teléfono completos).
 * - `tienda`: nombre, url, whatsapp, moneda.
 * - `carrito`: items[{nombre, cantidad, precio, imagen, url}], subtotal, moneda, url_restaurar.
 * - `cupon`: codigo, descuento, vence.
 * - `pedido`: numero, total, estado, url_pago, datos_pago (cómo pagar a mano).
 * - `producto` / `recomendaciones`: para_ti, mas_vendidos (listas de productos).
 * - `catalogo`: novedades, en_oferta y categoria_<id> de la tienda (el carrusel del correo, 0.34.0).
 * - `enlaces`: baja, preferencias (los pone el despachador: cada mensaje los suyos).
 * - `campana`: nombre y variante (A/B) de la campaña que envía.
 *
 * `account` (0.77.0) es el número de WhatsApp que envía: cada cuenta de Meta tiene su propia versión aprobada
 * (`WhatsAppSender::version`). Sin él, la enlazada.
 *
 * `withoutCoupon` (0.94.0): el tipo del cupón que a esta persona no se le dio; el mensaje sale sin lo que habla de él (`WithoutCoupon`).
 */
final class RenderContext
{
    public const VARIABLES = ['contacto', 'tienda', 'carrito', 'cupon', 'pedido', 'producto', 'recomendaciones', 'catalogo', 'enlaces', 'campana'];

    /**
     * @param  array<string, mixed>  $vars
     */
    public function __construct(
        public readonly Workspace $workspace,
        public readonly ?Contact $contact,
        public readonly array $vars = [],
        public readonly ?ChannelAccount $account = null,
        public readonly ?string $withoutCoupon = null,
    ) {}
}
