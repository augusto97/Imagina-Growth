<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Messaging\Email\Inbound\InboundMail;
use App\Domain\Messaging\Email\Inbound\MailAddress;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Services\Leads\Support\LeadDefaults;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;

/**
 * El mensaje con el que Gmail confirma un reenvío (0.96.0, docs/diseno/correo-que-entra.md §2): lo manda a la dirección nueva, que nadie puede
 * abrir. Se reconoce y se le muestra a quien está conectando la dirección, con el botón que abre su enlace.
 *
 * Con ese enlace se puede meter en la bandeja el correo de cualquier persona. Por eso:
 *
 * - Solo si lo firma Google, y solo un enlace de Google para **aceptar**: el mismo mensaje trae otro para cancelar.
 * - Se dice qué cuenta lo pidió, y se avisa si no es la del negocio.
 * - Se guarda cifrado y nada más aquí: el correo se borra. Vale 7 días y se quita al usarlo, o solo, cuando llega el primero reenviado.
 */
final class GmailConfirmation implements MailTaker
{
    public const REASON = 'gmail_confirmation';

    public const DAYS = 7;

    private const SIGNED_BY = 'google.com';

    /** El de cancelar es `uf-`: ese nunca. */
    private const ACCEPT = '~https://(?:[a-z0-9-]+\.)*google\.com/mail/(?:[a-z0-9._%-]+/)*vf-[^\s<>"\'\\\\]+~i';

    public function take(Workspace $workspace, InboundMailbox $box, InboundEmail $email, InboundMail $mail): ?string
    {
        if ($email->signed_by !== self::SIGNED_BY || $mail->from?->domain() !== self::SIGNED_BY) {
            return null;
        }
        $url = self::link($mail);
        $code = self::code($mail);
        // Sin el enlace, solo si lo manda la cuenta de los reenvíos: Google escribe de muchas otras cosas, con números.
        if ($url === null && ($code === null || ! str_starts_with($mail->from->email, 'forwarding'))) {
            return null;
        }
        $box->forceFill(['confirmation' => ['url' => $url, 'code' => $code, 'from' => self::asker($box, $mail)], 'confirmation_at' => now()]
            // Lo primero que llega casi siempre es esto: todavía no se está reenviando nada.
            + (self::alone($box, $email) ? ['verified_at' => null, 'last_received_at' => null] : []))->save();
        $email->forceFill(['state' => InboundEmail::TAKEN, 'reason' => self::REASON, 'subject' => null, 'stored' => false])->save();
        MailVault::forget($workspace->id, $email->id);

        return self::REASON;
    }

    /** @return array{url: string|null, code: string|null, from: string|null, other: bool, at: string, expires_at: string}|null lo que se muestra mientras sirve */
    public static function of(InboundMailbox $box): ?array
    {
        $at = $box->confirmation_at !== null ? CarbonImmutable::instance($box->confirmation_at) : null;
        if ($box->confirmation === null || $at === null || $at->addDays(self::DAYS)->isPast()) {
            return null;
        }
        $from = $box->confirmation['from'] ?? null;

        return ['url' => $box->confirmation['url'] ?? null, 'code' => $box->confirmation['code'] ?? null, 'from' => $from,
            'other' => $from !== null && $box->public_address !== null && ! self::sameOwner($from, $box->public_address),
            'at' => $at->toIso8601String(), 'expires_at' => $at->addDays(self::DAYS)->toIso8601String()];
    }

    /** Ya se usó, o ya no hace falta. */
    public static function forget(InboundMailbox $box): void
    {
        if ($box->confirmation !== null || $box->confirmation_at !== null) {
            $box->forceFill(['confirmation' => null, 'confirmation_at' => null])->save();
        }
    }

    /** Los que vencieron, de todos los negocios (la limpieza de cada noche). */
    public static function expired(CarbonImmutable $now, bool $dryRun = false): int
    {
        $rows = InboundMailbox::withoutWorkspaceScope()->where('confirmation_at', '<', $now->subDays(self::DAYS))->toBase();

        return $dryRun ? $rows->count() : $rows->update(['confirmation' => null, 'confirmation_at' => null]);
    }

    private static function link(InboundMail $mail): ?string
    {
        foreach ([$mail->text, html_entity_decode((string) $mail->html, ENT_QUOTES | ENT_HTML5)] as $text) {
            if (preg_match(self::ACCEPT, $text, $m) === 1) {
                return rtrim($m[0], '.,;:)');
            }
        }

        return null;
    }

    /** El número va en el asunto, «(#918273645) …», y en el texto. */
    private static function code(InboundMail $mail): ?string
    {
        return preg_match('/\(#(\d{6,12})\)/', $mail->subject, $m) === 1 || preg_match('/(?:c[oó]digo|code)[^\d\n]{0,60}(\d{6,12})\b/iu', $mail->text, $m) === 1 ? $m[1] : null;
    }

    /** La cuenta de Gmail que pidió reenviar: la primera dirección del mensaje que no es de Google ni la nuestra. */
    private static function asker(InboundMailbox $box, InboundMail $mail): ?string
    {
        preg_match_all('/[a-z0-9._%+\'-]+@[a-z0-9.-]+\.[a-z]{2,}/i', $mail->subject."\n".$mail->text, $m);
        foreach ($m[0] as $address) {
            $address = BlindIndex::normalizeEmail($address);
            if (! str_ends_with($address, '@'.self::SIGNED_BY) && ! Mailboxes::receivesAt($box, $address)) {
                return $address;
            }
        }

        return null;
    }

    /** ¿La cuenta es del negocio? Con dominio propio, cualquiera de ese dominio (ventas@ puede ser otro nombre de juan@); con Gmail, la misma. */
    private static function sameOwner(string $asker, string $public): bool
    {
        [$a, $b] = [self::account($asker), self::account($public)];

        return $a->email === $b->email || ($a->domain() === $b->domain() && ! in_array($a->domain(), LeadDefaults::FREE_EMAIL_DOMAINS, true));
    }

    /** En Gmail, `mi.negocio+web@` y `minegocio@` son la misma cuenta. */
    private static function account(string $address): MailAddress
    {
        [$local, $domain] = explode('@', $address, 2) + ['', ''];

        return new MailAddress(in_array($domain, ['gmail.com', 'googlemail.com'], true) ? str_replace('.', '', explode('+', $local)[0]).'@gmail.com' : $address, null);
    }

    /** ¿No ha llegado nada más a esta dirección? */
    private static function alone(InboundMailbox $box, InboundEmail $email): bool
    {
        return ! InboundEmail::query()->where('mailbox_id', $box->id)->whereKeyNot($email->id)
            ->where(fn ($q) => $q->where('state', '!=', InboundEmail::TAKEN)->orWhere('reason', '!=', self::REASON))->exists();
    }
}
