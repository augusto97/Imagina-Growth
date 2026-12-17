<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Actions;

use App\Domain\Contacts\Actions\AddContactManually;
use App\Domain\Contacts\Actions\CaptureContact;
use App\Domain\Contacts\Data\CaptureInput;
use App\Domain\Contacts\Models\Contact;
use App\Domain\ImaginaBase\Models\BaseRecord;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Domain\ImaginaBase\Support\GrowthFields;
use App\Domain\ImaginaBase\Support\GrowthWriter;
use App\Domain\ImaginaBase\Support\ValueCodec;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * **Lo** que pasa en Growth cuando cambia un registro de una lista de Base (0.64.0):
 *
 * - `record.deleted`: el registro se olvida (`BaseRecord::DELETED`) y Growth no lo vuelve a crear solo («Reintentar»
 *   en la pantalla lo vuelve a llevar).
 * - `record.updated` de un registro enlazado: solo los campos de ida y vuelta que cambiaron y cuyo valor no es el que
 *   Growth mandó (la huella de `field_hashes`: el eco de nuestro propio envío no vuelve).
 * - `record.created` (o un cambio de un registro sin enlazar) con «crear desde Base»: un cliente nuevo con el correo o el
 *   WhatsApp del registro (`CaptureContact`, une si ya existe) o un lead nuevo de ese cliente (`LeadIntake`). Nunca
 *   pedidos.
 *
 * Todo con el candado del registro (`ibase:rec:{sync}:{registro}`): dos avisos del mismo registro no corren a la vez.
 */
final class ApplyBaseChange
{
    public const SOURCE = 'imagina_base';

    public function __construct(private readonly GrowthWriter $writer, private readonly CaptureContact $capture, private readonly LeadIntake $leads) {}

    /**
     * @param  array<string, mixed>  $cells  las celdas del registro (`f{id}` → valor) de los campos emparejados
     * @param  list<int>|null  $changed  los campos que cambiaron (`changes` del aviso) o null si no vino
     * @return string `deleted`, `updated`, `created`, `linked` o `ignored`
     */
    public function handle(BaseSync $sync, string $event, int $recordId, array $cells, ?array $changed): string
    {
        $workspace = Workspace::query()->find($sync->workspace_id);
        if ($workspace === null || ! $sync->enabled) {
            return 'ignored';
        }

        return Cache::lock('ibase:rec:'.$sync->id.':'.$recordId, 30)->block(10, function () use ($workspace, $sync, $event, $recordId, $cells, $changed): string {
            $link = BaseRecord::query()->where('sync_id', $sync->id)->where('record_id', $recordId)->first();
            if ($event === 'record.deleted') {
                if ($link === null) {
                    return 'ignored';
                }
                $link->forceFill(['record_id' => null, 'error' => BaseRecord::DELETED, 'field_hashes' => null, 'failed_at' => null, 'failures' => 0])->save();

                return 'deleted';
            }
            if ($link !== null) {
                return $this->update($workspace, $sync, $link, $cells, $event === 'record.updated' ? $changed : null) ? 'updated' : 'ignored';
            }
            if (! $sync->create_from_base || $sync->source === BaseSync::ORDERS) {
                return 'ignored';
            }

            return $this->create($workspace, $sync, $recordId, $cells);
        });
    }

    /**
     * @param  array<string, mixed>  $cells
     * @param  list<int>|null  $changed
     */
    private function update(Workspace $workspace, BaseSync $sync, BaseRecord $link, array $cells, ?array $changed): bool
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $stored = (array) $link->field_hashes;
        $values = [];
        $hashes = [];
        foreach ($sync->mapping() as $m) {
            $catalog = GrowthFields::find($sync->source, $m['growth']);
            $cell = 'f'.$m['field_id'];
            if ($m['direction'] !== 'both' || $catalog === null || ! $catalog['both']) {
                continue;
            }
            if ($changed !== null ? ! in_array($m['field_id'], $changed, true) : ! array_key_exists($cell, $cells)) {
                continue;
            }
            $value = ValueCodec::fromBase($catalog['kind'], $sync->meta($m['field_id']), $cells[$cell] ?? null, $tz);
            $hash = ValueCodec::hash($catalog['kind'], $value);
            $key = $m['growth'].'@'.$m['field_id'];
            if (($stored[$key] ?? null) === $hash) {
                continue; // es lo que Growth mandó
            }
            $values[$m['growth']] = $value;
            $hashes[$m['growth']] = [$key, $hash];
        }
        if ($values === []) {
            return false;
        }
        $result = $this->write($workspace, $sync, (string) $link->source_id, $values);
        if ($result === null) {
            return false;
        }
        foreach ($result['applied'] as $growth) {
            [$key, $hash] = $hashes[$growth];
            $stored[$key] = $hash;
        }
        foreach ($result['rejected'] as $growth) {
            unset($stored[$hashes[$growth][0]]); // el envío siguiente deja en Base el valor de Growth
        }
        $link->forceFill(['field_hashes' => $stored, 'synced_at' => now()])->save();
        if ($result['rejected'] !== []) {
            DB::table($sync->source === BaseSync::CONTACTS ? 'contacts' : 'leads')->where('workspace_id', $sync->workspace_id)->where('id', $link->source_id)->update(['updated_at' => now()]);
        }

