<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Http;

use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Queries\ContactSearch;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Actions\UndoLeadMove;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Close\IdleLeads;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Close\StageFill;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\LeadDefaults;
use App\Domain\Services\Leads\Support\LeadMoney;
use App\Domain\Services\Leads\Support\LeadTeam;
use App\Domain\Services\Leads\Support\NextStep;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Services\Leads\Support\StageRules;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Leads (M18): tablero por etapas, lista con filtros (y búsqueda por nombre, teléfono o
 * correo con el índice ciego, `q`), detalle, cambios de etapa, vendedor, valor, próximo
 * paso y notas. Quien no ve todos los contactos (rol
 * agente) solo ve y mueve los leads que tiene asignados y no los reasigna.
 */
final class LeadController
{
    /** Los periodos en los que se ven los ganados y perdidos (0.81.0), en días; `all` son todos. */
    public const CLOSED_PERIODS = ['7', '30', '90', '365', 'all'];

    public function __construct(private readonly CurrentWorkspace $current) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $pipeline = $this->pipeline($request);
        $data = $request->validate(['page' => ['nullable', 'integer', 'min:1'], 'sort' => ['nullable', Rule::in(['recent', 'score', 'value', 'activity'])]]);
        $query = $this->filtered($request, $pipeline);
        match ($data['sort'] ?? 'recent') {
            'score' => $query->orderByDesc('score'),
            'value' => $query->orderByRaw('value_ws IS NULL')->orderByDesc('value_ws'),
            'activity' => $query->orderByDesc('last_activity_at'),
            default => $query->orderByDesc('created_at'),
        };
        $page = $query->orderByDesc('id')->paginate(25, ['*'], 'page', (int) ($data['page'] ?? 1));

