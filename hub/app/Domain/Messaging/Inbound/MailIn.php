<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Inbound;

use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Closure;

/**
 * Un correo de una persona, listo para entrar a su chat (0.96.0, `InboundHandler::handleEmail`). Lo arma `HandleInboundEmail`, que ya sabe
 * quién escribe y en qué hilo.
 */
final readonly class MailIn
{
    /**
     * @param  InboundMessage  $in  con solo lo nuevo que dice, sin la firma ni lo citado
     * @param  Conversation|null  $chat  el chat del hilo, si ya existe
     * @param  string  $thread  con qué clave empieza uno nuevo (`MailThread::key`)
     * @param  string  $subject  el asunto, sin «Re:»
     * @param  array<string, mixed>  $data  lo demás del correo, para `payload.mail`: `id` (el correo guardado), `from` y `name` (quién escribe), `guest`
     *                                      (no es la persona del chat: estaba copiada), `to` y `copy` (como venían), `cc` (todos los demás, sin
     *                                      el negocio), `previous` (lo citado), `signature`, `only` (`image` o `empty`: no dice nada), `files`
     *                                      (cómo se llaman) y `answers` (nuestro mensaje al que responde)
     * @param  Closure(Message): void  $files  guarda sus archivos en el mensaje; se puede repetir
     */
    public function __construct(
        public InboundMessage $in,
        public ?Conversation $chat,
        public string $thread,
        public string $subject,
        public array $data,
        public Closure $files,
        public bool $noAi = false,
        public bool $quiet = false,
    ) {}

    /** ¿Lo escribió alguien que estaba copiado en el chat de otra persona? */
    public function guest(): bool
    {
        return ($this->data['guest'] ?? false) === true;
    }

    /** @return array<string, mixed> lo que se guarda en el mensaje, además de su texto */
    public function payload(): array
    {
        return array_filter(['type' => 'email', 'subject' => $this->subject, 'mail' => $this->data, 'no_ai' => $this->noAi ? true : null, 'quiet' => $this->quiet ? true : null],
            fn (mixed $v): bool => $v !== null && $v !== '' && $v !== []);
    }
}
