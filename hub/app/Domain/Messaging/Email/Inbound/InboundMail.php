<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Inbound;

use Carbon\CarbonImmutable;

/**
 * Un correo recibido, ya leído (0.96.0, docs/diseno/correo-que-entra.md §8). Lo arma `MimeReader` a partir del correo entero.
 *
 * Todo lo que trae lo escribió otra persona: el remitente también. Nada de aquí dice quién mandó el correo **de verdad**; eso lo dicen
 * los veredictos de quien lo recibió y `DkimCheck`.
 */
final readonly class InboundMail
{
    /**
     * @param  MailAddress|null  $from  quien dice que lo escribió
     * @param  list<MailAddress>  $to
     * @param  list<MailAddress>  $cc
     * @param  list<MailAddress>  $replyTo
     * @param  string|null  $messageId  sin sus «<>»
     * @param  list<string>  $references  los correos anteriores del mismo hilo, del más viejo al más nuevo
     * @param  string  $text  lo que dice, entero (`MailText::body` separa lo nuevo de lo citado)
     * @param  string|null  $html  como venía; solo se muestra encerrado y sin ejecutar nada
     * @param  list<MailAttachment>  $attachments
     * @param  string|null  $report  el informe de entrega, si es un rebote
     */
    public function __construct(
        public ?MailAddress $from,
        public array $to,
        public array $cc,
        public array $replyTo,
        public string $subject,
        public ?CarbonImmutable $date,
        public ?string $messageId,
        public array $references,
        public string $text,
        public ?string $html,
        public array $attachments,
        public MailHeaders $headers,
        public ?string $report = null,
    ) {}

    /**
     * Con quién es la conversación: la dirección que va a recibir la respuesta. Por eso manda «responder a» sobre el remitente: el
     * formulario de una web sale de `wordpress@negocio.co` y se le contesta al cliente; y quien se haga pasar por otra persona para que
     * le contesten a él queda con **su** dirección, sin nada de lo que se sabe de la otra.
     *
     * @param  list<string>  $own  los dominios del negocio y sus direcciones: responderse a sí mismo no sirve. De un correo gratuito va la
     *                             dirección, nunca el dominio
     */
    public function writer(array $own = []): ?MailAddress
    {
        $own = array_map(strtolower(...), $own);
        $isOwn = fn (MailAddress $a): bool => in_array($a->domain(), $own, true) || in_array($a->email, $own, true);
        foreach ($this->replyTo as $address) {
            if (! $isOwn($address)) {
                return $address->name === null && $address->email === $this->from?->email ? $this->from : $address;
            }
        }
        if ($this->from !== null && $isOwn($this->from)) {
            // Un grupo de Google firma por la persona («Ana Gómez por Ventas <ventas@…>») y guarda quién era.
            $original = MailAddress::first($this->headers->raw('x-original-from')) ?? MailAddress::first($this->headers->raw('x-original-sender'));
            if ($original !== null && ! $isOwn($original)) {
                $name = $original->name ?? trim((string) preg_replace('/\s+(?:via|por|a trav[eé]s de|mediante)\s.*$/iu', '', (string) $this->from->name), " '\"");

                return new MailAddress($original->email, $name !== '' ? $name : null);
            }
        }

        return $this->from;
    }

    /** El asunto sin «Re:», «RV:», «Fwd:»…: dos correos del mismo hilo dicen lo mismo aquí. */
    public function topic(): string
    {
        return self::bareSubject($this->subject);
    }

    public static function bareSubject(string $subject): string
    {
        $bare = $subject;
        do {
            $before = $bare;
            $bare = (string) preg_replace('/^\s*(?:(?:re|rv|fw|fwd|enc|res|aw|wg|tr|i|r|sv|antw)\s*(?:\[\d+\]|\(\d+\))?\s*:|\[(?:external|externo|ext)\])\s*/iu', '', $bare);
        } while ($bare !== $before);

        return trim($bare);
    }

    /** ¿Lo reenvió una persona, según el asunto? */
    public function saysForwarded(): bool
    {
        return self::forwardSubject($this->subject);
    }

    public static function forwardSubject(string $subject): bool
    {
        return preg_match('/^\s*(?:rv|fw|fwd|enc|wg|tr|i)\s*(?:\[\d+\]|\(\d+\))?\s*:/iu', $subject) === 1;
    }
}