        return response()->json([
            'pipeline' => self::pipelinePayload($pipeline),
            'data' => LeadPresenter::rows($this->current->get(), $page->items()),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Tablero: una columna por etapa con su conteo, su valor (en la de ganados, lo que vendieron: `LeadMoney`) y los 50 leads más recientes. Los ganados y perdidos son los de
     * los últimos 30 días (0.81.0; `closed`): antes sumaban toda la historia. Al buscar a alguien se ven todos.
     */
    public function board(Request $request): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $pipeline = $this->pipeline($request);
        $closed = $request->validate(['closed' => ['nullable', Rule::in(self::CLOSED_PERIODS)]])['closed'] ?? (trim((string) $request->query('q', '')) !== '' ? 'all' : '30');
        $request->merge(['closed' => 'all']);
        $every = $this->filtered($request, $pipeline);
        $base = self::closedIn(clone $every, $closed);
        $totals = (clone $base)->selectRaw('stage, COUNT(*) AS n, COALESCE(SUM('.LeadMoney::SOLD.'), 0) AS v')->groupBy('stage')->get()->keyBy('stage');
        $ws = $this->current->get();
        $byStage = [];
        foreach ($pipeline->stages as $stage) {
            $byStage[] = (clone $base)->where('stage', $stage['key'])->orderByDesc('last_activity_at')->orderByDesc('id')->limit(50)->get()->all();
        }
        // Las tarjetas de todas las columnas en una sola pasada (contactos, dueños y último mensaje del chat): antes eran
        // cuatro consultas por etapa. `rows` conserva el orden, así cada columna toma su tramo.
        $rows = LeadPresenter::rows($ws, array_merge(...$byStage));
        $columns = [];
        $offset = 0;
        $now = now();
        foreach (array_values($pipeline->stages) as $i => $stage) {
            $t = $totals->get($stage['key']);
            $n = count($byStage[$i]);
            $rules = StageRules::present($pipeline, $stage['key']);
            // Leads quietos (0.46.0): los de una etapa abierta con «a los cuántos días» que llevan más que eso en ella.
            $days = $stage['kind'] === 'open' ? $rules['stale_days'] : null;
            $leads = array_slice($rows, $offset, $n);
            foreach ($leads as $j => $row) {
                $leads[$j]['stale'] = $days !== null && StageRules::isStale($pipeline, $byStage[$i][$j], $now);
            }
            $columns[] = [
                'key' => $stage['key'], 'label' => $stage['label'], 'kind' => $stage['kind'],
                'count' => (int) ($t->n ?? 0),
                'value' => number_format((float) ($t->v ?? 0), 2, '.', ''),
                'leads' => $leads,
                'rules' => $rules,
                'stale' => $days === null ? 0 : (clone $base)->where('stage', $stage['key'])
                    ->whereRaw('COALESCE(stage_changed_at, created_at) <= ?', [$now->copy()->subDays($days)])->count(),
            ];
            $offset += $n;
        }

        return response()->json(['pipeline' => self::pipelinePayload($pipeline), 'currency' => $ws->currency, 'columns' => $columns, 'closed' => $closed,
            // Los cerrados que quedan por fuera del periodo: sin ellos, un tablero vacío parecía un embudo sin estrenar.
            'closed_before' => $closed === 'all' ? 0 : (clone $every)->count() - (int) $totals->sum('n'),
            'qualified_stage' => StageRules::qualifiedStage($pipeline), 'limits' => StageRules::limits()]);
    }

    public function show(string $lead): JsonResponse
    {
        Gate::authorize('ws.useLeads');

        return response()->json(LeadPresenter::detail($this->current->get(), $this->find($lead)));
    }

    public function store(Request $request, LeadIntake $intake): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate([
            'contact_id' => ['required', 'string', 'max:40'],
            'service' => ['nullable', 'string', 'max:160'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'pipeline' => ['nullable', 'string', 'max:40'],
            'stage' => ['nullable', 'string', 'max:32'],
        ]);
        $pipeline = isset($data['pipeline']) ? $this->chosen((string) $data['pipeline']) : null;
        // Solo una persona que quien pide puede ver (0.42.0): un agente, las de sus chats y las que agregó (ContactAccess).
        $contactId = PrefixedId::decode(Contact::ID_PREFIX, (string) $data['contact_id']);
        $visible = Contact::query()->whereKey($contactId ?? '-');
        ContactAccess::scope($visible);
        $contact = $visible->first() ?? throw ValidationException::withMessages(['contact_id' => __('El contacto no existe.')]);
        $userId = (string) $request->user()?->getAuthIdentifier();
        $seesAll = Gate::allows('ws.viewAllContacts');
        // La entrada actualiza el lead abierto de la persona (o reabre uno perdido hace poco): si es de otra persona del
        // equipo, se rechaza antes de tocarlo y sin mostrar su ficha (0.42.0).
        $existing = $seesAll ? null : Lead::query()->where('contact_id', $contact->id)
            ->where(fn ($q) => $q->where(fn ($o) => $o->whereNull('won_at')->whereNull('lost_at'))
                ->orWhere('lost_at', '>=', now()->subDays(LeadDefaults::REOPEN_LOST_DAYS)))
            ->orderByDesc('created_at')->first();
        if ($existing !== null && $existing->owner_id !== null && $existing->owner_id !== $userId) {
            throw ValidationException::withMessages(['contact_id' => __('Esta persona ya está en el embudo a cargo de otra persona del equipo.')]);
        }
        // La persona ya tenía un lead abierto: se actualiza ese, en su embudo, y la pantalla lo dice (0.78.0).
        $already = Lead::query()->where('contact_id', $contact->id)->whereNull('won_at')->whereNull('lost_at')->exists();
        $id = $intake->capture(new LeadIntakeInput(
            workspaceId: $this->current->id(), contactId: $contact->id, origin: 'manual', originRef: null,
            service: $data['service'] ?? null, value: isset($data['value']) ? (string) $data['value'] : null, source: ['channel' => 'manual'],
            pipelineId: $pipeline?->id, stage: $data['stage'] ?? null,
        ));
        if ($id === null) {
            abort(403, __('El módulo de servicios no está incluido en el plan.'));
        }
        $lead = Lead::query()->findOrFail($id);
        // Quien no ve todos los contactos queda a cargo del lead que agregó (o del que no tenía a nadie): si no, no
        // podría abrirlo.
        if (! $seesAll && $lead->owner_id !== $userId && ($existing === null || $lead->owner_id === null)) {
            LeadActivity::log($lead, 'owner', $userId, ['from' => $lead->owner_id !== null ? 'usr_'.$lead->owner_id : null, 'to' => 'usr_'.$userId, 'to_name' => $request->user()?->name]);
            $lead->forceFill(['owner_id' => $userId])->save();
        }
        if (! self::canOpen($lead, $userId)) {
            throw ValidationException::withMessages(['contact_id' => __('Esta persona ya está en el embudo a cargo de otra persona del equipo.')]);
        }

        return response()->json(LeadPresenter::detail($this->current->get(), $lead) + ['already_open' => $already], 201);
    }

    public function update(Request $request, string $lead): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $l = $this->find($lead);
        $data = $request->validate([
            'owner_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'service' => ['sometimes', 'nullable', 'string', 'max:160'],
            'next_step' => ['sometimes', 'nullable', 'string', 'max:255'],
            'next_step_at' => ['sometimes', 'nullable', 'date'],
        ]);
        $actor = (string) $request->user()?->getAuthIdentifier();
        if (array_key_exists('owner_id', $data)) {
            if (! Gate::allows('ws.viewAllContacts')) {
                abort(403, __('Solo un dueño, administrador o mercadeo puede reasignar leads.'));
            }
            $owner = $data['owner_id'] !== null ? $this->member($data['owner_id']) : null;
            if ($owner?->id !== $l->owner_id) {
                LeadActivity::log($l, 'owner', $actor, ['from' => $l->owner_id !== null ? 'usr_'.$l->owner_id : null, 'to' => $owner?->publicId(), 'to_name' => $owner?->name]);
                $l->owner_id = $owner?->id;
            }
        }
        if (array_key_exists('value', $data)) {
            $value = $data['value'] !== null ? number_format((float) $data['value'], 2, '.', '') : null;
            $paid = LeadMoney::paidOver($l, $value);
            if ($paid !== null) {
                throw ValidationException::withMessages(['value' => __('Ya pagó :amount: el valor no puede ser menor.', ['amount' => OrderActions::money($paid, $this->current->get()->currency)])]);
            }
            if ($value !== $l->value_ws) {
                LeadActivity::log($l, 'value', $actor, ['value' => $value]);
                $l->value_ws = $value;
            }
        }
        foreach (['service', 'next_step'] as $field) {
            if (array_key_exists($field, $data)) {
                $l->{$field} = $data[$field] !== null && trim((string) $data[$field]) !== '' ? trim((string) $data[$field]) : null;
            }
        }
        if (array_key_exists('next_step_at', $data)) {
            $l->next_step_at = $data['next_step_at'] !== null ? NextStep::at($this->current->get(), (string) $data['next_step_at']) : null;
        }
        $l->save();

        return response()->json(LeadPresenter::detail($this->current->get(), $l));
    }

