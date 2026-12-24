<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Http;

use App\Domain\Capture\Models\LandingPage;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Capture\Models\SiteForm;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Sheets\Actions\ChangeExport;
use App\Domain\Sheets\Actions\FixExport;
use App\Domain\Sheets\Actions\SaveToSheet;
use App\Domain\Sheets\Actions\StopExport;
use App\Domain\Sheets\Exports\ExportChoices;
use App\Domain\Sheets\Exports\ExportColumn;
use App\Domain\Sheets\Exports\ExportPresenter;
use App\Domain\Sheets\Exports\ExportPreview;
use App\Domain\Sheets\Exports\ExportProblems;
use App\Domain\Sheets\Exports\ExportScope;
use App\Domain\Sheets\Exports\ExportSubjects;
use App\Domain\Sheets\Exports\SheetProblem;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * «Guardar en una hoja» (0.90.0, docs/diseno/conexiones-abiertas.md §2.2): qué se puede guardar, cómo va a quedar, empezar, pausar, cambiar
 * las columnas, arreglar y dejar de guardar. Solo quien administra el negocio (`ws.manageWorkspace`): la hoja lleva a todos sus clientes.
 *
 * Una falla de Google contesta 422 con su motivo (`reason`) y qué hacer, y todo queda como estaba.
 */
