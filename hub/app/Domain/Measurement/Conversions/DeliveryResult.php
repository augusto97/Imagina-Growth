<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Conversions;

/** Resultado de un intento de entrega a una plataforma. */
final class DeliveryResult
{
    public const DELIVERED = 'delivered';

    public const RETRY = 'retry';

    public const FAILED = 'failed';

    /** La plataforma la recibió y todavía no dice si la cuenta (Google, 0.80.0). */
    public const PROCESSING = 'processing';

    /** La plataforma la leyó bien y no la contó: esa persona no llegó por un anuncio. No es una falla (0.80.0). */
    public const NOT_COUNTED = 'not_counted';

    public function __construct(
        public readonly string $status,
        public readonly int $httpStatus = 0,
        public readonly string $errorCode = '',
        public readonly string $message = '',
        /** Con este número se le pregunta después a la plataforma qué pasó (0.80.0). */
        public readonly string $requestId = '',
    ) {}

    public static function delivered(int $http = 200): self
    {
        return new self(self::DELIVERED, $http);
    }

    public function isDelivered(): bool
    {
        return $this->status === self::DELIVERED;
    }
}
