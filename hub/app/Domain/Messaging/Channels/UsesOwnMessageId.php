<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels;

/**
 * Un proveedor que identifica el mensaje con el ID del hub (`msg_…`), no con uno propio (0.69.9: Infobip, que lo
 * recibe en `destinations[].messageId` y lo devuelve en sus reportes). `SendMessageJob` guarda ese ID en
 * `provider_message_id` **antes** de llamar al proveedor: un reporte de entrega que llega antes que la respuesta del
 * envío, o después de una respuesta perdida, encuentra el mensaje (Infobip pide manejarlo así:
 * https://www.infobip.com/docs/developer-resources/api-fundamentals/idempotent-message-sending).
 */
interface UsesOwnMessageId {}