    /**
     * POST leads/{lead}/stage. Sacar uno ganado pide `leave_won` (0.84.0): su venta deja de contar, y puede que lo haya ganado un pago
     * que acaba de entrar y que la pantalla todavía no muestra. `same_order`: vuelve a ganado por el pedido con el que ya se había
     * ganado (`previous_order`) o por otra venta. Si a la etapa le falta un dato (0.92.0), responde 422 con `asks`: se repite el envío con
     * lo que confirmó (`fill`) o con `anyway` para moverla sin eso.
     */
    public function stage(Request $request, string $lead, ChangeLeadStage $change): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $l = $this->find($lead);
        $data = $request->validate([
            'stage' => ['required', 'string', 'max:32'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'lost_reason' => ['nullable', 'string', 'max:120'],
            'lost_reason_key' => ['nullable', 'string', 'max:40'],
            'pipeline' => ['nullable', 'string', 'max:40'],
            'leave_won' => ['nullable', 'boolean'],
            'same_order' => ['nullable', 'boolean'],
        ] + StageFill::rules());
        $into = isset($data['pipeline']) ? $this->chosen((string) $data['pipeline']) : null;
        $lostKey = LostReasons::for($this->current->id())->picked($data['lost_reason_key'] ?? null);
        $l = DB::transaction(function () use ($request, $change, $l, $data, $into, $lostKey): Lead {
            ChangeLeadStage::reread($l);
            $stages = Pipelines::for($l);
            if ($l->won_at !== null && ! $request->boolean('leave_won') && ($into ?? $stages)->kindOf($data['stage']) !== 'won') {
                throw ValidationException::withMessages(['leave_won' => __('Este lead ya está en «:stage»: puede que acabe de pagar. Si lo quieres sacar de ahí, confírmalo.', ['stage' => $stages->stage($l->stage)['label'] ?? $l->stage])]);
            }

            return $change->handle(
                $this->current->get(), $l, $data['stage'], 'user', (string) $request->user()?->getAuthIdentifier(),
                isset($data['value']) ? (string) $data['value'] : null, $data['lost_reason'] ?? null, into: $into, sameOrder: isset($data['same_order']) ? (bool) $data['same_order'] : null, fill: StageFill::from($request, $data), lostKey: $lostKey,
            );
        });

        return response()->json(LeadPresenter::detail($this->current->get(), $l));
    }

