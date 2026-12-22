<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

/**
 * El número interno de un mensaje de WhatsApp (0.79.0). El ID que manda Meta (`wamid.…`) es un texto en base64 con el teléfono
 * del cliente, una marca de dónde salió el mensaje y su número interno («3AADF8441347E8571C10»). El mismo mensaje puede llegar
 * con dos `wamid` distintos: al citar algo que el negocio escribió desde la app del celular, el `context.id` trae otro teléfono
 * (o el BSUID) u otra marca que el del aviso con el que entró. El número interno es el mismo en los dos.
 *
 * Meta no documenta este formato: si algún día cambia, `core` devuelve null y solo cuenta el ID completo, como antes.
 */
final class WaMessageId
{
    private const PREFIX = 'wamid.';

    /** Uno más corto podría repetirse. */
    private const MIN = 8;

    /** Lo que Meta pone en lugar del mensaje cuando la persona toca «Enviar mensaje» en un producto: no cita nada. */
    private const PRODUCT = 'product_inquiry';

    public static function core(?string $id): ?string
    {
        $core = self::decode($id);

        return $core !== null && strlen($core) >= self::MIN && $core !== self::PRODUCT ? $core : null;
    }

    public static function isProduct(?string $id): bool
    {
        return self::decode($id) === self::PRODUCT;
    }

    /** El último texto del ID: la marca 0x18, su largo, el número interno y un cero al final. */
    private static function decode(?string $id): ?string
    {
        if ($id === null || ! str_starts_with($id, self::PREFIX)) {
            return null;
        }
        $bytes = base64_decode(strtr(substr($id, strlen(self::PREFIX)), '-_', '+/'), true);
        if ($bytes === false) {
            return null;
        }
        $size = strlen($bytes);
        for ($i = 0; $i < $size - 2; $i++) {
            $length = ord($bytes[$i + 1]);
            $end = $i + 2 + $length;
            if ($bytes[$i] !== "\x18" || $length === 0 || ($end !== $size && ! ($end === $size - 1 && $bytes[$end] === "\x00"))) {
                continue;
            }
            $core = substr($bytes, $i + 2, $length);

            return ctype_graph($core) ? $core : null;
        }

        return null;
    }
}
