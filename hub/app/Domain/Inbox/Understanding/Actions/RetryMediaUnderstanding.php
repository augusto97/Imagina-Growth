<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Actions;

use App\Domain\Inbox\Jobs\StoreInboundMedia;
use App\Domain\Inbox\Jobs\UnderstandInboundMedia;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Messaging\Models\Message;
use InvalidArgumentException;

/**
 * «Transcribir» o «Volver a mirar» desde el chat (0.16.0): la nota de voz, la foto o el PDF que no se pudo entender se
 * vuelve a intentar con los ajustes de ahora. Si el archivo no se había bajado, primero se baja. No repite lo que ya
 * quedó entendido; gasta el cupo diario como la primera vez. Un archivo que no se pudo bajar se vuelve a bajar aunque la
 * IA no lo lea (0.23.4, «Volver a intentar» en la burbuja).
 */
final class RetryMediaUnderstanding
{
    /** @return string la clave que se reintenta (`transcript` o `vision`), o `download` si solo se vuelve a bajar */
    public function handle(MessageAttachment $attachment): string
    {
        $message = Message::query()->find($attachment->message_id) ?? throw new InvalidArgumentException(__('El mensaje ya no está.'));
        $stored = $attachment->getAttribute('disk_path') !== null;
        if ($message->direction !== 'in') {
            if ($stored) {
                throw new InvalidArgumentException(__('Solo se entiende lo que mandó el cliente.'));
            }

            // Lo que el equipo envió desde la app del celular (0.79.0): se vuelve a bajar para verlo, sin pasar por la IA.
            return $this->download($message, $attachment);
        }
        $key = MediaUnderstanding::wants($attachment->kind, $attachment->mime, $message->workspace_id);
        if ($key === null) {
            if ($stored) {
                throw new InvalidArgumentException($attachment->kind === 'audio'
                    ? __('La transcripción de notas de voz está apagada en la plataforma.')
                    : __('Este tipo de archivo no se puede leer, o la visión de la IA está apagada.'));
            }

            // «Volver a intentar» en un archivo que no se pudo bajar (0.23.4): se baja otra vez, aunque la IA no lo lea.
            return $this->download($message, $attachment);
        }
        if ((MediaUnderstanding::state($message, $key)['status'] ?? null) === 'done') {
            return $key;
        }
        MediaUnderstanding::record($message, $key, ['status' => 'pending']);
        if (! $stored) {
            InboxMedia::recordProblem($message, null);
            StoreInboundMedia::dispatch($message->workspace_id, $attachment->id);
        } else {
            UnderstandInboundMedia::dispatch($message->workspace_id, $attachment->id, $key);
        }

        return $key;
    }

    private function download(Message $message, MessageAttachment $attachment): string
    {
        InboxMedia::recordProblem($message, null);
        StoreInboundMedia::dispatch($message->workspace_id, $attachment->id);

        return 'download';
    }
}
