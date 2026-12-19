<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Contacts\Support\PhoneContact;
use App\Domain\Messaging\Coexistence\BusinessAppContacts;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use App\Support\Pii\BlindIndex;
use Illuminate\Support\Str;

/**
 * El BSUID de WhatsApp (0.69.9): el ID que Meta da a cada cliente por portafolio de negocio. Quien adoptó un nombre de
 * usuario puede escribir sin que Meta muestre su número: el webhook trae `from_user_id` y no `from`
 * (https://developers.facebook.com/documentation/business-messaging/whatsapp/business-scoped-user-ids). Con él se
 * encuentra o se crea el contacto (identidad `wa_bsuid`, la misma de la coexistencia) y se le responde por el campo
 * `recipient` de la Cloud API. Solo números oficiales (`meta_cloud`).
 */
final class WhatsAppUserId
{
    /** Código de país, punto, `ENT.` en los BSUID de una empresa con varios portafolios, y hasta 128 alfanuméricos. */
    public const PATTERN = '/^[A-Z]{2}\.(?:ENT\.)?[A-Za-z0-9]{1,128}$/';

    public static function valid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1;
    }

    /** El contacto con ese BSUID, o uno nuevo sin teléfono. Corre con el espacio de trabajo activo. */
    public static function contactFor(Workspace $workspace, string $userId): Contact
    {
        $contact = self::find($userId);
        if ($contact !== null) {
            return $contact;
        }
        $contact = Contact::query()->create([
            'workspace_id' => $workspace->id,
            'lifecycle_stage' => 'lead',
            'first_source' => ['channel' => 'whatsapp', 'via' => 'username', 'at' => now()->toIso8601String()],
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
        self::remember($workspace, $contact, $userId);

        return $contact;
    }

    /** Anota el BSUID del contacto (sin repetir), para responderle si un día Meta deja de mostrar su número. */
    public static function remember(Workspace $workspace, Contact $contact, string $userId): void
    {
        if (! self::valid($userId)) {
            return;
        }
        ContactIdentity::query()->insertOrIgnore([
            'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $workspace->id, 'contact_id' => $contact->id,
            'type' => BusinessAppContacts::BSUID, 'value' => $userId, 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
    }

    /**
     * La persona cambió su número o su BSUID (mensaje `system`, 0.69.9): el contacto del número o del BSUID de antes
     * recibe el BSUID nuevo y, si el número nuevo no es de otra persona, también la identidad de ese número, así lo que
     * escriba desde él llega al mismo chat y, si el contacto tenía el número de antes, queda con el nuevo (WhatsApp ya
     * le escribe ahí). Corre con el espacio de trabajo activo. Devuelve el contacto, o null.
     */
    public static function changed(Workspace $workspace, ?string $oldPhone, ?string $newPhone, ?string $oldUserId, ?string $userId): ?Contact
    {
        $contact = $oldPhone !== null ? PhoneContact::find($workspace, '+'.$oldPhone) : null;
        $contact ??= $oldUserId !== null ? self::find($oldUserId) : null;
        if ($contact === null) {
            return null;
        }
        if ($userId !== null) {
            self::remember($workspace, $contact, $userId);
        }
        $e164 = $newPhone !== null ? Phone::toE164('+'.$newPhone) : null;
        if ($e164 !== null && PhoneContact::find($workspace, $e164) === null) {
            $bidx = BlindIndex::phone($workspace->id, $e164);
            ContactIdentity::query()->insertOrIgnore([
                'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $workspace->id, 'contact_id' => $contact->id,
                'type' => 'phone_hash', 'value' => $bidx, 'first_seen_at' => now(), 'last_seen_at' => now(),
            ]);
            // WhatsApp ya le escribe al número nuevo: el contacto queda con él si tenía el de antes (o ninguno). El de
            // antes sigue como identidad, así los mensajes viejos siguen siendo suyos.
            $old = $oldPhone !== null ? Phone::toE164('+'.$oldPhone) : null;
            if ($contact->phone_bidx === null || ($old !== null && $contact->phone_bidx === BlindIndex::phone($workspace->id, $old))) {
                $contact->forceFill(['phone' => $e164, 'phone_bidx' => $bidx, 'country' => $contact->country ?? PhoneContact::countryOf($e164)])->save();
            }
        }

        return $contact;
    }

    /** El BSUID más reciente del contacto, o null. */
    public static function of(string $contactId): ?string
    {
        $value = ContactIdentity::query()->where('contact_id', $contactId)->where('type', BusinessAppContacts::BSUID)
            ->orderByDesc('last_seen_at')->value('value');

        return self::valid($value) ? (string) $value : null;
    }

    /** Índice para supresiones de un contacto sin teléfono (`suppressions.value_bidx`). */
    public static function bidx(string $workspaceId, string $userId): string
    {
        return BlindIndex::value($workspaceId, BusinessAppContacts::BSUID, $userId);
    }

    /** El índice del contacto en WhatsApp: el de su teléfono o, sin teléfono, el de su BSUID. */
    public static function addressBidx(string $workspaceId, Contact $contact): ?string
    {
        $phone = $contact->phone_bidx;
        if (is_string($phone) && $phone !== '') {
            return $phone;
        }
        $userId = self::of($contact->id);

        return $userId !== null ? self::bidx($workspaceId, $userId) : null;
    }

    private static function find(string $userId): ?Contact
    {
        $id = ContactIdentity::query()->where('type', BusinessAppContacts::BSUID)->where('value', $userId)->value('contact_id');
        $contact = is_string($id) ? Contact::query()->find($id) : null;
        for ($hops = 0; $contact !== null && is_string($contact->getAttribute('merged_into_id')) && $hops < 5; $hops++) {
            $contact = Contact::query()->find($contact->getAttribute('merged_into_id'));
        }
        if ($contact !== null) {
            ContactIdentity::query()->where('type', BusinessAppContacts::BSUID)->where('value', $userId)->update(['last_seen_at' => now()]);
        }

        return $contact;
    }
}
