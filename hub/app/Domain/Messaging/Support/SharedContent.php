<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Inbox\Support\ProductPhotos;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Support\Money\Decimal;

/**
 * Lo que el cliente comparte en el chat sin ser texto ni archivo (0.10.2, modulos.md M11): una **ubicación** y una o
 * varias **tarjetas de contacto**. Los drivers traen cada proveedor a esta misma forma, que se guarda cifrada en
 * `messages.payload` (`location`, `contacts`) y la bandeja pinta como tarjeta:
 *
 * - ubicación: `{lat, lng, name?, address?}`;
 * - contactos: `list<{name, phones: list<string>, email?, company?}>` (hasta 5, con hasta 5 teléfonos cada uno);
 * - pedido desde el catálogo de WhatsApp (0.80.0): `{items: list<{id, qty, price?, currency?, name?, image?}>, total?, currency?, more?}`;
 * - el anuncio del que llegó (0.80.0, `payload.ad`): `{title?, body?, url?, image?, video?}`.
 *
 * `describe()` es lo que leen el agente con IA y el clasificador en lugar del mensaje: la ubicación con su nombre y
 * dirección, el contacto solo con su nombre (el agente no necesita el teléfono de un tercero) y el pedido con sus precios.
 * `forAi()` es lo mismo, limpio, y es lo que va a la IA (0.87.0).
 */
final class SharedContent
{
    public const MAX_CONTACTS = 5;

    public const MAX_PHONES = 5;

    /** Productos distintos que se guardan de un pedido del catálogo; el total sí los cuenta todos. */
    public const MAX_ORDER_ITEMS = 50;

