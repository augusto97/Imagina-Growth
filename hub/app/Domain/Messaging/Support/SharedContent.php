<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

/**
 * Lo que el cliente comparte en el chat sin ser texto ni archivo (0.10.2, modulos.md M11): una **ubicación** y una o
 * varias **tarjetas de contacto**. Los drivers traen cada proveedor a esta misma forma, que se guarda cifrada en
 * `messages.payload` (`location`, `contacts`) y la bandeja pinta como tarjeta:
 *
 * - ubicación: `{lat, lng, name?, address?}`;
 * - contactos: `list<{name, phones: list<string>, email?, company?}>` (hasta 5, con hasta 5 teléfonos cada uno).
 *
 * `describe()` es lo que leen el agente con IA y el clasificador en lugar del mensaje: la ubicación con su nombre y
 * dirección y el contacto solo con su nombre (el agente no necesita el teléfono de un tercero).
 */
final class SharedContent
{
    public const MAX_CONTACTS = 5;

    public const MAX_PHONES = 5;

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
     * El texto del mensaje para el agente, el clasificador y la memoria: el texto si lo hay (con lo que la IA vio en la
     * foto que acompaña); si no, lo que se entendió de la nota de voz, la foto o el PDF (0.16.0, `MediaUnderstanding`);
     * si no, qué compartió.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function describe(array $payload): string
    {
        $text = trim((string) (is_string($payload['text'] ?? null) ? $payload['text'] : ''));
        $understood = self::understood($payload);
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
