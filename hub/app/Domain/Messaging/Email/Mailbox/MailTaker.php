<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Messaging\Email\Inbound\InboundMail;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Algo de la app que se queda con un correo antes de que sea un chat (0.96.0): el código con el que Gmail confirma el reenvío, el aviso de un
 * pago del banco. Se registra en el contenedor con la etiqueta `MailTaker::TAG`; el primero que lo toma, se lo queda.
 *
 * Lo que dice el correo lo escribió otra persona. Para creerle a un remitente hay que mirar `$email->signed_by`.
 */
interface MailTaker
{
    public const TAG = 'igr.mail.taker';

    /**
     * Corre con el espacio de trabajo activo y se puede repetir con el mismo correo.
     *
     * @return string|null con qué nombre queda en `inbound_emails.reason` (hasta 40 letras), o null si no es para él
     */
    public function take(Workspace $workspace, InboundMailbox $box, InboundEmail $email, InboundMail $mail): ?string;
}
