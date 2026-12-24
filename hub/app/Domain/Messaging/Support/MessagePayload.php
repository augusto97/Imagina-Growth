<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Facades\DB;

/**
 * Cambia una parte de lo que guarda un mensaje sin pisar lo demás (0.88.0): lo relee con candado, porque a la vez puede estar escribiendo
 * la reacción del cliente, la transcripción de su nota de voz o alguien que está borrando su foto.
 */
final class MessagePayload
{
    /**
     * @param  callable(array<string, mixed>): (array<string, mixed>|null)  $change  recibe lo que hay ahora; null: no cambia nada
     * @return bool si cambió
     */
    public static function edit(Message $message, callable $change): bool
    {
        return DB::transaction(function () use ($message, $change): bool {
            $row = Message::query()->whereKey($message->id)->lockForUpdate()->first();
            $payload = $row !== null ? $change((array) $row->payload) : null;
            if ($row === null || $payload === null) {
                return false;
            }
            $row->forceFill(['payload' => $payload])->save();
            $message->setRawAttributes($row->getAttributes(), true);

            return true;
        });
    }
}