    /** POST leads/{lead}/stage/undo — «Deshacer» después de moverlo (0.84.0). */
    public function undoStage(Request $request, string $lead, UndoLeadMove $undo): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $l = $undo->handle($this->current->get(), $this->find($lead), (string) $request->user()?->getAuthIdentifier());

        return response()->json(LeadPresenter::detail($this->current->get(), $l));
    }

    /**
     * Una persona corrige la ficha que llenó la IA. Lo que edita queda como suyo y la IA ya
     * no lo cambia; vaciar un campo lo deja vacío a propósito.
     */
    public function brief(Request $request, string $lead): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $l = $this->find($lead);
        $rules = [];
        foreach (LeadBrief::TEXT_FIELDS as $field => $max) {
            $rules[$field] = ['sometimes', 'nullable', 'string', 'max:'.$max];
        }
        $data = $request->validate($rules + ['temperature' => ['sometimes', 'nullable', Rule::in(LeadBrief::TEMPERATURES)]]);
        $userId = (string) $request->user()?->getAuthIdentifier();
        /** @var array<string, string|null> $data */
        [$brief, $changed] = LeadBrief::edit($l->brief, $data, now()->toIso8601String(), $userId);
        if ($changed !== []) {
            $l->forceFill(['brief' => $brief, 'brief_updated_at' => now(), 'last_activity_at' => now()])->save();
            LeadActivity::log($l, 'brief', $userId, ['fields' => $changed]);
        }

        return response()->json(LeadPresenter::detail($this->current->get(), $l));
    }

    public function note(Request $request, string $lead): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $l = $this->find($lead);
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);
        // La nota puede traer datos personales: se guarda cifrada.
        LeadActivity::log($l, 'note', (string) $request->user()?->getAuthIdentifier(), ['body' => encrypt(trim($data['body']))]);
        $l->forceFill(['last_activity_at' => now()])->save();

        return response()->json(LeadPresenter::detail($this->current->get(), $l), 201);
    }

    /** Personas del equipo que pueden atender leads, para filtrar y asignar. */
    public function team(): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $users = $this->current->get()->users()->whereIn('users.id', LeadTeam::ids($this->current->id()))->orderBy('name')->get(['users.id', 'users.name']);

        return response()->json(['data' => $users->map(fn (User $u) => ['id' => $u->publicId(), 'name' => $u->name, 'role' => (string) ($u->getRelation('pivot')?->getAttribute('role') ?? '')])->values()->all()]);
    }

    /**
     * Los ganados y perdidos de un periodo; los abiertos siguen saliendo todos. Los días son los de los indicadores (0.92.0: hoy y los que faltan
     * para completar, desde la medianoche del negocio), así abrir un motivo del informe muestra los mismos leads que se contaron.
     *
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    private static function closedIn(Builder $query, string $period): Builder
    {
        if ($period === 'all') {
            return $query;
        }
        $since = CarbonImmutable::now((string) (app(CurrentWorkspace::class)->get()->timezone ?? 'America/Bogota'))->addDay()->startOfDay()->subDays((int) $period)->utc();

        return $query->where(fn (Builder $q) => $q->where(fn (Builder $o) => $o->whereNull('won_at')->whereNull('lost_at'))->orWhere('won_at', '>=', $since)->orWhere('lost_at', '>=', $since));
    }

    /**
     * Los leads que ve quien pide con los filtros de la lista (también los de `LeadBulkController`).
     *
     * @return Builder<Lead>
     */
    public function filtered(Request $request, LeadPipeline $pipeline): Builder
    {
        $f = $request->validate([
            'stage' => ['nullable', 'string', 'max:32'],
            'owner' => ['nullable', 'string', 'max:40'],
            'temperature' => ['nullable', Rule::in(['cold', 'warm', 'hot'])],
            'source' => ['nullable', 'string', 'max:32'],
            'service' => ['nullable', 'string', 'max:160'],
            'origin' => ['nullable', Rule::in(Lead::ORIGINS)],
            'status' => ['nullable', Rule::in(['open', 'won', 'lost', 'all'])],
            'closed' => ['nullable', Rule::in(self::CLOSED_PERIODS)],
            'contact' => ['nullable', 'string', 'max:40'],
            'q' => ['nullable', 'string', 'max:120'],
            'reason' => ['nullable', 'string', 'max:40'],
            'idle' => ['nullable', 'boolean'],
        ]);
        $query = Lead::query()->where(fn (Builder $q) => $pipeline->is_default
            ? $q->where('pipeline_id', $pipeline->id)->orWhereNull('pipeline_id')
            : $q->where('pipeline_id', $pipeline->id));
        if (! Gate::allows('ws.viewAllContacts')) {
            $query->where('owner_id', (string) request()->user()?->getAuthIdentifier());
        }
        $owner = $f['owner'] ?? null;
        if ($owner === 'me') {
            $query->where('owner_id', (string) request()->user()?->getAuthIdentifier());
        } elseif ($owner === 'none') {
            $query->whereNull('owner_id');
        } elseif (is_string($owner) && $owner !== '') {
            $query->where('owner_id', PrefixedId::decode(User::ID_PREFIX, $owner) ?? '-');
        }
        foreach (['stage', 'temperature', 'origin'] as $col) {
            if (isset($f[$col]) && $f[$col] !== '') {
                $query->where($col, $f[$col]);
            }
        }
        if (isset($f['contact']) && $f['contact'] !== '') {
            $query->where('contact_id', PrefixedId::decode(Contact::ID_PREFIX, $f['contact']) ?? '-');
        }
        // Buscar por nombre o teléfono (0.33.0, K14): con el índice ciego de los contactos, nunca en claro.
        if (isset($f['q']) && trim($f['q']) !== '') {
            $people = Contact::query()->select('id');
            ContactSearch::apply($people, $this->current->get(), $f['q']);
            $query->whereIn('contact_id', $people);
        }
        if (isset($f['source']) && $f['source'] !== '') {
            $query->where('source->channel', $f['source']);
        }
        if (isset($f['service']) && trim($f['service']) !== '') {
            $query->where('service', 'like', '%'.addcslashes(trim($f['service']), '%_\\').'%');
        }
        // Por qué se perdió (0.92.0): la clave del motivo, o `none` para los que solo tienen texto o no tienen nada.
        if (isset($f['reason']) && $f['reason'] !== '') {
            $query->whereNotNull('lost_at')->when($f['reason'] === 'none', fn (Builder $q) => $q->whereNull('lost_reason_key'), fn (Builder $q) => $q->where('lost_reason_key', $f['reason']));
        }
        // Los que no tienen nada pendiente (0.92.0): la misma señal de la tarjeta.
        if ($request->boolean('idle')) {
            IdleLeads::only($query);
        }
        self::closedIn($query, (string) ($f['closed'] ?? 'all'));
        match ($f['status'] ?? 'all') {
            'open' => $query->whereNull('won_at')->whereNull('lost_at'),
            'won' => $query->whereNotNull('won_at'),
            'lost' => $query->whereNotNull('lost_at'),
            default => null,
        };

        return $query;
    }

    public function pipeline(Request $request): LeadPipeline
    {
        $id = $request->query('pipeline');
        if (is_string($id) && $id !== '') {
            return LeadPipeline::findByPublicId($id) ?? abort(404);
        }

        return Pipelines::default($this->current->id());
    }

    /** El embudo que eligió la persona al crear el lead o al pasarlo a otro. */
    private function chosen(string $id): LeadPipeline
    {
        return LeadPipeline::findByPublicId($id) ?? throw ValidationException::withMessages(['pipeline' => __('Ese embudo ya no existe.')]);
    }

    /** @return array<string, mixed> */
    public static function pipelinePayload(LeadPipeline $p): array
    {
        return ['id' => $p->publicId(), 'name' => $p->name, 'is_default' => $p->is_default, 'stages' => $p->stages, 'intake' => $p->intakeRule()];
    }

    private function find(string $publicId): Lead
    {
        $lead = Lead::findByPublicId($publicId) ?? abort(404);
        if (! Gate::allows('ws.viewAllContacts') && $lead->owner_id !== (string) request()->user()?->getAuthIdentifier()) {
            abort(404);
        }

        return $lead;
    }

    /** ¿Quien pide puede abrir este lead? (rol agente: solo los suyos) */
    public static function canOpen(Lead $lead, string $userId): bool
    {
        return Gate::allows('ws.viewAllContacts') || $lead->owner_id === $userId;
    }

    public function member(string $publicId): User
    {
        return LeadTeam::find($this->current->get(), $publicId);
    }
}
