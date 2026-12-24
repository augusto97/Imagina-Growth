<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Http;

use App\Domain\Contacts\Models\ContactField;
use App\Domain\Services\Leads\Close\AskSuggestions;
use App\Domain\Services\Leads\Close\StageAsks;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Services\Leads\Support\StageRules;
use App\Domain\Services\Verticals\VerticalCatalog;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * «Para llegar aquí hace falta…» (0.92.0, docs/diseno/venta-en-el-chat.md §3): los datos que pide cada etapa de cada embudo, los que se pueden
 * pedir y el juego que propone la app para el tipo de negocio (sin prenderlo). Los ve quien usa los leads; los cambia quien maneja el embudo.
 */
final class LeadAsksController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET leads/asks */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $workspace = $this->current->get();
        Pipelines::default($workspace->id); // sin ninguno todavía, crea el principal
        $custom = array_values(ContactField::query()->orderBy('position')->orderBy('id')->get()->all());
        $known = array_flip(array_map(fn (ContactField $f) => StageAsks::CUSTOM.$f->key, $custom));
        $vertical = VerticalCatalog::saved($workspace);

        return response()->json([
            'can_manage' => Gate::allows('ws.manageServices'),
            'max' => StageAsks::MAX,
            'fields' => array_merge(
                array_map(fn (string $f) => ['key' => $f, 'label' => StageAsks::label($f), 'custom' => false], StageAsks::BASIC),
                array_map(fn (ContactField $f) => ['key' => StageAsks::CUSTOM.$f->key, 'label' => $f->label, 'custom' => true], $custom),
            ),
            'pipelines' => LeadPipeline::query()->orderByDesc('is_default')->orderBy('created_at')->orderBy('id')->get()->map(function (LeadPipeline $p) use ($custom, $known, $vertical): array {
                $asks = StageAsks::of($p);

                return [
                    'id' => $p->publicId(), 'name' => $p->name, 'is_default' => $p->is_default,
                    'stages' => array_map(fn (array $s) => ['key' => $s['key'], 'label' => $s['label'], 'kind' => $s['kind'],
                        // Uno propio que se borró ya no se pide.
                        'asks' => array_values(array_map(fn (array $a) => ['field' => $a['field'], 'must' => $a['must']],
                            array_filter($asks[$s['key']] ?? [], fn (array $a) => StageAsks::customKey($a['field']) === null || isset($known[$a['field']]))))], $p->stages),
                    'suggested' => (object) AskSuggestions::for($p, $vertical, $custom),
                ];
            })->values()->all(),
        ]);
    }

    /** PUT leads/pipelines/{pipeline}/asks {stages: {clave: [{field, must}]}} — solo las etapas que vienen. */
    public function update(Request $request, string $pipeline): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $p = LeadPipeline::findByPublicId($pipeline) ?? abort(404);
        $data = $request->validate([
            'stages' => ['required', 'array', 'max:40'],
            'stages.*' => ['present', 'array', 'max:'.StageAsks::MAX],
            'stages.*.*.field' => ['required', 'string', 'max:60'],
            'stages.*.*.must' => ['required', 'boolean'],
        ]);
        $allowed = array_flip([...StageAsks::BASIC, ...ContactField::query()->pluck('key')->map(fn ($k) => StageAsks::CUSTOM.$k)->all()]);
        $changes = [];
        foreach ((array) $request->input('stages') as $key => $asks) {
            $stage = $p->stage((string) $key);
            if ($stage === null || $stage['kind'] === 'lost') {
                throw ValidationException::withMessages(['stages' => $stage === null ? __('Una de esas etapas ya no está en el embudo: actualiza la página.') : __('Al perder un lead se pide el motivo, no estos datos.')]);
            }
            $changes[(string) $key] = [];
            foreach ((array) ($data['stages'][$key] ?? []) as $ask) {
                if (! isset($allowed[$ask['field']])) {
                    throw ValidationException::withMessages(['stages' => __('Uno de esos datos ya no existe: actualiza la página.')]);
                }
                $changes[(string) $key][] = ['field' => (string) $ask['field'], 'must' => (bool) $ask['must']];
            }
        }
        DB::transaction(function () use ($p, $changes): void {
            /** @var LeadPipeline $locked */
            $locked = LeadPipeline::query()->whereKey($p->id)->lockForUpdate()->firstOrFail();
            $rules = StageRules::of($locked);
            unset($rules['asks']);
            $asks = StageAsks::with($locked, $changes, now());
            $rules = $asks !== [] ? $rules + ['asks' => $asks] : $rules;
            $locked->forceFill(['stage_rules' => $rules === ['stages' => []] ? null : $rules])->save();
            $p->setRawAttributes($locked->getAttributes(), true);
        });
        $this->audit->handle('lead.stage_asks_saved', $p, ['stages' => array_map(fn (array $asks) => count($asks), $changes)], $this->current->id(), null, (string) $request->user()?->getAuthIdentifier());

        return $this->index();
    }
}
