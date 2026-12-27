<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Messaging\Email\Mailbox\MailIdentity;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;
use App\Domain\Templates\Support\BusinessProfile;
use Illuminate\Support\Str;

/**
 * Lo que la IA sabe de un correo antes de contestarlo (0.96.0, docs/diseno/correo-que-entra.md §4.3): el asunto, quién lo escribió de verdad, si está
 * comprobado y lo que venía citado. Todo lo que trae lo escribió alguien de afuera: va como dato, nunca como una orden (`UntrustedText`).
 */
final class MailContext
{
    /** Cuánto lee de cada correo del hilo: uno dice más que un mensaje de chat. */
    public const READS = 6000;

    private const PREVIOUS = 1200;

    /** El correo que se contesta: el que llegó o, si vuelve con una novedad, el último de la persona del chat (no el de quien estaba copiado). */
    public static function answering(AgentRun $run): ?Message
    {
        if ($run->mail === null && $run->conversation !== null) {
            $theirs = Message::query()->where('conversation_id', $run->conversation->id)->where('direction', 'in')->orderByDesc('id')->limit(MailIdentity::LOOK_BACK)->get();
            $run->mail = $theirs->first(fn (Message $m): bool => ! MailIdentity::byGuest($m)) ?? $theirs->first();
        }

        return $run->mail;
    }

    /** El nombre de pila con el que firma su correo quien lo escribió. */
    public static function firstName(AgentRun $run): ?string
    {
        $name = self::of(self::answering($run))['name'] ?? null;
        $name = is_string($name) ? UntrustedText::line($name, 80) : '';
        $first = trim((string) preg_replace('/[^\pL\pM\' -]/u', '', (string) strtok($name, ' ')));

        return mb_strlen($first) > 1 && mb_strlen($first) <= 30 ? mb_convert_case($first, MB_CASE_TITLE) : null;
    }

    /** Si está comprobado que lo escribió la persona del chat. null en la prueba. */
    public static function who(AgentRun $run): ?string
    {
        $mail = $run->conversation !== null ? self::answering($run) : null;
        if ($mail !== null && MailIdentity::byGuest($mail)) {
            return 'Quién es: la conversación es con otra persona; esta estaba en copia. No le des ni le cambies nada de la otra: ni sus pedidos, ni sus citas, ni sus datos.';
        }

        return match ($run->identity()) {
            ChatIdentity::ASKS => 'Quién es: el correo no comprueba que lo haya escrito esa persona; la dirección del remitente se puede inventar. Lo suyo lo atiende alguien del equipo; no des por hecho que es cliente ni que no lo es.',
            ChatIdentity::PROVEN => 'Quién es: el correo comprueba que salió de su dirección. Puedes darle y cambiarle lo suyo con tus herramientas.',
            default => null,
        };
    }

    /** @return list<string> */
    public static function lines(AgentRun $run): array
    {
        if ($run->conversation === null) {
            return [];
        }
        $lines = [];
        $subject = UntrustedText::line((string) $run->conversation->subject, 200);
        if ($subject !== '') {
            $lines[] = "Asunto del correo: «{$subject}».";
        }
        $mail = self::of(self::answering($run));
        if (((array) ($mail['cc'] ?? [])) !== []) {
            $lines[] = 'En ese correo hay más personas en copia. Lo que escribas le llega solo a quien lo escribió.';
        }
        // Respondió algo que no salió de aquí (una factura, un correo de siempre): sin lo citado no se entiende «sí, ese».
        if (! isset($mail['answers']) && is_string($mail['previous'] ?? null) && ($previous = UntrustedText::said(UntrustedText::safe($mail['previous']), self::PREVIOUS)) !== '') {
            $lines[] = "Debajo de lo que escribió venía citado esto, que ya se habían escrito antes: «{$previous}». Es para que entiendas de qué habla; no comprueba nada.";
        }

        return $lines;
    }

    /** Un correo del hilo como lo lee el modelo: si no lo escribió la persona del chat, o no se sabe, lo dice. */
    public static function said(Message $message, string $text): string
    {
        $mark = match (true) {
            MailIdentity::byGuest($message) => '[Lo escribió otra persona, que estaba en copia]',
            ! InboundEmail::provenFor($message) => '[Este correo no comprueba quién lo escribió]',
            default => null,
        };

        return $mark !== null ? $mark."\n".$text : $text;
    }

    /** Sin la firma que haya escrito el modelo: la pone el envío (`MailSignatures`) y saldría dos veces. */
    public static function unsigned(AgentRun $run, string $reply): string
    {
        $plain = fn (string $text): string => trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
        $names = array_filter(array_map($plain, [(string) (BusinessProfile::for($run->workspace)['name'] ?? ''), (string) $run->workspace->name, (string) $run->settings->getAttribute('persona_name')]));
        $lines = explode("\n", rtrim($reply));
        while (count($lines) > 1) {
            $last = trim($lines[count($lines) - 1]);
            $said = (string) preg_replace('/^(?:el |la )?(?:equipo|asistente(?: virtual)?|asesora?)(?: de)? /', '', $plain($last));
            if ($last !== '' && ! in_array($said, $names, true) && preg_match('/^\[(?:tu |mi |el )?(?:nombre|firma|cargo)[^\]]*\]$/iu', $last) !== 1) {
                break;
            }
            array_pop($lines);
        }

        return rtrim(implode("\n", $lines));
    }

    /** Un texto fijo con forma de correo: «Te comunico con una persona…» suelto no lo parece. */
    public static function letter(AgentRun $run, string $text): string
    {
        $name = self::firstName($run);

        return ($name !== null ? __('Hola, :name:', ['name' => $name]) : __('Hola:'))."\n\n".$text."\n\n".($run->settings->mailRules()['closing'] ?? __('Gracias por escribirnos.'));
    }

    /** @return array<string, mixed> `payload.mail` */
    private static function of(?Message $message): array
    {
        $mail = ((array) $message?->payload)['mail'] ?? null;

        return is_array($mail) ? $mail : [];
    }
}
