<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Contacts\Support\ContactTables;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Services\Leads\Models\LeadImportRow;
use App\Domain\Sheets\Exports\ExportEvents;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deshace un embudo traído (0.92.0): **quita solo lo que trajo y nadie tocó.** Una venta que alguien movió, a la que le escribieron una
 * nota, una tarea, una cotización o un cobro ya es del negocio y se queda; una persona que ya escribió, compró o agendó, también. A quien
 * ya estaba se le devuelve lo que se le llenó, si sigue igual. De lo que se deja se dice cuánto y por qué.
 *
 * Va por tandas y en orden: primero las ventas, después las personas y al final las etapas que se crearon. Cada tanda guarda en la misma
 * transacción hasta dónde iba, así que se puede cortar y seguir.
 */
final class UndoLeads
{
    private const BATCH = 200;

    /** Lo que es de la venta y se va con ella. */
    public const WITH_LEAD = ['lead_activities', 'lead_assistant_marks'];

    /** Lo que dice que alguien ya la trabajó aquí (columna `lead_id`): con una fila en cualquiera de estas, se queda. */
    public const WORKED = ['lead_tasks', 'appointments', 'quotes', 'sales_quotes', 'payment_links', 'booking_holds', 'survey_requests', 'landing_submissions', 'form_submissions', 'lead_ad_leads', 'whatsapp_link_hits', 'lead_files'];

    /** Lo que tiene cualquier persona recién traída (sus datos, sus grupos, su fila en la hoja de Google): no dice que haya hecho algo aquí. */
    private const WITH_PERSON = ['contact_identities', 'segment_memberships', 'lead_import_rows', 'sheet_rows'];

    /** Cuántas de las que se dejan se listan, con su porqué. */
    private const LISTED = 50;

    public const START = ['phase' => 'leads', 'after' => 0, 'leads' => 0, 'kept_leads' => 0, 'people' => 0, 'kept_people' => 0, 'restored' => 0, 'stages' => 0, 'kept_stages' => [], 'why' => [], 'left' => []];

    public function __construct(private readonly BringStages $stages) {}

