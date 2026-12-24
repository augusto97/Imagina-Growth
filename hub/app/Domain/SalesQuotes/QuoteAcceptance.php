<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes;

use App\Domain\SalesQuotes\Exceptions\QuoteRefused;

/**
 * Quién acepta una cotización y cómo (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): el cliente en su página, el equipo («me dijo que sí
 * por teléfono») o un pago, porque pagar el anticipo es aceptar.
 */
final readonly class QuoteAcceptance
{
    /** Lo que ocupa una firma hecha con el dedo, de sobra. */
    public const MAX_SIGNATURE = 200_000;

    /**
     * @param  'contact'|'staff'|'payment'  $by
     * @param  int|null  $version  la que estaba viendo; null: la de ahora
     * @param  list<string>|null  $chosen  los opcionales que dejó marcados (`sqi_…`); null: como los dejó el negocio
     * @param  'drawn'|'typed'|null  $signatureKind
     * @param  string|null  $signature  la imagen (`data:image/png;base64,…`); null si escribió su nombre
     * @param  string|null  $verified  por dónde comprobó el código: `whatsapp` o `email`
     */
    private function __construct(
        public string $by,
        public ?int $version = null,
        public ?array $chosen = null,
        public ?string $name = null,
        public ?string $signatureKind = null,
        public ?string $signature = null,
        public ?string $verified = null,
        public ?string $userId = null,
    ) {}

    /**
     * El cliente, en su página. Sin firma dibujada, su nombre escrito es la firma.
     *
     * @param  list<string>  $chosen
     *
     * @throws QuoteRefused `no_name` o `no_signature`
     */
    public static function contact(int $version, array $chosen, string $name, ?string $signature = null, ?string $verified = null): self
    {
        $name = mb_substr(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), 0, 120);
        if (mb_strlen($name) < 2) {
            throw QuoteRefused::because('no_name');
        }
        if ($signature !== null && ! self::isImage($signature)) {
            throw QuoteRefused::because('no_signature');
        }

        return new self('contact', $version, $chosen, $name, $signature !== null ? 'drawn' : 'typed', $signature, $verified);
    }

    /**
     * Alguien del equipo, porque el cliente se lo dijo por otro lado.
     *
     * @param  list<string>|null  $chosen
     */
    public static function staff(string $userId, ?array $chosen = null): self
    {
        return new self('staff', chosen: $chosen, userId: $userId);
    }

    /** @param int|null $version la del cobro que pagaron: si ya es otra, no la acepta sola */
    public static function payment(?int $version = null): self
    {
        return new self('payment', $version);
    }

    private static function isImage(string $signature): bool
    {
        if (strlen($signature) > self::MAX_SIGNATURE || ! str_starts_with($signature, 'data:image/png;base64,')) {
            return false;
        }
        $image = base64_decode(substr($signature, 22), true);

        return is_string($image) && str_starts_with($image, "\x89PNG\r\n\x1a\n");
    }
}
