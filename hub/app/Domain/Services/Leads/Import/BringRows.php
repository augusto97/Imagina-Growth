<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Contacts\Support\ContactName;
use App\Domain\Contacts\Support\PhoneContact;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Services\Leads\Models\LeadImportRow;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Guarda lo que decidió `Planner` (0.92.0, docs/diseno/venta-en-el-chat.md §8). **Entra en silencio**: escribe las filas y nada más. No
 * pasa por `CaptureLead`, `ChangeLeadStage` ni `LeadWriter`, no emite eventos y no encola nada, así que no hay a quién callar: ni avisos,
 * ni automatizaciones, ni webhooks, ni conversiones, ni puntos (`SilenceInventoryTest`, `SilentImportTest`).
 *
 * A quien ya estaba solo le llena lo vacío, y cada cosa que llena queda anotada para poder deshacerla. Nadie queda con permiso para
 * promociones: un archivo de otro programa no dice cómo se consiguió.
 */
final class BringRows
{
    /** Lo que se le puede llenar a quien ya estaba. */
    private const FILLED = ['first_name', 'last_name', 'name_source', 'phone', 'email', 'city', 'country'];

    /** @var list<array<string, mixed>> */
    private array $activities = [];

    /** @var list<array<string, mixed>> */
    private array $rows = [];

    /** @var array<string, Contact> las personas que cambiaron en el lote: su huella se calcula al final */
    private array $touched = [];

    private readonly CarbonImmutable $at;

    public function __construct(private readonly Workspace $workspace, private readonly LeadImport $import, private readonly Planner $planner)
    {
        $this->at = CarbonImmutable::instance($import->started_at ?? now());
    }

    public function bring(Step $step, Here $here): void
    {
        if (! $step->enters()) {
            return;
        }
        [, $phones, $emails] = $this->planner->reach($step->who);
        $phones = array_values(array_filter($phones, fn (string $phone) => ! $here->takenBy($here->phoneIndex($phone), $step->contact)));
        $emails = array_values(array_filter($emails, fn (string $email) => ! $here->takenBy($here->emailIndex($email), $step->contact)));
        [$contact, $isNew, $filled] = $this->person($step, $here, $phones, $emails);
        $lead = $step->lead;
        $need = null;
        if ($step->outcome === Step::CREATED) {
            $need = BroughtNote::need($step->row);
            $lead = $this->lead($step, $contact, $need);
        } elseif ($step->outcome === Step::COMPLETED && $lead !== null) {
            $filled['lead'] = $this->complete($lead, $step);
        }
        if ($lead === null) {
            return; // no pasa: una que se anota o se completa siempre tiene en cuál
        }
        $here->remember($step->who, $contact, $step->state === 'open' ? $lead : null);

        $row = $step->row;
        $this->log($lead, 'imported', array_filter(['import' => $this->import->publicId(), 'from' => $this->import->source, 'ref' => $row->id, 'pipeline' => $row->pipeline, 'stage' => $row->stage, 'status' => $row->status,
            'outcome' => $step->outcome === Step::CREATED ? null : $step->outcome, 'reason' => $step->dated ? null : $step->why], fn (?string $v) => $v !== null && $v !== ''), $this->at);
        $note = BroughtNote::text($step, $this->import, $this->workspace->currency, $this->workspace->timezone, $need !== null, $contact->phone, $contact->email, $phones, $emails);
        if ($note !== null) {
            $this->log($lead, 'note', ['body' => encrypt($note), 'import' => $this->import->publicId()], $this->at);
        }
        $this->rows[] = [
            'workspace_id' => $this->workspace->id, 'lead_import_id' => $this->import->id, 'line' => $row->line, 'ref' => $this->planner->ref($row), 'outcome' => $step->outcome, 'contact_id' => $contact->id, 'lead_id' => $lead->id,
            'new_contact' => $isNew, 'lead_mark' => $step->outcome === Step::CREATED ? Marks::lead($lead) : null, 'contact_mark' => null, 'filled' => array_filter($filled) === [] ? null : Crypt::encryptString((string) json_encode(array_filter($filled))),
            'created_at' => $this->at,
        ];
    }

