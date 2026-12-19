<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Channels\Drivers\TwilioSmsDriver;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\UnsubscribeService;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Twilio rechazó el SMS con el error 21610 (0.69.9): la persona respondió «STOP» (u otra palabra de baja de Twilio) a
 * ese remitente y Twilio no le manda nada hasta que responda «START»
 * (https://www.twilio.com/docs/api/errors/21610). En el hub queda como una baja que avisa el proveedor (la misma ruta
 * que `contact.unsubscribed` de Imagina Whats): se revoca el marketing por SMS de ese contacto, así las campañas dejan
 * de intentarlo. El error no se reintenta (es un 400). Si la persona vuelve a dar su permiso, vale el nuevo.
 */
final class TwilioOptOut
{
    public const ERROR_CODE = '21610';

    public function __construct(private readonly UnsubscribeService $unsubscribe) {}

    /** Si el fallo de ese mensaje es la baja de Twilio y hay un contacto a quien revocarle el marketing. */
    public static function applies(Message $message, ?string $errorCode): bool
    {
        return $message->provider === TwilioSmsDriver::PROVIDER && $errorCode === self::ERROR_CODE && $message->contact_id !== null;
    }

    /** Revoca el marketing por SMS del contacto del mensaje (dentro del espacio de trabajo activo). */
    public function apply(Workspace $workspace, Message $message): void
    {
        if ($message->contact_id === null) {
            return;
        }
        $this->unsubscribe->unsubscribe($workspace, $message->contact_id, 'sms', 'channel', 'provider', null,
            ['provider' => TwilioSmsDriver::PROVIDER, 'error_code' => self::ERROR_CODE, 'failed_message_id' => $message->publicId()]);
    }
}
