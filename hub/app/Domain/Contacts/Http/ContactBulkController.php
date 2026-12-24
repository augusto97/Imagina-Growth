<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Http;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Contacts\Queries\ContactList;
use App\Domain\Contacts\Queries\ContactListSegment;
use App\Domain\Contacts\Support\ContactFieldValues;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Segments\Actions\CreateStaticSegment;
use App\Domain\Segments\Actions\SaveSegment;
use App\Domain\Segments\Http\SegmentPresenter;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Support\SegmentSignals;
use App\Domain\Sheets\Exports\ExportEvents;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Csv;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Acciones masivas de la lista de personas (modulos.md M03): exportar a CSV, agregar a un grupo de clientes fijo y poner o
 * quitar etiquetas (0.78.0). Trabajan con las personas elegidas (`ids`, hasta 500) o con todas las que cumplen los filtros
 * de la lista (`all=1` y los mismos filtros de `GET contacts`; hasta 50.000, menos la exportación, que no tiene tope),
 * siempre con el acceso del rol (ContactAccess).
 */
final class ContactBulkController
{
    /** Personas por acción con «todas las que cumplen los filtros» (la exportación no tiene tope). */
    public const MAX_ALL = 50_000;

    /** Etiquetas por persona, como en su perfil. */
    private const MAX_TAGS = 50;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /**
     * GET contacts/export?{filtros}&ids[]=… — CSV con BOM (Excel abre bien las tildes); auditoría `contacts.exported`.
     * Desde la 0.78.0 trae también el país, el cumpleaños, quién es, los permisos de cada canal y una columna por campo
     * propio, y no se corta en 50.000: se va escribiendo de a mil.
     */
    public function export(Request $request, RecordAuditLog $audit): StreamedResponse
    {
        Gate::authorize('ws.exportContacts');
        $query = $this->selection($request);
        $workspaceId = $this->current->id();
        $audit->handle('contacts.exported', null, ['count' => (clone $query)->count(), 'filters' => array_keys(array_filter($request->only(array_keys(ContactList::rules()))))], $workspaceId);
        // Se leen aquí: mientras se escribe el archivo ya no hay un espacio de trabajo activo.
        $fields = ContactField::query()->orderBy('position')->orderBy('id')->pluck('label', 'key')->all();
        $who = array_map(fn (array $type) => $type['name'], ContactRelationship::custom())
            + [ContactRelationship::CUSTOMER => (string) __('Cliente'), ContactRelationship::PERSONAL => (string) __('Familia o amigo'), ContactRelationship::TEAM => (string) __('Del equipo'), ContactRelationship::SUPPLIER => (string) __('Proveedor')];

        return response()->streamDownload(function () use ($query, $workspaceId, $fields, $who): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, Csv::row(['id', 'nombre', 'apellido', 'correo', 'telefono', 'ciudad', 'departamento', 'etapa', 'segmento_rfm', 'pedidos', 'gasto_total', 'ultimo_pedido', 'etiquetas',
                'pais', 'cumpleanos', 'quien_es', 'acepta_whatsapp', 'acepta_correo', 'acepta_sms', ...array_map('strval', array_values($fields))]), ',', '"', '');
            // Por id (no por el orden de la lista) para recorrer sin OFFSET; el filtro es el mismo.
            $query->reorder()->chunkById(1000, function ($contacts) use ($out, $workspaceId, $fields, $who): void {
                $consents = self::consents($workspaceId, array_values(array_map('strval', $contacts->modelKeys())));
                foreach ($contacts as $c) {
                    /** @var Contact $c */
                    $tags = $c->getAttribute('tags');
                    $relationship = (string) $c->getAttribute('relationship');
                    $own = (array) $c->getAttribute('custom_attributes');
                    $given = $consents[(string) $c->id] ?? [];
                    fputcsv($out, Csv::row([
                        $c->publicId(), $c->first_name ?? '', $c->last_name ?? '', $c->email ?? '', $c->phone ?? '',
                        $c->getAttribute('city') ?? '', $c->getAttribute('region_code') ?? '', $c->getAttribute('lifecycle_stage') ?? '',
                        $c->getAttribute('rfm_segment') ?? '', (int) $c->getAttribute('orders_count'), (string) $c->getAttribute('revenue_total_ws'),
                        $c->getAttribute('last_order_at')?->toDateString() ?? '', is_array($tags) ? implode(', ', $tags) : '',
                        $c->getAttribute('country') ?? '', $c->getAttribute('birthday')?->toDateString() ?? '', $who[$relationship] ?? $relationship,
                        $given['whatsapp'] ?? '', $given['email'] ?? '', $given['sms'] ?? '',
                        ...array_map(fn (string $key) => ContactFieldValues::display($own[$key] ?? null), array_map('strval', array_keys($fields))),
                    ]), ',', '"', '');
                }
            });
            fclose($out);
        }, 'personas-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * El permiso de marketing de cada canal: «sí», «baja» (se dio de baja) o vacío (no hay registro).
     *
     * @param  list<string>  $ids
     * @return array<string, array<string, string>>
     */
    private static function consents(string $workspaceId, array $ids): array
    {
        $out = [];
        foreach (DB::table('contact_consents')->where('workspace_id', $workspaceId)->whereIn('contact_id', $ids)->where('purpose', 'marketing')
            ->whereIn('status', ['granted', 'revoked'])->get(['contact_id', 'channel', 'status']) as $r) {
            $out[(string) $r->contact_id][(string) $r->channel] = (string) ($r->status === 'granted' ? __('sí') : __('baja'));
        }

        return $out;
    }

