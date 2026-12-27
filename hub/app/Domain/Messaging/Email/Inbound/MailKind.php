<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Inbound;

/**
 * Quién escribe un correo: una persona o una máquina (0.96.0, docs/diseno/correo-que-entra.md §3). Solo el de una persona es un chat, y a una
 * máquina no se le contesta nunca: dos que se contestan solas no paran (RFC 3834).
 *
 * Sale de las cabeceras que ponen los programas que mandan solos; el texto no cuenta, salvo el asunto que Outlook y Gmail le ponen a una
 * respuesta automática. Ante la duda es una persona: es peor esconder a un cliente que mostrar un boletín.
 */
enum MailKind: string
{
    case Person = 'person';

    /** El aviso de un sistema o una respuesta automática: una factura, «estoy de vacaciones», una invitación. */
    case Automatic = 'automatic';

    /** Un boletín o un mensaje para muchos. */
    case Bulk = 'bulk';

    /** Un correo que no se pudo entregar. */
    case Bounce = 'bounce';

    private const MACHINE = '/^(?:(?:.*[._+-])?(?:no[._-]?reply|do[._-]?not[._-]?reply|no[._-]?respond[ae]r?|no[._-]?contestar|naoresponda|nao[._-]?responda)(?:[._+-].*)?|(?:mailer[._-]?daemon|postmaster|bounces?|notifications?|notificacion(?:es)?|alerts?|alertas?|avisos?|automatico|automated|mailer|system|sistema)(?:[._+-].*)?)$/i';

    /** Con los dos puntos que pone el programa: una persona puede preguntar por una «respuesta automática». */
    private const OUT_OF_OFFICE = '/^(?:respuesta autom[aá]tica|automatic reply|auto(?:matic)?[ -]?(?:reply|response)|resposta autom[aá]tica|r[eé]ponse automatique|automatische antwort)\s*:|^(?:fuera de (?:la )?oficina|out of (?:the )?office)\s*(?:[:(-]|$)/iu';

    private const NOT_DELIVERED = '/^(?:undeliver(?:able|ed)|delivery (?:status notification|has failed|failure)|mail delivery (?:failed|failure|subsystem)|returned mail|failure notice|no se (?:puede|pudo|ha podido) entregar|no entregado|no entregable|error (?:de|en la) entrega|n[aã]o entregue|message (?:not delivered|blocked))/iu';

    /** @param list<string> $own los dominios y las direcciones del negocio (`InboundMail::writer`): un grupo suyo no es un boletín */
    public static function of(InboundMail $mail, array $own = []): self
    {
        $h = $mail->headers;
        $from = $mail->from;
        $name = $from !== null ? substr($from->email, 0, (int) strrpos($from->email, '@')) : '';
        $daemon = preg_match('/^(?:mailer[._-]?daemon|postmaster)$/i', $name) === 1;
        if ($mail->report !== null || $h->has('x-failed-recipients') || (($daemon || trim((string) $h->raw('return-path')) === '<>') && preg_match(self::NOT_DELIVERED, $mail->subject) === 1)) {
            return self::Bounce;
        }
        $submitted = strtolower(trim(explode(';', (string) $h->get('auto-submitted'))[0]));
        $precedence = strtolower(trim((string) $h->get('precedence')));
        if (($submitted !== '' && $submitted !== 'no') || in_array($precedence, ['auto_reply', 'auto-reply'], true) || $h->has('x-autoreply') || $h->has('x-autorespond')
            || $h->has('x-auto-response-suppress') || preg_match(self::OUT_OF_OFFICE, $mail->subject) === 1) {
            return self::Automatic;
        }
        if (! self::ownGroup($h, $own) && ($h->has('list-unsubscribe') || $h->has('list-id') || in_array($precedence, ['bulk', 'list', 'junk'], true))) {
            return self::Bulk;
        }
        if ($daemon || (preg_match(self::MACHINE, $name) === 1 && ($mail->writer($own)->email ?? null) === $from?->email)) {
            return self::Automatic; // `no-responder@` con una persona a quien contestar es un formulario
        }

        return self::Person;
    }

    /**
     * ¿Pasó por un grupo del negocio? Muchas empresas tienen `ventas@` como un grupo de Google: todo lo que llega ahí trae las cabeceras
     * de una lista de correo.
     *
     * @param  list<string>  $own
     */
    private static function ownGroup(MailHeaders $headers, array $own): bool
    {
        $id = strtolower((string) $headers->get('list-id'));
        foreach ($own as $mine) {
            // «Ventas <ventas.negocio.co>» es la lista de ventas@negocio.co
            $mine = str_replace('@', '.', strtolower($mine));
            if ($mine !== '' && preg_match('/(?:^|[.@<\s])'.preg_quote($mine, '/').'>?\s*$/', $id) === 1) {
                return true;
            }
        }

        return false;
    }
}
