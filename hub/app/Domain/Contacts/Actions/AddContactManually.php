<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Actions;

use App\Domain\Consent\Actions\ConsentTexts;
use App\Domain\Consent\Actions\RecordConsent;
use App\Domain\Contacts\Data\CaptureInput;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Una persona que el equipo agrega a mano (K1, modulos.md M03): quien llama a la clínica, el cliente que entra a la
 * tienda, el contacto que se apunta para una cita o un lead. Usa la misma identidad que todo lo demás
 * (`CaptureContact` → `IdentityResolver`): si ya existe alguien con ese WhatsApp o correo, se une con esa persona y no se
 * duplica; el nombre solo llena lo que falta.
 *
 * El permiso de promociones nunca se marca solo: cada canal que el equipo marca lleva cómo lo dio la persona
 * (`HOW`) y una nota opcional, y queda como prueba en `consent_events` con la fuente `manual`, quién lo registró y
 * el texto legal vigente (cumplimiento.md §3). A una persona que ya existía solo le registra el permiso quien puede
 * otorgarlo a mano en el perfil (`ws.manageWorkspace`): así nadie lo cambia por la puerta de «agregar».
 */
final class AddContactManually
{
    /** Cómo dio la persona el permiso. */
    public const HOW = ['in_person', 'phone_call', 'written', 'message', 'other'];

    public const CHANNELS = ['whatsapp', 'email', 'sms'];

    public function __construct(
        private readonly CaptureContact $capture,
        private readonly RecordConsent $consents,
        private readonly ConsentTexts $texts,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  array<string, array{how: string, note?: string|null}>  $permissions  canal → cómo y nota
     * @return array{contact: Contact, created: bool, consents: list<string>, skipped: list<string>}
     */
    public function handle(Workspace $workspace, ?string $name, ?string $phone, ?string $email, array $permissions, ?string $userId, bool $mayGrantExisting): array
    {
        [$first, $last] = self::splitName($name);

        return DB::transaction(function () use ($workspace, $first, $last, $phone, $email, $permissions, $userId, $mayGrantExisting): array {
            $result = $this->capture->handle($workspace, null, new CaptureInput(
                source: 'manual',
                email: $email,
                phone: $phone,
                firstName: $first,
                lastName: $last,
                verified: true, // lo carga el equipo
            ));
            $contact = $result->contact;
            $created = ! $result->wasKnown;
            if ($created && $contact->first_source === null) {
                // `by` (id público de quien lo agregó) deja que un agente vea a las personas que él mismo agregó (ContactAccess).
                $contact->forceFill(['first_source' => array_filter(['channel' => 'manual', 'via' => 'team', 'by' => $userId !== null ? 'usr_'.$userId : null, 'at' => now()->toIso8601String()])])->save();
            }

            $granted = [];
            $skipped = [];
            $now = CarbonImmutable::now();
            foreach ($permissions as $channel => $permission) {
                if (! in_array($channel, self::CHANNELS, true) || ! in_array($permission['how'] ?? null, self::HOW, true)) {
                    continue;
                }
                $address = $channel === 'email' ? $contact->email : $contact->phone;
                if ($address === null || $address === '') {
                    $skipped[] = $channel; // no se consiente un canal sin su dirección

                    continue;
                }
                if (! $created && ! $mayGrantExisting) {
                    $skipped[] = $channel;

                    continue;
                }
                $this->consents->handle($workspace, $contact->id, $channel, 'marketing', 'granted', 'manual', $this->texts->latest($workspace, $channel)?->version, $now, array_filter([
                    'how' => $permission['how'],
                    'note' => isset($permission['note']) && trim((string) $permission['note']) !== '' ? mb_substr(trim((string) $permission['note']), 0, 500) : null,
                    'user_id' => $userId,
                ]), authoritative: $mayGrantExisting);
                $granted[] = $channel;
            }

            $this->audit->handle($created ? 'contact.created_manually' : 'contact.added_manually_existing', $contact, array_filter([
                'consents' => $granted,
                'skipped' => $skipped,
            ]), $workspace->id, userId: $userId); // desde Claude o ChatGPT no hay sesión: la persona viene de la conexión (0.90.0)

            return ['contact' => $contact->refresh(), 'created' => $created, 'consents' => $granted, 'skipped' => $skipped];
        });
    }

    /**
     * «Ana María Gómez» → [«Ana María», «Gómez»]; un nombre solo va como nombre de pila.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function splitName(?string $name): array
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', (string) $name));
        if ($clean === '') {
            return [null, null];
        }
        $parts = explode(' ', $clean);
        if (count($parts) === 1) {
            return [$parts[0], null];
        }
        $last = array_pop($parts);

        return [implode(' ', $parts), $last];
    }
}
