<?php

declare(strict_types=1);

namespace App\Domain\Capture\Http;

use App\Domain\Capture\Models\SiteForm;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Los formularios del sitio con sus preguntas y las que el negocio eligió no guardar (0.75.0, `StoreFormAnswers`). */
final class SiteFormController
{
    /** GET capture/site-forms */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $forms = SiteForm::query()->orderByDesc('last_at')->limit(SiteForm::MAX_PER_SITE)->get();
        $sites = Site::query()->whereIn('id', $forms->pluck('site_id')->unique()->all())->get(['id', 'name', 'host'])->keyBy('id');

        return response()->json(['data' => $forms->map(fn (SiteForm $f) => self::present($f, $sites->get($f->site_id)))->values()->all()]);
    }

    /** PUT capture/site-forms/{form} {skip: [key]}: desde el próximo envío, esas respuestas no se guardan. */
    public function update(Request $request, string $form, RecordAuditLog $audit, CurrentWorkspace $current): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = SiteForm::findByPublicId($form);
        abort_if($model === null, 404);
        $data = $request->validate(['skip' => ['present', 'array', 'max:'.SiteForm::MAX_QUESTIONS], 'skip.*' => ['string', 'max:80']]);
        $skip = array_values(array_intersect(array_column((array) $model->questions, 'key'), $data['skip']));
        $model->forceFill(['skip' => $skip])->save();
        $audit->handle('site_forms.skip_updated', $model, ['form' => $model->name ?? $model->form_id, 'count' => count($skip)], $current->id());

        return response()->json(['data' => self::present($model, Site::query()->find($model->site_id))]);
    }

    /** @return array<string, mixed> */
    private static function present(SiteForm $form, ?Site $site): array
    {
        return [
            'id' => $form->publicId(),
            'name' => $form->name ?? $form->form_id,
            'site' => $site?->host,
            'questions' => array_values((array) $form->questions),
            'skip' => array_values((array) $form->skip),
            'last_at' => $form->last_at?->toIso8601String(),
        ];
    }
}