    /**
     * POST contacts/tags {ids[] | all + filtros, add?: […], remove?: […]} (0.78.0) — pone y quita etiquetas a las personas
     * elegidas. Responde cuántas cambiaron; los grupos que miran etiquetas se vuelven a calcular.
     */
    public function tags(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.editContacts');
        $data = $request->validate([
            'add' => ['nullable', 'array', 'max:10'],
            'add.*' => ['string', 'max:40'],
            'remove' => ['nullable', 'array', 'max:10'],
            'remove.*' => ['string', 'max:40'],
        ]);
        $clean = fn (string $key): array => array_values(array_unique(array_filter(array_map(fn ($t) => trim((string) $t), (array) ($data[$key] ?? [])), fn (string $t) => $t !== '')));
        [$add, $remove] = [$clean('add'), $clean('remove')];
        if ($add === [] && $remove === []) {
            throw ValidationException::withMessages(['add' => __('Escribe la etiqueta.')]);
        }
        $query = $this->selection($request)->reorder();
        $selected = (clone $query)->count();
        if ($selected === 0 || $selected > self::MAX_ALL) {
            throw ValidationException::withMessages(['ids' => $selected === 0 ? __('Elige al menos una persona.')
                : __('Son demasiadas personas para hacerlo de una vez: usa un filtro y hazlo por partes (hasta :max).', ['max' => number_format(self::MAX_ALL, 0, ',', '.')])]);
        }
        $removeKeys = array_map(mb_strtolower(...), $remove);
        $changed = [];
        $full = 0;
        $query->select('id')->chunkById(1000, function ($contacts) use ($add, $removeKeys, &$changed, &$full): void {
            DB::transaction(function () use ($contacts, $add, $removeKeys, &$changed, &$full): void {
                // Quienes quedan con las mismas etiquetas se guardan juntos: pocas consultas aunque sean miles.
                $groups = [];
                foreach (Contact::query()->whereIn('id', $contacts->modelKeys())->lockForUpdate()->get(['id', 'tags']) as $c) {
                    $before = array_values(array_map('strval', (array) ($c->getAttribute('tags') ?? [])));
                    // «VIP» y «vip» son la misma, como en el perfil.
                    $after = array_values(array_filter($before, fn (string $t) => ! in_array(mb_strtolower($t), $removeKeys, true)));
                    $has = array_map(mb_strtolower(...), $after);
                    $after = [...$after, ...array_values(array_filter($add, fn (string $t) => ! in_array(mb_strtolower($t), $has, true)))];
                    if (count($after) > self::MAX_TAGS && count($after) > count($before)) {
                        $full++;
                    } elseif ($after !== $before) {
                        $groups[(string) json_encode($after)][] = (string) $c->id;
                    }
                }
                foreach ($groups as $tags => $ids) {
                    Contact::query()->whereIn('id', $ids)->update(['tags' => $tags]);
                    array_push($changed, ...$ids);
                }
            });
        });
        if ($changed !== []) {
            $audit->handle('contacts.tagged', null, ['count' => count($changed), 'tags_added' => $add, 'tags_removed' => $remove], $this->current->id());
            SegmentSignals::profilesChanged($this->current->id(), $changed);
            ExportEvents::many($this->current->id(), 'contact', $changed);
        }

        return response()->json(['changed' => count($changed), 'selected' => $selected, 'full' => $full]);
    }