final class SheetExportsController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly ExportPresenter $present) {}

    /** GET sheets/exports */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return response()->json(['data' => $this->present->all($this->current->get()), 'max' => SaveToSheet::MAX]);
    }

    /** GET sheets/exports/choices */
    public function choices(ExportChoices $choices): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return response()->json($choices->all($this->current->get()));
    }

    /** GET sheets/exports/preview?subject=…: las columnas, las últimas filas de verdad y cuántas trae cada plazo. */
    public function preview(Request $request, ExportPreview $preview): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return response()->json($preview->of($this->scope($request)))->withHeaders(['Cache-Control' => 'no-store, private']);
    }

    /** POST sheets/exports {subject, days, columns?, file_id?, pipeline_id?, form?, form_id?, form_key?} */
    public function store(Request $request, SaveToSheet $save): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'days' => ['required', 'integer', Rule::in(ExportPreview::DAYS)],
            'columns' => ['sometimes', 'array', 'min:1', 'max:60'],
            'columns.*' => ['string', 'max:120'],
            'file_id' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9_-]{8,128}$/'],
        ]);
        $scope = $this->scope($request)->from(now()->toImmutable()->subDays((int) $data['days']));
        $columns = self::known($scope, array_values((array) ($data['columns'] ?? [])));
        $lock = Cache::lock(RedisKey::for($this->current->id(), 'sheets:create'), 60);
        abort_unless($lock->get(), 409, __('sheets.creating'));
        try {
            return $this->answer(fn (): array => ['data' => $this->one($save->handle($scope, $columns, $data['file_id'] ?? null, self::by($request)))], 201);
        } finally {
            $lock->release();
        }
    }

    /** PATCH sheets/exports/{link} {columns} o {status: on|off} */
    public function update(Request $request, string $link, ChangeExport $change): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'status' => ['required_without:columns', Rule::in(['on', 'off'])],
            'columns' => ['required_without:status', 'array', 'min:1', 'max:60'],
            'columns.*' => ['string', 'max:120'],
        ]);
        $model = $this->find($link);

        return $this->answer(function () use ($data, $model, $change): array {
            if (isset($data['columns'])) {
                $change->columns($model, self::known(ExportScope::of($model, $this->current->get()), array_values($data['columns']), $model));
            }
            if (isset($data['status']) && $data['status'] !== $model->status) {
                $data['status'] === 'off' ? $change->pause($model) : $change->resume($model);
            }

            return ['data' => $this->one($model)];
        });
    }

    /** POST sheets/exports/{link}/fix {fix, file_id?}: el botón que la arregla. `done` dice qué se hizo de verdad. */
    public function fix(Request $request, string $link, FixExport $fixes): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'fix' => ['required', Rule::in(FixExport::FIXES)],
            'file_id' => ['required_if:fix,file', 'nullable', 'string', 'regex:/^[A-Za-z0-9_-]{8,128}$/'],
        ]);
        $model = $this->find($link);

        return $this->answer(function () use ($request, $data, $model, $fixes): array {
            $fixed = $fixes->handle($model, (string) $data['fix'], $data['file_id'] ?? null, self::by($request));

            return ['data' => $this->one($fixed['link']), 'done' => $fixed['done']];
        });
    }

    /** DELETE sheets/exports/{link}: la hoja se queda como está. `left`: filas de personas borradas que hay que quitar a mano. */
    public function destroy(string $link, StopExport $stop): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return response()->json(['left' => $stop->handle($this->find($link))]);
    }

    /** Qué se guarda, revisado: el embudo o el formulario tienen que ser de este negocio. */
    private function scope(Request $request): ExportScope
    {
        $data = $request->validate([
            'subject' => ['required', Rule::in(array_keys(ExportSubjects::RECORDS))],
            'pipeline_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'form' => ['required_if:subject,form', 'nullable', Rule::in(array_keys(ExportSubjects::FORMS))],
            'form_id' => ['required_if:subject,form', 'nullable', 'string', 'max:40'],
            'form_key' => ['required_if:form,ad', 'nullable', 'string', 'max:64'],
        ]);
        [$pipeline, $form] = [null, null];
        if ($data['subject'] === 'leads' && isset($data['pipeline_id'])) {
            $pipeline = LeadPipeline::findByPublicId($data['pipeline_id']) ?? throw ValidationException::withMessages(['pipeline_id' => __('sheets.pipeline_gone')]);
        }
        if ($data['subject'] === 'form') {
            $id = (string) $data['form_id'];
            $form = match ($data['form']) {
                'site' => SiteForm::findByPublicId($id),
                'landing' => LandingPage::findByPublicId($id),
                'widget' => OnsiteWidget::findByPublicId($id),
                default => LeadAdSource::findByPublicId($id),
            } ?? throw ValidationException::withMessages(['form_id' => __('sheets.form_gone')]);
        }

        return new ExportScope($this->current->get(), $data['subject'], now()->toImmutable(), $pipeline?->id, $form !== null ? $data['form'] : null, $form?->id, $form !== null && $data['form'] === 'ad' ? $data['form_key'] : null);
    }

    /**
     * Las columnas elegidas, sin las que ya no existen (una pregunta que se quitó del formulario); si no queda ninguna, algo anda mal.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    private static function known(ExportScope $scope, array $keys, ?SheetLink $link = null): array
    {
        if ($keys === []) {
            return [];
        }
        $all = array_map(fn (ExportColumn $c): string => $c->key, ExportSubjects::source($scope->subject)->columns($scope));
        $known = array_values(array_unique(array_intersect($keys, [...$all, ...array_column((array) $link?->columns, 'key')])));

        return $known !== [] ? array_values(array_diff($known, [ExportColumn::CODE])) : throw ValidationException::withMessages(['columns' => __('sheets.pick_columns')]);
    }

    private function find(string $publicId): SheetLink
    {
        $link = SheetLink::findByPublicId($publicId);
        abort_if($link === null || $link->use !== 'export', 404);

        return $link;
    }

    /** @return array<string, mixed> */
    private function one(SheetLink $link): array
    {
        return $this->present->one($this->current->get(), $link);
    }

    private static function by(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }

    /** @param Closure(): array<string, mixed> $do */
    private function answer(Closure $do, int $status = 200): JsonResponse
    {
        try {
            return response()->json($do(), $status);
        } catch (SheetsError $e) {
            return response()->json(['message' => $e->forPerson(), 'code' => 'sheets_'.$e->reason, 'reason' => $e->reason], 422);
        } catch (SheetProblem $e) {
            return response()->json(['message' => ExportProblems::say($e), 'code' => 'sheets_'.$e->reason, 'reason' => $e->reason], 422);
        }
    }
}
