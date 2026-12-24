<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Inbound;

/**
 * Un correo que alguien reenvió a mano (0.96.0, `MailText::forwarded`). Lo de adentro lo escribió su programa de correo como texto: sirve
 * para proponer de quién es, nunca para darlo por cierto (se puede escribir a mano).
 */
final readonly class ForwardedMail
{
    /**
     * @param  MailAddress  $from  quien escribió el correo reenviado
     * @param  string|null  $date  como la escribió el programa («jueves, 24 de diciembre de 2026 10:12»)
     * @param  string  $text  lo que decía
     * @param  string  $note  lo que agregó quien lo reenvió
     */
    public function __construct(
        public MailAddress $from,
        public ?string $subject,
        public ?string $date,
        public string $text,
        public string $note,
    ) {}
}
