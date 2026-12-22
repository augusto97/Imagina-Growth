<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Actions;

use App\Domain\Consent\Models\ConsentEvent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Contacts\Queries\ProfileQuery;
use App\Domain\Contacts\Support\PhoneContact;
use App\Domain\Segments\Support\SegmentSignals;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use App\Support\Pii\BlindIndex;
use App\Support\Pii\Pii;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * El equipo corrige, agrega o quita el teléfono o el correo de una persona desde su perfil (0.78.0, modulos.md M03: antes
 * no se podía, y corregir sus datos es un derecho de la persona, cumplimiento.md §9). En una sola transacción cambian el
 * dato cifrado, su índice ciego y sus identidades; el permiso de promociones del dato anterior no pasa al nuevo, y en la
 * auditoría queda el cambio enmascarado.
 *
 * El dato anterior se suelta (un número mal escrito es de otra persona), salvo el WhatsApp desde el que ya escribió: sigue
 * como identidad para que, si vuelve a escribir desde ahí, entre a su mismo chat y no nazca otra persona.
 */
final class ChangeContactAddress
{
    public const PHONE = 'phone';

    public const EMAIL = 'email';

    /** Los permisos de marketing que dependen de cada dato. */
    private const CONSENTS = [self::PHONE => ['whatsapp', 'sms'], self::EMAIL => ['email']];

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** El dato como se guarda (E.164 con el país del negocio, o el correo en minúsculas), o null si no es válido. */
    public static function normalize(Workspace $workspace, string $field, string $value): ?string
    {
        if ($field === self::PHONE) {
            return Phone::toE164($value, (string) ($workspace->setting('default_phone_country', $workspace->country) ?? 'CO'));
        }

        return filter_var(trim($value), FILTER_VALIDATE_EMAIL) !== false ? BlindIndex::normalizeEmail($value) : null;
    }

    /** La otra persona que hoy tiene ese dato (siguiendo las uniones), o null si está libre o ya es de esta. */
    public static function owner(Contact $contact, string $field, string $value): ?Contact
    {
        return self::holder($contact->workspace_id, $field, $value, $contact->id);
    }

    /** Quién tiene ese dato, como principal o como otro suyo. */
    public static function holder(string $workspaceId, string $field, string $value, ?string $except = null): ?Contact
    {
        $bidx = self::bidx($workspaceId, $field, $value);
        $ids = ContactIdentity::query()->where('type', $field.'_hash')->where('value', $bidx)->pluck('contact_id')
            ->merge(Contact::query()->where($field.'_bidx', $bidx)->whereNull('merged_into_id')->pluck('id'))->unique();
        foreach ($ids as $id) {
            $owner = Contact::query()->whereKey($id)->first();
            $owner = $owner !== null ? (ProfileQuery::survivor($owner) ?? $owner) : null;
            if ($owner !== null && $owner->id !== $except) {
                return $owner;
            }
        }

        return null;
    }

    /**
     * Quien llama ya validó el dato (`normalize`) y que no es de otra persona (`owner`).
     *
     * @param  string|null  $value  normalizado; null lo quita
     * @return bool si cambió
     */
    public function handle(Workspace $workspace, Contact $contact, string $field, ?string $value, ?string $userId): bool
    {
        $changed = DB::transaction(function () use ($workspace, $contact, $field, $value, $userId): bool {
            DB::table('contacts')->where('id', $contact->id)->lockForUpdate()->value('id');
            $contact->refresh();
            $before = $contact->getAttribute($field);
            $old = $contact->getAttribute($field.'_bidx');
            $new = $value === null ? null : self::bidx($workspace->id, $field, $value);
            if ($old === $new) {
                return false;
            }
            $identity = fn () => ContactIdentity::query()->where('contact_id', $contact->id)->where('type', $field.'_hash');
            if ($old !== null && $field === self::PHONE && $this->wroteFromIt($contact)) {
                $this->remember($contact, $field, $old);
            } elseif ($old !== null) {
                $identity()->where('value', $old)->delete();
            }
            if ($new !== null) {
                $this->remember($contact, $field, $new);
            }
            $contact->forceFill([$field => $value, $field.'_bidx' => $new] + ($field === self::PHONE ? self::country($contact, $before, $value) : []))->save();
            $reset = $this->resetConsents($workspace, $contact, $field, $userId);
            if ($field === self::PHONE) {
                $this->resetPhone($contact);
            }
            $mask = fn (?string $v): ?string => $v === null || $v === '' ? null : ($field === self::PHONE ? Pii::maskPhone($v) : Pii::maskEmail($v));
            $this->audit->handle($field === self::PHONE ? 'contact.phone_changed' : 'contact.email_changed', $contact, ['before' => $mask($before), 'after' => $mask($value)]
                + ($reset === [] ? [] : ['consents_reset' => $reset]), $workspace->id, null, $userId);

            return true;
        });
        if ($changed) {
            SegmentSignals::profileChanged($workspace->id, $contact->id);
        }

        return $changed;
    }

