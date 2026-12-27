<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Inbound;

/**
 * Lo que dice un correo, separado (0.96.0, `MailText::body`): lo nuevo, la firma de quien escribe y lo que venía citado de antes.
 */
final readonly class MailBody
{
    /**
     * @param  string  $text  lo que la persona escribió en este correo
     * @param  string|null  $signature  su firma, «Enviado desde mi iPhone» o el aviso legal
     * @param  string|null  $previous  los correos anteriores, citados
     */
    public function __construct(public string $text, public ?string $signature = null, public ?string $previous = null) {}
}