    /** Una tanda. Devuelve false cuando ya no queda nada por hacer. */
    public function step(LeadImport $import, Workspace $workspace): bool
    {
        return DB::transaction(function () use ($import, $workspace): bool {
            $import->setRawAttributes((array) LeadImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
            if ($import->status !== 'undoing') {
                return false;
            }
            $state = $import->undo ?? self::START;
            $rows = match ($state['phase']) {
                'leads' => $this->rows($import, $state['after'])->get(),
                'people' => $this->rows($import, $state['after'])->where(fn ($q) => $q->where('new_contact', true)->orWhereNotNull('filled'))->get(),
                default => null,
            };
            if ($rows === null) {
                $stages = $this->stages->undo($import);
                $import->forceFill(['undo' => ['phase' => 'done', 'stages' => $stages['removed'], 'kept_stages' => $stages['kept']] + $state])->save();

                return false;
            }
            $last = $rows->last();
            if ($last === null) {
                $state = ['phase' => $state['phase'] === 'leads' ? 'people' : 'stages', 'after' => 0] + $state;
            } else {
                $state = $state['phase'] === 'leads' ? $this->leads($import, $workspace, $rows, $state) : $this->people($import, $workspace, $rows, $state);
                $state['after'] = $last->id;
            }
            $import->forceFill(['undo' => $state])->save();

            return true;
        });
    }

    /** @return Builder<LeadImportRow> */
    private function rows(LeadImport $import, int $after): Builder
    {
        return LeadImportRow::query()->where('lead_import_id', $import->id)->where('id', '>', $after)->orderBy('id')->limit(self::BATCH);
    }

    /**
     * @param  Collection<int, LeadImportRow>  $rows
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function leads(LeadImport $import, Workspace $workspace, Collection $rows, array $state): array
    {
        $ids = array_values(array_unique(array_filter($rows->pluck('lead_id')->all())));
        $leads = Lead::query()->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
        $mine = $import->publicId();
        $worked = [];
        foreach (self::WORKED as $table) {
            $worked += array_flip(DB::table($table)->where('workspace_id', $workspace->id)->whereIn('lead_id', $ids)->distinct()->pluck('lead_id')->all());
        }
        // Cualquier cosa que haya pasado en su historia además de llegar.
        $moved = array_flip(DB::table('lead_activities')->where('workspace_id', $workspace->id)->whereIn('lead_id', $ids)->where('kind', '!=', 'created')
            ->where(fn ($q) => $q->whereNull('data->import')->orWhere('data->import', '!=', $mine))->distinct()->pluck('lead_id')->all());

        $gone = [];
        foreach ($rows as $row) {
            $lead = $leads[$row->lead_id] ?? null;
            if ($row->outcome !== 'created' || $lead === null) {
                continue;
            }
            $why = match (true) {
                isset($worked[$lead->id]) => 'worked',
                isset($moved[$lead->id]), Marks::lead($lead) !== $row->lead_mark => 'moved',
                default => null,
            };
            if ($why === null) {
                $gone[] = $lead->id;
                $row->undone = 'removed';
                $state['leads']++;
            } else {
                $row->undone = 'kept';
                $state['kept_leads']++;
                $state['why'][$why] = ($state['why'][$why] ?? 0) + 1;
                if (count($state['left']) < self::LISTED) {
                    $state['left'][] = ['lead' => $lead->publicId(), 'why' => $why];
                }
            }
        }
        foreach ($rows as $row) {
            $lead = $leads[$row->lead_id] ?? null;
            if ($row->outcome === 'completed' && $lead !== null) {
                $this->restoreLead($lead, $row, $mine);
                $row->undone = 'restored';
            }
            // Lo que se anotó en otra venta corre la suerte de esa: solo queda si la trajo este archivo y alguien ya la tocó.
            $row->undone ??= $row->outcome === 'joined' && $lead !== null && $lead->import_id === $import->id && ! in_array($lead->id, $gone, true) ? 'kept' : 'gone';
            // Lo que se quitó se puede volver a traer.
            $row->ref = in_array($row->undone, ['removed', 'restored', 'gone'], true) ? null : $row->ref;
            $row->save();
        }
        if ($gone !== []) {
            foreach (self::WITH_LEAD as $table) {
                DB::table($table)->where('workspace_id', $workspace->id)->whereIn('lead_id', $gone)->delete();
            }
            $this->forget($workspace->id, $gone);
            Lead::query()->whereIn('id', $gone)->delete();
            ExportEvents::many($workspace->id, 'lead', $gone); // su fila en la hoja de Google se vacía, como la de cualquiera que se quita
        }

        return $state;
    }

    /** A la que ya estaba se le quita lo que se le llenó, si nadie lo ha cambiado, y lo que se le anotó. */
    private function restoreLead(Lead $lead, LeadImportRow $row, string $import): void
    {
        $filled = $row->filled['lead'] ?? [];
        $same = fn (string $field): bool => array_key_exists($field, $filled) && match ($field) {
            'next_step_at' => $lead->next_step_at?->getTimestamp() === $filled[$field],
            'value_ws' => $lead->value_ws !== null && (float) $lead->value_ws === (float) $filled[$field],
            default => $lead->getAttribute($field) === $filled[$field],
        };
        foreach (['service', 'value_ws', 'owner_id'] as $field) {
            if ($same($field)) {
                $lead->setAttribute($field, null);
            }
        }
        if ($same('next_step') && $same('next_step_at')) {
            $lead->fill(['next_step' => null, 'next_step_at' => null]);
        }
        if ($lead->isDirty()) {
            $lead->save();
        }
        DB::table('lead_activities')->where('workspace_id', $lead->workspace_id)->where('lead_id', $lead->id)->where('data->import', $import)->delete();
    }

    /**
     * @param  Collection<int, LeadImportRow>  $rows
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function people(LeadImport $import, Workspace $workspace, Collection $rows, array $state): array
    {
        $ids = array_values(array_unique(array_filter($rows->pluck('contact_id')->all())));
        $contacts = Contact::query()->withTrashed()->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
        // Las que creó este archivo se quitan o se quedan enteras; a las demás se les devuelve lo suyo.
        $new = array_flip(LeadImportRow::query()->where('lead_import_id', $import->id)->whereIn('contact_id', $ids)->where('new_contact', true)->pluck('contact_id')->all());
        $busy = $this->busy($workspace->id, array_map(strval(...), array_keys($new)), $import->id);

        $gone = [];
        foreach ($rows as $row) {
            $contact = $contacts[$row->contact_id] ?? null;
            if ($contact === null) {
                continue;
            }
            if (! isset($new[$contact->id])) {
                $state['restored'] += $this->restorePerson($contact, $row) ? 1 : 0;

                continue;
            }
            if (! $row->new_contact) {
                continue;
            }
            $why = match (true) {
                isset($busy[$contact->id]), $contact->last_seen_at !== null, $contact->trashed() => 'active',
                Marks::contact($contact) !== $row->contact_mark => 'edited',
                default => null,
            };
            if ($why === null) {
                $gone[] = $contact->id;
                $state['people']++;
            } else {
                $state['kept_people']++;
            }
        }
        if ($gone !== []) {
            DB::table('contact_identities')->where('workspace_id', $workspace->id)->whereIn('contact_id', $gone)->delete();
            DB::table('segment_memberships')->where('workspace_id', $workspace->id)->whereIn('contact_id', $gone)->delete();
            LeadImportRow::query()->whereIn('contact_id', $gone)->update(['contact_id' => null]);
            $this->forget($workspace->id, $gone);
            Contact::query()->whereIn('id', $gone)->forceDelete();
            ExportEvents::many($workspace->id, 'contact', $gone);
        }

        return $state;
    }

    /**
     * Quiénes de ellas ya tienen algo aquí: un chat, un pedido, una cita, un permiso, una venta que se quedó… Mira todas las tablas que
     * guardan a una persona (`ContactTables`, el único lugar que las lista).
     *
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    private function busy(string $workspaceId, array $ids, string $importId): array
    {
        if ($ids === []) {
            return [];
        }
        $busy = [];
        $has = function (string $table, string $column) use ($workspaceId, $ids, &$busy): void {
            $busy += array_flip(DB::table($table)->where('workspace_id', $workspaceId)->whereIn($column, $ids)->distinct()->pluck($column)->all());
        };
        foreach (array_diff(ContactTables::known(), self::WITH_PERSON, ['referrals', 'audience_members']) as $table) {
            $has($table, 'contact_id');
        }
        $busy += array_flip(DB::table('audience_members as m')->join('audience_syncs as s', 's.id', '=', 'm.audience_sync_id')->where('s.workspace_id', $workspaceId)->whereIn('m.contact_id', $ids)->distinct()->pluck('m.contact_id')->all());
        foreach ([['referrals', 'referrer_contact_id'], ['referrals', 'friend_contact_id'], ['contact_not_duplicates', 'other_id'], ['contact_merges', 'winner_id'], ['contact_merges', 'loser_id'], ['contacts', 'merged_into_id']] as [$table, $column]) {
            $has($table, $column);
        }
        // Otra importación también la nombra: lo que ella trajo sigue aquí.
        $busy += array_flip(LeadImportRow::query()->where('lead_import_id', '!=', $importId)->whereNull('undone')->whereIn('contact_id', $ids)->distinct()->pluck('contact_id')->all());

        return $busy;
    }

    /** A quien ya estaba se le quita lo que se le llenó, si sigue como quedó. */
    private function restorePerson(Contact $contact, LeadImportRow $row): bool
    {
        foreach ($row->filled['contact'] ?? [] as $field => [$before, $after]) {
            if ($contact->getAttribute($field) === $after) {
                $contact->setAttribute($field, $before);
                if (in_array($field, ['phone', 'email'], true)) {
                    $contact->setAttribute($field.'_bidx', null); // solo se llena lo que estaba vacío
                }
            }
        }
        $tags = array_values(array_diff((array) ($contact->getAttribute('tags') ?? []), $row->filled['tags'] ?? []));
        if (count($tags) !== count((array) ($contact->getAttribute('tags') ?? []))) {
            $contact->setAttribute('tags', $tags);
        }
        // Un número desde el que ya escribió sigue siendo suyo.
        $identities = $row->filled['identities'] ?? [];
        $dropped = $identities === [] ? 0 : ContactIdentity::query()->where('contact_id', $contact->id)->whereIn('value', $identities)->whereColumn('last_seen_at', '<=', 'first_seen_at')->delete();
        if (! $contact->isDirty()) {
            return $dropped > 0;
        }
        if ($contact->isDirty('first_name') || $contact->isDirty('last_name')) {
            $contact->setAttribute('name_prefix_bidx', IdentityResolver::namePrefixes($contact->workspace_id, ($contact->first_name ?? '').' '.($contact->last_name ?? '')));
        }

        return $contact->save();
    }

    /**
     * Lo que los nombra sin ser de ellos: los avisos y qué registro son en Imagina Base (el de allá es del negocio y se queda).
     *
     * @param  list<string>  $ids
     */
    private function forget(string $workspaceId, array $ids): void
    {
        foreach (['notices' => 'subject_id', 'notice_log' => 'subject_id', 'base_records' => 'source_id'] as $table => $column) {
            DB::table($table)->where('workspace_id', $workspaceId)->whereIn($column, $ids)->delete();
        }
    }
}