    /** Guarda juntas las historias y lo que hizo cada fila del lote. */
    public function flush(): void
    {
        foreach (array_chunk($this->activities, 500) as $chunk) {
            LeadActivity::query()->insert($chunk);
        }
        foreach ($this->rows as &$row) {
            if ($row['new_contact']) {
                $row['contact_mark'] = Marks::contact($this->touched[$row['contact_id']]);
                unset($this->touched[$row['contact_id']]);
            }
        }
        unset($row);
        foreach (array_chunk($this->rows, 500) as $chunk) {
            LeadImportRow::query()->insert($chunk);
        }
        // Alguien que entró en un lote anterior y al que esta fila le llenó algo más: sigue siendo lo que trajo el archivo.
        foreach ($this->touched as $contact) {
            LeadImportRow::query()->where('lead_import_id', $this->import->id)->where('contact_id', $contact->id)->where('new_contact', true)->update(['contact_mark' => Marks::contact($contact)]);
        }
        $this->activities = $this->rows = $this->touched = [];
    }

    /**
     * La persona, nueva o la que ya estaba con lo que le faltaba.
     *
     * @param  list<string>  $phones  los suyos en todo el archivo que no son de nadie más
     * @param  list<string>  $emails
     * @return array{Contact, bool, array<string, mixed>} y lo que se llenó, si ya estaba
     */
    private function person(Step $step, Here $here, array $phones, array $emails): array
    {
        $person = $step->row->person;
        $isNew = $step->contact === null;
        $contact = $step->contact ?? new Contact(['workspace_id' => $this->workspace->id, 'lifecycle_stage' => 'lead', 'first_seen_at' => $step->createdAt]);
        $before = array_map($contact->getAttribute(...), self::FILLED);
        $empty = fn (string $field): bool => in_array($contact->getAttribute($field), [null, ''], true);

        if (! ContactName::replaceProvisional($contact, $person->first, $person->last) && $empty('first_name') && $empty('last_name')) {
            [$contact->first_name, $contact->last_name] = [$person->first, $person->last];
        }
        $phone = array_values(array_filter($phones, RowReader::isMobile(...)))[0] ?? $phones[0] ?? null;
        if ($phone !== null && $empty('phone')) {
            [$contact->phone, $contact->phone_bidx] = [$phone, $here->phoneIndex($phone)];
        }
        if ($emails !== [] && $empty('email')) {
            [$contact->email, $contact->email_bidx] = [$emails[0], $here->emailIndex($emails[0])];
        }
        foreach (['city' => $person->city, 'country' => $person->country ?? ($isNew && $phone !== null ? PhoneContact::countryOf($phone) : null)] as $field => $value) {
            if ($value !== null && $empty($field)) {
                $contact->setAttribute($field, $value);
            }
        }
        $tags = (array) ($contact->getAttribute('tags') ?? []);
        $newTags = array_values(array_diff($person->tags, $tags));
        if ($newTags !== []) {
            $contact->setAttribute('tags', [...$tags, ...$newTags]);
        }
        if ($contact->first_name !== null && ($contact->isDirty('first_name') || $contact->isDirty('last_name'))) {
            $contact->setAttribute('name_prefix_bidx', IdentityResolver::namePrefixes($this->workspace->id, $contact->first_name.' '.($contact->last_name ?? '')));
        }
        $changed = [];
        foreach (self::FILLED as $i => $field) {
            if ($contact->getAttribute($field) !== $before[$i]) {
                $changed[$field] = [$before[$i], $contact->getAttribute($field)];
            }
        }
        if ($isNew || $contact->isDirty()) {
            $contact->save();
            $this->touched[$contact->id] = $contact;
        }
        if ($isNew) {
            // Lo primero que haga aquí no es que «llegó»: ya estaba. Sin esta marca saldría un `contact.created` (`FanOutWebhooks`).
            Cache::put('webhooks:contact_created:'.$contact->id, 1, 86400);
        }
        $identities = $this->identify($contact, $here, $phones, $emails);

        return [$contact, $isNew, $isNew ? [] : ['contact' => $changed, 'tags' => $newTags, 'identities' => $identities]];
    }