        return $result['applied'] !== [];
    }

    /** @param  array<string, mixed>  $cells */
    private function create(Workspace $workspace, BaseSync $sync, int $recordId, array $cells): string
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $read = function (BaseSync $from, string $growth) use ($cells, $tz): mixed {
            $fieldId = $from->fieldFor($growth);
            $catalog = GrowthFields::find($from->source, $growth);

            return $fieldId === null || $catalog === null ? null : ValueCodec::fromBase($catalog['kind'], $from->meta($fieldId), $cells['f'.$fieldId] ?? null, $tz);
        };
        if ($read($sync, 'growth_id') !== null) {
            return 'ignored'; // nació en Growth: lo enlaza el envío
        }
        $contact = null;
        if ($sync->source === BaseSync::LEADS) {
            $contact = $this->contactFromRelation($sync, $read($sync, 'contact'));
        }
        $contact ??= $this->captureContact($workspace, $read($sync, 'email'), $read($sync, 'phone'), $read($sync, 'name'), $read($sync, 'first_name'), $read($sync, 'last_name'));
        if ($contact === null) {
            return 'ignored';
        }
        $sourceId = $contact->id;
        if ($sync->source === BaseSync::LEADS) {
            $service = $read($sync, 'service');
            $value = $read($sync, 'value');
            $leadId = $this->leads->capture(new LeadIntakeInput(
                workspaceId: $workspace->id,
                contactId: $contact->id,
                origin: 'api',
                originRef: 'base:'.$sync->list_id.':'.$recordId,
                service: is_string($service) ? mb_substr($service, 0, 160) : null,
                value: is_numeric($value) ? number_format((float) $value, 2, '.', '') : null,
                source: ['channel' => self::SOURCE],
            ));
            if ($leadId === null) {
                return 'ignored';
            }
            $sourceId = $leadId;
        }
        $existing = BaseRecord::query()->where('sync_id', $sync->id)->where('source_id', $sourceId)->first();
        if ($existing !== null && $existing->record_id !== null && $existing->record_id !== $recordId) {
            return 'ignored'; // ya está en Base como otro registro: no se enlaza dos veces
        }
        DB::table('base_records')->upsert([[
            'workspace_id' => $sync->workspace_id, 'sync_id' => $sync->id, 'source_id' => $sourceId, 'record_id' => $recordId,
            'field_hashes' => json_encode((object) []), 'origin' => 'base', 'synced_at' => now(), 'error' => null, 'failed_at' => null, 'failures' => 0,
        ]], ['sync_id', 'source_id'], ['record_id', 'field_hashes', 'origin', 'synced_at', 'error', 'failed_at', 'failures']);
        $link = BaseRecord::query()->where('sync_id', $sync->id)->where('source_id', $sourceId)->firstOrFail();
        $this->update($workspace, $sync, $link, $cells, null);

        return 'created';
    }

    /** El cliente de un lead por el campo «Cliente» (el registro de la lista de clientes que ya está enlazado). */
    private function contactFromRelation(BaseSync $sync, mixed $ids): ?Contact
    {
        $ids = array_values(array_filter((array) $ids, 'is_numeric'));
        $contacts = BaseSync::query()->where('connection_id', $sync->connection_id)->where('source', BaseSync::CONTACTS)->first();
        if ($ids === [] || $contacts === null) {
            return null;
        }
        $id = BaseRecord::query()->where('sync_id', $contacts->id)->whereIn('record_id', array_map('intval', $ids))->value('source_id');

        return $id !== null ? Contact::query()->whereNull('merged_into_id')->whereKey((string) $id)->first() : null;
    }

    private function captureContact(Workspace $workspace, mixed $email, mixed $phone, mixed $name, mixed $first, mixed $last): ?Contact
    {
        if (! is_string($first) && ! is_string($last) && is_string($name)) {
            [$first, $last] = AddContactManually::splitName($name);
        }
        try {
            $result = $this->capture->handle($workspace, null, new CaptureInput(
                source: self::SOURCE,
                email: is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? mb_strtolower($email) : null,
                phone: is_string($phone) && trim($phone) !== '' ? $phone : null,
                firstName: is_string($first) ? mb_substr($first, 0, 120) : null,
                lastName: is_string($last) ? mb_substr($last, 0, 120) : null,
                country: $workspace->country,
                verified: true, // aviso firmado de Imagina Base
            ));
        } catch (InvalidArgumentException) {
            return null;
        }
        $contact = $result->contact;
        if (! $result->wasKnown && $contact->first_source === null) {
            $contact->forceFill(['first_source' => ['channel' => self::SOURCE, 'via' => 'base', 'at' => now()->toIso8601String()]])->save();
        }

        return $contact;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{applied: list<string>, rejected: list<string>}|null
     */
    private function write(Workspace $workspace, BaseSync $sync, string $sourceId, array $values): ?array
    {
        if ($sync->source === BaseSync::CONTACTS) {
            $contact = Contact::query()->find($sourceId);

            return $contact !== null && $contact->merged_into_id === null ? $this->writer->contact($contact, $values) : null;
        }
        if ($sync->source === BaseSync::LEADS) {
            $lead = Lead::query()->find($sourceId);

            return $lead !== null ? $this->writer->lead($workspace, $lead, $values) : null;
        }

        return null;
    }
}