    private static function bidx(string $workspaceId, string $field, string $value): string
    {
        return $field === self::PHONE ? BlindIndex::phone($workspaceId, $value) : BlindIndex::email($workspaceId, $value);
    }

    /** El teléfono del contacto es siempre el último desde el que escribió (`InboundHandler`, 0.75.0). */
    private function wroteFromIt(Contact $contact): bool
    {
        return DB::table('conversations as v')->join('channel_accounts as a', 'a.id', '=', 'v.channel_account_id')
            ->where('v.workspace_id', $contact->workspace_id)->where('v.contact_id', $contact->id)
            ->whereIn('a.channel', ['whatsapp', 'sms'])->whereNotNull('v.last_inbound_at')->exists();
    }

    private function remember(Contact $contact, string $field, string $bidx): void
    {
        ContactIdentity::query()->insertOrIgnore([
            'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $contact->workspace_id, 'contact_id' => $contact->id,
            'type' => $field.'_hash', 'value' => $bidx, 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
    }

    /**
     * El país decide el horario legal: sigue al número si no había país o si era el del número anterior.
     *
     * @return array<string, string|null>
     */
    private static function country(Contact $contact, ?string $before, ?string $after): array
    {
        $current = $contact->getAttribute('country');
        $next = $after !== null ? PhoneContact::countryOf($after) : null;
        if ($next === null || $next === $current || ($current !== null && ($before === null || PhoneContact::countryOf($before) !== $current))) {
            return [];
        }

        return ['country' => $next, 'timezone' => null];
    }

    /**
     * El dato nuevo empieza sin permiso de promociones: se quita el que era del anterior y queda la constancia. Una baja no se
     * toca: quien pidió no recibir más tampoco recibe en su número nuevo.
     *
     * @return list<string> canales que quedaron sin permiso
     */
    private function resetConsents(Workspace $workspace, Contact $contact, string $field, ?string $userId): array
    {
        $query = fn () => DB::table('contact_consents')->where('workspace_id', $workspace->id)->where('contact_id', $contact->id)
            ->whereIn('channel', self::CONSENTS[$field])->where('purpose', 'marketing')->whereIn('status', ['granted', 'pending_double_optin']);
        $rows = $query()->get(['id', 'channel', 'legal_text_version']);
        foreach ($rows as $row) {
            ConsentEvent::query()->create([
                'workspace_id' => $workspace->id, 'contact_id' => $contact->id, 'channel' => $row->channel, 'purpose' => 'marketing',
                'action' => 'reset', 'source' => 'address_changed', 'legal_text_version' => $row->legal_text_version,
                'evidence' => array_filter(['user_id' => $userId]) ?: null, 'occurred_at' => now(),
            ]);
        }
        $query()->delete();

        return array_values($rows->pluck('channel')->map(fn ($c) => (string) $c)->unique()->all());
    }

    /** Lo que valía para el número anterior: la ventana de 24 horas de WhatsApp y el permiso para llamarlo. */
    private function resetPhone(Contact $contact): void
    {
        DB::table('conversations')->where('workspace_id', $contact->workspace_id)->where('contact_id', $contact->id)
            ->whereIn('channel_account_id', DB::table('channel_accounts')->where('workspace_id', $contact->workspace_id)->where('channel', 'whatsapp')->pluck('id')->all())
            ->update(['window_expires_at' => null]);
        DB::table('call_permissions')->where('workspace_id', $contact->workspace_id)->where('contact_id', $contact->id)->delete();
    }
}