    /**
     * POST contacts/group {ids[] | all + filtros, segment_id | name} — agrega las personas a un grupo fijo existente
     * (`segment_id`) o crea uno nuevo con ese nombre. Responde el grupo y cuántas personas entraron.
     */
    public function group(Request $request, CreateStaticSegment $create): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        Gate::authorize('ws.viewAllContacts');
        $data = $request->validate([
            'segment_id' => ['nullable', 'required_without:name', 'string', 'max:40'],
            'name' => ['nullable', 'required_without:segment_id', 'string', 'min:2', 'max:160'],
        ]);
        $ids = array_values(array_map('strval', $this->selection($request)->reorder()->limit(self::MAX_ALL)->pluck('id')->all()));
        if ($ids === []) {
            throw ValidationException::withMessages(['ids' => __('Elige al menos una persona.')]);
        }
        /** @var User $user */
        $user = $request->user();
        if (is_string($data['segment_id'] ?? null) && $data['segment_id'] !== '') {
            $segment = Segment::findByPublicId($data['segment_id']) ?? abort(404);
            if ($segment->isDynamic() || $segment->is_system) {
                throw ValidationException::withMessages(['segment_id' => __('Ese grupo se arma solo con sus condiciones: elige un grupo fijo o crea uno nuevo.')]);
            }
            $added = $create->append($segment, $ids, $user);
        } else {
            $segment = $create->fromContacts((string) $data['name'], $ids, $user);
            $added = count($ids);
        }

        return response()->json(['segment' => SegmentPresenter::make($segment->refresh()), 'added' => $added, 'selected' => count($ids)]);
    }

    /**
     * POST contacts/save-as-group {name, filtros de la lista} (0.32.0, K13): los filtros pasan a ser las condiciones de un
     * grupo que se mantiene solo (`ContactListSegment::definition`), con el mismo `SaveSegment` del constructor (el primer
     * cálculo no dispara automatizaciones). La búsqueda por texto no se guarda (`search_ignored`).
     */
    public function saveAsGroup(Request $request, SaveSegment $save): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        Gate::authorize('ws.viewAllContacts');
        $data = $request->validate(ContactList::rules() + ['name' => ['required', 'string', 'min:2', 'max:160']]);
        $definition = ContactListSegment::definition($data);
        if ($definition === null) {
            throw ValidationException::withMessages(['filters' => __('Elige al menos un filtro: la búsqueda por nombre, correo o teléfono no se guarda en un grupo.')]);
        }
        /** @var User $user */
        $user = $request->user();
        $segment = $save->handle(null, ['name' => (string) $data['name'], 'definition' => $definition], $user);

        return response()->json([
            'segment' => SegmentPresenter::make($segment->refresh()),
            'search_ignored' => is_string($data['q'] ?? null) && trim($data['q']) !== '',
        ], 201);
    }

    /**
     * Las personas de la acción: las elegidas (`ids`) o todas las que cumplen los filtros (`all`).
     *
     * @return Builder<Contact>
     */
    private function selection(Request $request): Builder
    {
        $data = $request->validate(ContactList::rules() + [
            'all' => ['nullable', 'boolean'],
            'ids' => ['nullable', 'required_without:all', 'array', 'max:500'],
            'ids.*' => ['string', 'max:40'],
        ]);
        $query = ContactList::query($this->current->get(), $data);
        if (! (bool) ($data['all'] ?? false)) {
            $ids = array_values(array_filter(array_map(fn ($id) => PrefixedId::decode(Contact::ID_PREFIX, (string) $id), $data['ids'] ?? [])));
            $query->whereIn('id', $ids === [] ? ['-'] : $ids);
        }

        return $query;
    }
}
