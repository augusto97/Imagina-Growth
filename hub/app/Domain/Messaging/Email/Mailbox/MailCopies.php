<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Realtime\ChatPulse;
use App\Domain\Messaging\Channels\Data\StatusUpdate;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * «Copia a» de un correo que sale de un chat (0.96.0, docs/diseno/correo-que-entra.md §4). A quien se copia no se vuelve un contacto; a quien
 * pidió no recibir correos del negocio no se le copia, ni a una dirección que ya devolvió uno; y nunca a la dirección con la que la app
 * recibe: volvería a entrar como si fuera de un cliente.
 */
final class MailCopies
{
    public const MAX = 10;

    /**
     * @param  mixed  $given  lo que mandó la pantalla: `{email, name?}` o el correo suelto
     * @param  string|null  $to  a quién va el correo: no se le manda dos veces
     * @return list<array{email: string, name?: string}>
     *
     * @throws InvalidArgumentException si una no sirve, con el motivo en palabras
     */
    public static function read(Workspace $workspace, mixed $given, ?string $to = null): array
    {
        $out = [];
        foreach (is_array($given) ? $given : [] as $one) {
            $email = mb_strtolower(trim((string) (is_array($one) ? ($one['email'] ?? '') : (is_string($one) ? $one : ''))));
            $name = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', is_array($one) && is_string($one['name'] ?? null) ? $one['name'] : ''));
            if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException(__('«:email» no es un correo válido. Corrígelo en «Copia a».', ['email' => mb_substr($email, 0, 80)]));
            }
            if ($email !== mb_strtolower((string) $to)) {
                $out[$email] ??= ['email' => $email] + ($name !== '' ? ['name' => mb_substr($name, 0, 120)] : []);
            }
        }
        if (count($out) > self::MAX) {
            throw new InvalidArgumentException(__('Puedes copiar a :max personas como mucho.', ['max' => self::MAX]));
        }
        foreach (array_keys($out) as $email) {
            $why = self::refused($workspace, (string) $email);
            if ($why !== null) {
                throw new InvalidArgumentException($why);
            }
        }

        return array_values($out);
    }

    /**
     * Las que todavía se pueden copiar cuando el correo va a salir: alguien pudo darse de baja mientras esperaba su hora.
     *
     * @param  mixed  $kept  de `read`
     * @return list<array{email: string, name?: string}>
     */
    public static function still(Workspace $workspace, mixed $kept): array
    {
        return array_values(array_filter(is_array($kept) ? $kept : [], fn (mixed $one): bool => is_array($one) && is_string($one['email'] ?? null) && self::refused($workspace, $one['email']) === null));
    }

    /**
     * El aviso del proveedor es de alguien en copia, no de quien recibe el correo: queda anotado que a esa persona no le llegó, y el correo
     * sigue como iba. Si la dirección no existe o lo marcó como spam, no se le copia más.
     */
    public static function returned(Workspace $workspace, Message $message, StatusUpdate $update): bool
    {
        $payload = (array) $message->payload;
        $who = mb_strtolower(trim((string) $update->recipient));
        if ($who === '' || ! in_array($update->status, ['bounced', 'failed', 'complained'], true) || $who === mb_strtolower((string) ($payload['to'] ?? ''))
            || ! in_array($who, array_column((array) ($payload['cc'] ?? []), 'email'), true)) {
            return false;
        }
        if ($update->status === 'complained' || $update->bounceType === 'hard') {
            Suppression::add($workspace->id, 'email', BlindIndex::email($workspace->id, $who), $update->status === 'complained' ? 'complaint' : 'bounce');
        }
        if ($update->status !== 'complained' && ! in_array($who, $payload['cc_failed'] ?? [], true)) {
            $payload['cc_failed'] = [...($payload['cc_failed'] ?? []), $who];
            $message->forceFill(['payload' => $payload])->save();
            ChatPulse::delivery($message);
        }

        return true;
    }

    /** Por qué no se le copia a esa dirección, o null. */
    public static function refused(Workspace $workspace, string $email): ?string
    {
        if (Mailboxes::domain() !== null && str_ends_with($email, '@'.Mailboxes::domain())) {
            return (string) __(':email es la dirección con la que esta app recibe tus correos: quítala de «Copia a».', ['email' => $email]);
        }
        $bidx = BlindIndex::email($workspace->id, $email);
        $reasons = Suppression::query()->where('channel', 'email')->where('value_bidx', $bidx)->pluck('reason')->all();
        if (in_array('bounce', $reasons, true)) {
            return (string) __('A :email no le llegan los correos: el último volvió. Quítalo de «Copia a» o revisa que esté bien escrito.', ['email' => $email]);
        }
        $contact = Contact::query()->where('email_bidx', $bidx)->first(['id']);
        $left = $contact !== null && DB::table('contact_consents')->where('workspace_id', $workspace->id)->where('contact_id', $contact->id)->where('channel', 'email')->where('purpose', 'marketing')->value('status') === 'revoked';

        return $reasons !== [] || $left ? (string) __(':email pidió no recibir correos de este negocio: quítalo de «Copia a».', ['email' => $email]) : null;
    }
}