    /**
     * Todos sus teléfonos y correos la reconocen: si escribe desde el segundo número, es ella.
     *
     * @param  list<string>  $phones
     * @param  list<string>  $emails
     * @return list<string> los que se agregaron
     */
    private function identify(Contact $contact, Here $here, array $phones, array $emails): array
    {
        $new = [];
        foreach ([['phone_hash', $phones, $here->phoneIndex(...)], ['email_hash', $emails, $here->emailIndex(...)]] as [$type, $values, $index]) {
            foreach ($values as $value) {
                $hash = $index($value);
                if (! $here->takenBy($hash, null)) {
                    ContactIdentity::query()->create(['workspace_id' => $this->workspace->id, 'contact_id' => $contact->id, 'type' => $type, 'value' => $hash, 'first_seen_at' => $this->at, 'last_seen_at' => $this->at]);
                    $new[] = $hash;
                }
            }
        }
        $here->own($new, $contact);

        return $new;
    }

    private function lead(Step $step, Contact $contact, ?string $need): Lead
    {
        $row = $step->row;
        $lead = new Lead([
            'workspace_id' => $this->workspace->id, 'pipeline_id' => $step->pipeline, 'contact_id' => $contact->id, 'stage' => $step->stage, 'stage_changed_at' => $this->at, 'service' => $row->service, 'value_ws' => $row->value,
            'owner_id' => $step->owner, 'source' => ['channel' => 'import', 'from' => $this->import->source], 'origin' => 'import', 'score' => 0, 'temperature' => 'cold', 'score_reasons' => [],
            // Ya lo habían atendido allá: no es un lead nuevo sin responder.
            'first_response_at' => $step->createdAt, 'last_activity_at' => $step->activeAt,
            'won_at' => $step->state === 'won' ? $step->closedAt : null, 'lost_at' => $step->state === 'lost' ? $step->closedAt : null, 'lost_reason_key' => $step->reasonKey, 'lost_reason' => $step->reason, 'next_step' => $step->next, 'next_step_at' => $step->nextAt,
            'brief' => $need !== null ? LeadBrief::edit(null, ['need' => $need], $step->createdAt->toIso8601String(), (string) $this->import->user_id)[0] : null,
        ]);
        $lead->forceFill(['imported_at' => $this->at, 'import_id' => $this->import->id, 'created_at' => $step->createdAt])->save();
        // Lo que pasó allá, con su fecha: solo si el archivo la dice.
        if ($step->born) {
            $this->log($lead, 'created', array_filter(['origin' => 'import', 'from' => $this->import->source, 'score' => 0, 'temperature' => 'cold', 'channel' => 'import', 'owner_id' => $step->owner], fn (mixed $v) => $v !== null), $step->createdAt);
        }
        if ($step->dated && $step->closedAt !== null) {
            $this->log($lead, 'imported', array_filter(['import' => $this->import->publicId(), 'from' => $this->import->source, 'outcome' => $step->state, 'reason' => $step->why], fn (?string $v) => $v !== null), $step->closedAt);
        }

        return $lead;
    }

    /**
     * Le llena a la venta que ya estaba aquí lo que no tenía. Su etapa y su actividad no cambian.
     *
     * @return array<string, mixed> lo que se llenó
     */
    private function complete(Lead $lead, Step $step): array
    {
        $row = $step->row;
        $filled = [];
        foreach (['service' => $row->service, 'value_ws' => $row->value, 'owner_id' => $step->owner] as $field => $value) {
            if ($value !== null && in_array($lead->getAttribute($field), [null, ''], true)) {
                $lead->setAttribute($field, $value);
                $filled[$field] = $value;
            }
        }
        if ($lead->next_step === null && $lead->next_step_at === null && ($step->next !== null || $step->nextAt !== null)) {
            $lead->fill(['next_step' => $step->next, 'next_step_at' => $step->nextAt]);
            $filled += ['next_step' => $step->next, 'next_step_at' => $step->nextAt?->getTimestamp()];
        }
        if ($lead->isDirty()) {
            $lead->save();
        }

        return $filled;
    }

    /** @param  array<string, mixed>  $data */
    private function log(Lead $lead, string $kind, array $data, CarbonImmutable $at): void
    {
        $this->activities[] = ['workspace_id' => $lead->workspace_id, 'lead_id' => $lead->id, 'kind' => $kind, 'actor' => 'system', 'data' => (string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE), 'created_at' => $at];
    }
}
