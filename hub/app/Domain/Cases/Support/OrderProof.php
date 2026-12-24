<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Identity\SiteToken;
use App\Domain\Sites\Models\Site;

/**
 * El pedido con el que alguien llega desde «Mi cuenta → Pedidos» de su tienda (0.91.0, docs/api-connector.md §7.1). El botón «Tengo un problema con
 * este pedido» del plugin 0.1.32 abre `/p/{clave}/pqr?tipo=claim&pedido={número}&firma={token}`: el sitio firma, con la cuenta ya abierta, qué
 * pedido es y de quién. Aquí se comprueba, además, que en el hub ese pedido es de esa persona.
 *
 *     {"typ":"order_help","site":"st_…","order_ref":"1234","customer_ref":"wc:77","exp":1798830000}
 *
 * - `order_ref` es el ID del pedido en la tienda; el número que ve la persona sale de aquí (`number`) y manda sobre el `pedido` de la dirección,
 *   que cualquiera puede cambiar.
 * - Los campos no se llaman `order` ni `ref` a propósito: esos son los de los tokens de la encuesta, los puntos y los referidos, y esta firma viaja
 *   en una dirección que se puede compartir.
 * - Si algo no cuadra es null y el formulario se abre igual, con el número escrito y sin unirlo a nadie.
 *
 * Quien tiene la dirección tiene la firma (dura un día): con ella se puede abrir un caso de ese pedido, nunca ver algo de la persona. El formulario
 * no puede mostrar su nombre, su correo ni su teléfono. Corre dentro del contexto del espacio de trabajo.
 */
final class OrderProof
{
    public const TYP = 'order_help';

    /** El nombre del dato en la dirección y en el formulario. */
    public const FIELD = 'firma';

    /** El plugin firma para un día. */
    private const MAX_AGE = 86400 + 600;

    private function __construct(
        public readonly string $orderId,
        public readonly string $number,
        public readonly Contact $contact,
    ) {}

    /** @param  mixed  $token  lo que llegó en `firma` */
    public static function read(?Site $site, mixed $token): ?self
    {
        if ($site === null || ! is_string($token) || $token === '' || strlen($token) > 1000 || ! in_array($site->status, [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED], true)) {
            return null;
        }
        $data = SiteToken::verify($site, $token);
        $ref = $data['customer_ref'] ?? null;
        $external = $data['order_ref'] ?? null;
        if ($data === null || ($data['typ'] ?? null) !== self::TYP || $data['exp'] > time() + self::MAX_AGE
            || ! is_string($external) || $external === '' || ! is_string($ref) || preg_match('/^[a-z]+:[A-Za-z0-9_-]{1,64}$/', $ref) !== 1) {
            return null;
        }
        $order = Order::query()->where('site_id', $site->id)->where('external_id', $external)->first(['id', 'workspace_id', 'external_id', 'number', 'contact_id', 'customer_ref']);
        if ($order === null) {
            return null; // la tienda todavía no lo ha mandado: queda el número escrito
        }
        $known = ContactIdentity::query()->where('type', 'customer_ref')->where('value', $site->id.':'.$ref)->value('contact_id');
        $person = self::contact(is_string($known) ? $known : null);
        $buyer = self::contact($order->contact_id);
        $sameAccount = $order->getAttribute('customer_ref') === $ref;
        if (! $sameAccount && ($person === null || $buyer === null || $person->id !== $buyer->id)) {
            return null;
        }
        $contact = $person ?? $buyer;

        return $contact === null ? null : new self($order->id, trim((string) $order->getAttribute('number')) ?: $order->external_id, $contact);
    }

    /** La ficha que siguió, si se juntaron dos. */
    private static function contact(?string $id): ?Contact
    {
        $contact = $id !== null ? Contact::query()->find($id) : null;
        for ($i = 0; $contact !== null && $contact->getAttribute('merged_into_id') !== null && $i < 10; $i++) {
            $contact = Contact::query()->find((string) $contact->getAttribute('merged_into_id'));
        }

        return $contact;
    }
}