    /**
     * WhatsApp oficial manda `{latitude, longitude, name?, address?, url?}`; se aceptan también `lat`/`lng`/`long`.
     *
     * @return array{lat: float, lng: float, name?: string, address?: string}|null
     */
    public static function location(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $lat = $raw['latitude'] ?? $raw['lat'] ?? null;
        $lng = $raw['longitude'] ?? $raw['lng'] ?? $raw['long'] ?? null;
        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return null;
        }
        $lat = (float) $lat;
        $lng = (float) $lng;
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return null;
        }
        $out = ['lat' => round($lat, 6), 'lng' => round($lng, 6)];
        foreach (['name' => 'name', 'address' => 'address'] as $key => $field) {
            $value = self::line($raw[$field] ?? null, 200);
            if ($value !== null) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * WhatsApp oficial manda `[{name: {formatted_name, first_name…}, phones: [{phone, wa_id}], emails: [{email}],
     * org: {company}}]`; Imagina Whats usa `{name, phones: ["+57…"]}`. Un contacto sin nombre ni teléfono se descarta.
     *
     * @return list<array{name: string, phones: list<string>, email?: string, company?: string}>|null
     */
    public static function contacts(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $list = array_is_list($raw) ? $raw : [$raw];
        $out = [];
        foreach (array_slice($list, 0, self::MAX_CONTACTS) as $c) {
            if (! is_array($c)) {
                continue;
            }
            $name = $c['name'] ?? null;
            if (is_array($name)) {
                $name = $name['formatted_name'] ?? trim(((string) ($name['first_name'] ?? '')).' '.((string) ($name['last_name'] ?? '')));
            }
            $phones = [];
            foreach ((array) ($c['phones'] ?? []) as $p) {
                $phone = self::line(is_array($p) ? ($p['phone'] ?? $p['wa_id'] ?? null) : $p, 40);
                if ($phone !== null && preg_match('/\d{5,}/', preg_replace('/\D/', '', $phone) ?? '') === 1) {
                    $phones[] = $phone;
                }
            }
            $phones = array_slice(array_values(array_unique($phones)), 0, self::MAX_PHONES);
            $name = self::line($name, 120) ?? ($phones[0] ?? null);
            if ($name === null) {
                continue;
            }
            $entry = ['name' => $name, 'phones' => $phones];
            $email = self::line(is_array($c['emails'][0] ?? null) ? ($c['emails'][0]['email'] ?? null) : ($c['email'] ?? null), 160);
            if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $entry['email'] = $email;
            }
            $company = self::line(is_array($c['org'] ?? null) ? ($c['org']['company'] ?? null) : ($c['company'] ?? null), 120);
            if ($company !== null) {
                $entry['company'] = $company;
            }
            $out[] = $entry;
        }

        return $out === [] ? null : $out;
    }

    /**
     * El pedido que arma el cliente en el catálogo de WhatsApp (0.80.0): `order {catalog_id, product_items: [{product_retailer_id,
     * quantity, item_price, currency}]}`. Meta no manda el nombre del producto (lo pone `CatalogOrder` si está en el catálogo) ni el
     * total: se suma aquí, y solo si todo trae precio en la misma moneda.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages/order
     *
     * @return array{items: list<array{id: string, qty: int, price?: string, currency?: string, name?: string, image?: string}>, total?: string, currency?: string, more?: int}|null
     */
    public static function order(mixed $raw): ?array
    {
        $items = [];
        $total = '0.00';
        $currencies = [];
        foreach (is_array($raw) && is_array($raw['product_items'] ?? null) ? $raw['product_items'] : [] as $item) {
            $id = is_array($item) ? self::line($item['product_retailer_id'] ?? null, 120) : null;
            if ($id === null) {
                continue;
            }
            $qty = is_numeric($item['quantity'] ?? null) ? max(1, min(100000, (int) $item['quantity'])) : 1;
            $price = is_numeric($item['item_price'] ?? null) && (float) $item['item_price'] >= 0 && (float) $item['item_price'] < 1e12 ? Decimal::of(number_format((float) $item['item_price'], 2, '.', '')) : null;
            $currency = strtoupper((string) self::line($item['currency'] ?? null, 3));
            $currency = preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : '';
            $currencies[$price === null ? '' : $currency] = true;
            $total = $price === null ? $total : Decimal::add($total, Decimal::mul($price, (string) $qty));
            $items[] = ['id' => $id, 'qty' => $qty] + ($price !== null && $currency !== '' ? ['price' => $price, 'currency' => $currency] : []);
        }
        if ($items === []) {
            return null;
        }
        $currency = (string) array_key_first($currencies);
        $more = count($items) - self::MAX_ORDER_ITEMS;

        return ['items' => array_slice($items, 0, self::MAX_ORDER_ITEMS)]
            + (count($currencies) === 1 && $currency !== '' ? ['total' => $total, 'currency' => $currency] : [])
            + ($more > 0 ? ['more' => $more] : []);
    }

    /**
     * El pedido en una línea: «2 × Camiseta azul ($45.000 cada uno); 1 × SKU-9 ($10.000). Total: $100.000».
     *
     * @param  array<string, mixed>  $order  lo que devolvió `order()`
     */
    public static function orderLine(array $order): string
    {
        $lines = [];
        foreach (is_array($order['items'] ?? null) ? $order['items'] : [] as $i) {
            $qty = (int) ($i['qty'] ?? 1);
            $lines[] = $qty.' × '.(string) ($i['name'] ?? $i['id'] ?? '')
                .(isset($i['price'], $i['currency']) ? ' ('.ProductPhotos::money((string) $i['price'], (string) $i['currency']).($qty > 1 ? ' cada uno' : '').')' : '');
        }
        if (is_int($order['more'] ?? null)) {
            $lines[] = 'y '.$order['more'].' productos más';
        }

        return implode('; ', $lines).(isset($order['total'], $order['currency']) ? '. Total: '.ProductPhotos::money((string) $order['total'], (string) $order['currency']) : '');
    }

    /**
     * El anuncio desde el que escribió (0.80.0), con los nombres de campo ya parejos entre WhatsApp y Messenger o Instagram
     * (cada driver los traduce). Solo enlaces https; la imagen es de Meta y caduca.
     *
     * @param  array{title?: mixed, body?: mixed, url?: mixed, image?: mixed, video?: bool}  $raw
     * @return array{title?: string, body?: string, url?: string, image?: string, video?: true}|null
     */
    public static function ad(array $raw): ?array
    {
        $link = fn (mixed $v): ?string => is_string($v) && strlen($v) <= 2000 && preg_match('#^https://[^\s<>"]+$#i', $v) === 1 ? $v : null;
        $out = array_filter(['title' => self::line($raw['title'] ?? null, 200), 'body' => self::line($raw['body'] ?? null, 600),
            'url' => $link($raw['url'] ?? null), 'image' => $link($raw['image'] ?? null)], fn (?string $v) => $v !== null);

        return $out === [] ? null : $out + (($raw['video'] ?? false) ? ['video' => true] : []);
    }

    /**
     * El texto del mensaje para el agente, el clasificador y la memoria: el texto si lo hay (con lo que la IA vio en la
     * foto que acompaña); si no, lo que se entendió de la nota de voz, la foto o el PDF (0.16.0, `MediaUnderstanding`);
     * si no, qué compartió. De un archivo que mandó el negocio, cuál fue (0.87.0): así los resúmenes y la calificación del
     * chat no creen que «aquí va la lista» quedó en el aire. De uno que el equipo borró (0.88.0), que lo mandó y ya no se ve.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function describe(array $payload): string
    {
        $sent = self::sentFile($payload);
        if ($sent !== null) {
            return '[El negocio envió el archivo «'.$sent.'»]';
        }
        $text = trim((string) (is_string($payload['text'] ?? null) ? $payload['text'] : ''));
        if (is_array($payload['order'] ?? null)) {
            return ltrim($text."\n[Hizo un pedido desde el catálogo de WhatsApp: ".self::orderLine($payload['order']).']');
        }
        $erased = ErasedFile::line($payload);
        if ($erased !== null) {
            return ltrim($text."\n".$erased);
        }
        $understood = self::understood($payload);
        $files = array_filter((array) ($payload['mail']['files'] ?? []), is_string(...));
        if ($files !== []) {
            // Un correo trae varios (0.96.0) y se mira uno: del resto se sabe cómo se llaman.
            return trim(implode("\n", array_filter([$text, $understood, '[Archivos de su correo: '.implode(', ', $files).']'], fn (?string $l): bool => $l !== null && $l !== '')));
        }
        if ($text !== '') {
            $heard = self::heard($payload);

            return $understood === null || ($heard !== null && $heard === $text) ? $text : $text."\n".$understood;
        }
        if ($understood !== null) {
            return $understood;
        }
        if (is_array($payload['location'] ?? null)) {
            $where = implode(', ', array_filter([$payload['location']['name'] ?? null, $payload['location']['address'] ?? null], fn ($v) => is_string($v) && $v !== ''));

            return $where !== '' ? '[Compartió una ubicación: '.$where.']' : '[Compartió una ubicación]';
        }
        if (is_array($payload['contacts'] ?? null) && $payload['contacts'] !== []) {
            $names = implode(', ', array_filter(array_map(fn ($c) => is_array($c) ? ($c['name'] ?? null) : null, $payload['contacts']), 'is_string'));

            return '[Compartió un contacto: '.$names.']';
        }

        return '';
    }

    /**
     * Lo mismo, sin los archivos que mandó el negocio (0.87.0): para lo que repite o aprende lo que dijo. Si el agente leyera el
     * corchete como algo suyo, lo escribiría en vez de mandar el archivo.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function withoutSentFiles(array $payload): string
    {
        return self::sentFile($payload) === null ? self::describe($payload) : '';
    }

    /**
     * El nombre del documento o la foto que mandó el negocio sin escribir nada más (el pie de una foto de la biblioteca es su
     * nombre), o null. Lo que manda el negocio lleva `media.type`; lo que llega del cliente, no.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function sentFile(array $payload): ?string
    {
        $media = $payload['media'] ?? null;
        $name = is_array($media) && in_array($media['type'] ?? null, ['document', 'image'], true) ? self::line($media['filename'] ?? null, 120) : null;
        $text = is_string($payload['text'] ?? null) ? trim($payload['text']) : '';

        return $name !== null && ($text === '' || $text === pathinfo($name, PATHINFO_FILENAME)) ? $name : null;
    }

    /**
     * Lo mismo, listo para la IA (0.87.0, docs/diseno/agente-pregunta-equipo.md §7): las palabras de la persona van todas, sin lo que no se
     * ve ni lo que imita al sistema; lo que venía adentro de otra cosa (un PDF, una foto, el nombre de un producto, una ubicación o un
     * contacto) va además sin las órdenes que traiga.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function forAi(array $payload): string
    {
        foreach (['order', 'location', 'contacts'] as $part) {
            if (is_array($payload[$part] ?? null)) {
                $payload[$part] = UntrustedText::data($payload[$part]);
            }
        }
        if (is_array($payload['mail']['files'] ?? null)) {
            $payload['mail']['files'] = UntrustedText::data($payload['mail']['files']);
        }
        if (is_string($payload['vision']['description'] ?? null) && trim($payload['vision']['description']) !== '') {
            $payload['vision']['description'] = trim(UntrustedText::safe($payload['vision']['description'])) ?: 'no se alcanza a leer bien';
        }

        return UntrustedText::clean(self::describe($payload));
    }

    /**
     * Solo lo que escribió o dijo la persona: su texto y su nota de voz, sin lo que venía adentro de una foto o un archivo.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function words(array $payload): string
    {
        return trim((is_string($payload['text'] ?? null) ? $payload['text'] : '')."\n".(self::heard($payload) ?? ''));
    }

    /**
     * Lo que se entendió de una nota de voz, una foto o un PDF, como una línea que el agente lee igual que el texto
     * («[Nota de voz] …», «[Envió una foto de un producto: …]»). Un comprobante va marcado «sin verificar» con solo lo
     * que se lee. null si no hay nada entendido (pendiente, falló o no aplica).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function understood(array $payload): ?string
    {
        $heard = self::heard($payload);
        if ($heard !== null) {
            return '[Nota de voz] '.$heard;
        }
        $vision = $payload['vision'] ?? null;
        if (! is_array($vision) || ($vision['status'] ?? null) !== 'done' || ! is_string($vision['description'] ?? null) || trim($vision['description']) === '') {
            return null;
        }
        $isDocument = ($payload['type'] ?? null) === 'document';
        $what = match ($vision['kind'] ?? null) {
            'payment_receipt' => 'un comprobante de pago (sin verificar)',
            'product_photo' => 'una foto de un producto',
            'screenshot' => 'una captura de pantalla',
            'document' => 'un documento',
            default => $isDocument ? 'un documento' : 'una foto',
        };
        $line = '[Envió '.$what.': '.trim($vision['description']);
        $receipt = is_array($vision['receipt'] ?? null) ? $vision['receipt'] : [];
        $seen = array_filter([
            is_string($receipt['amount'] ?? null) ? 'monto '.$receipt['amount'].(is_string($receipt['currency'] ?? null) ? ' '.$receipt['currency'] : '') : null,
            is_string($receipt['bank'] ?? null) ? 'banco '.$receipt['bank'] : null,
            is_string($receipt['reference'] ?? null) ? 'referencia '.$receipt['reference'] : null,
            is_string($receipt['date'] ?? null) ? 'fecha '.$receipt['date'] : null,
        ]);

        return $line.($seen !== [] ? '. Se lee: '.implode(', ', $seen) : '').']';
    }

    /**
     * El texto de la nota de voz ya transcrita (null si no hay).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function heard(array $payload): ?string
    {
        $transcript = $payload['transcript'] ?? null;
        if (! is_array($transcript) || ($transcript['status'] ?? null) !== 'done' || ! is_string($transcript['text'] ?? null)) {
            return null;
        }
        $text = trim($transcript['text']);

        return $text === '' ? null : $text;
    }

    private static function line(mixed $value, int $max): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $clean = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');

        return $clean === '' ? null : mb_substr($clean, 0, $max);
    }
}
