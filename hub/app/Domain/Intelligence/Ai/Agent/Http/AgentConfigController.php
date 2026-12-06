<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Intelligence\Ai\Agent\Actions\ReviewInstructions;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentVersion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Borrador y publicar (0.17.0, inteligencia.md §6.13): lo que falta publicar («Antes / Después»), «Publicar», «Descartar
 * cambios», las últimas versiones y «Revisar» las instrucciones del borrador. El historial (0.18.0, §6.15): todas las
 * versiones con lo que cambió en cada una, lo que trae una frente a lo publicado, «Volver a esta versión» y «Deshacer».
 * Rutas en routes/api/agent.php.
 */
final class AgentConfigController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function show(): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $published = AgentSettings::current($ws->id);
        $versions = AgentVersion::query()->where('workspace_id', $ws->id)->where('number', '>', 0)->orderByDesc('number')->limit(5)->get();
        $names = self::names($versions);

        return response()->json([
            'changes' => AgentConfig::changes($ws->id),
            'draft' => self::summary($ws->id, $published),
            'versions' => $versions->map(fn (AgentVersion $v) => [
                'id' => $v->publicId(), 'number' => $v->number, 'published_at' => $v->published_at->toIso8601String(),
                'published_by' => $v->published_by !== null ? ($names[$v->published_by] ?? null) : null, 'changes' => count((array) ($v->changes ?? [])),
                'source' => $v->source, 'can_undo' => AgentConfig::canUndo($v),
            ])->values(),
            'can_manage' => Gate::allows('ws.manageInbox'),
        ]);
    }

    /** El historial: todas las versiones (hasta 100), con quién, cuándo, de dónde salió y lo que cambió en palabras. */
    public function versions(): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $versions = AgentVersion::query()->where('workspace_id', $ws->id)->orderByDesc('number')->limit(100)->get();
        $names = self::names($versions);
        $latest = $versions->first();

        return response()->json([
            'versions' => $versions->map(fn (AgentVersion $v) => self::versionRow($v, $names) + ['current' => $latest !== null && $latest->id === $v->id])->values(),
            'draft' => self::summary($ws->id, AgentSettings::current($ws->id)),
            'undo_minutes' => AgentConfig::UNDO_MINUTES,
            'can_manage' => Gate::allows('ws.manageInbox'),
        ]);
    }

    /** Una versión: lo que cambió al publicarla y lo que trae frente a lo publicado hoy («Si vuelves a esta versión…»). */
    public function version(string $version): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $model = self::find($version);
        $latest = AgentVersion::latestFor($ws->id);

        return response()->json([
            'version' => self::versionRow($model, self::names(collect([$model]))) + ['current' => $latest?->id === $model->id],
            'diff' => AgentConfig::diff(AgentConfig::snapshot($ws->id), (array) $model->snapshot),
            'draft' => self::summary($ws->id, AgentSettings::current($ws->id)),
        ]);
    }

    /** «Volver a esta versión»: la carga en el borrador para probarla y publicarla. */
    public function restore(Request $request, string $version, AgentConfig $config): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $model = self::find($version);
        $user = $request->user()?->getAuthIdentifier();
        $pending = $config->restore($ws, $model, is_string($user) ? $user : null);

        return response()->json(['pending' => $pending, 'number' => $model->number, 'draft' => self::summary($ws->id, AgentSettings::current($ws->id))]);
    }

    /** «Deshacer» justo después de publicar: vuelve a la anterior como una publicación nueva. */
    public function undo(Request $request, string $version, AgentConfig $config): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $model = self::find($version);
        if (! AgentConfig::canUndo($model)) {
            return response()->json(['message' => __('Ya no se puede deshacer esta publicación. Busca la versión anterior en el historial y vuelve a ella.')], 422);
        }
        if (AgentConfig::hasDraft($ws->id)) {
            return response()->json(['message' => __('Tienes cambios sin publicar. Publícalos o descártalos antes de deshacer.')], 422);
        }
        $user = $request->user()?->getAuthIdentifier();
        $undone = $config->undo($ws, $model, is_string($user) ? $user : null);
        if ($undone === null) {
            return response()->json(['message' => __('No hay nada que deshacer: la versión anterior es igual a la publicada.')], 422);
        }

        return response()->json([
            'version' => ['id' => $undone->publicId(), 'number' => $undone->number, 'published_at' => $undone->published_at->toIso8601String(),
                'changes' => count((array) ($undone->changes ?? [])), 'source' => $undone->source],
            'draft' => self::summary($ws->id, AgentSettings::current($ws->id)),
        ]);
    }

    public function publish(Request $request, AgentConfig $config): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $user = $request->user()?->getAuthIdentifier();
        $version = $config->publish($ws, is_string($user) ? $user : null);
        if ($version === null) {
            return response()->json(['message' => __('No hay cambios para publicar.')], 422);
        }

        return response()->json([
            'version' => ['id' => $version->publicId(), 'number' => $version->number, 'published_at' => $version->published_at->toIso8601String(),
                'changes' => count((array) ($version->changes ?? []))],
            'draft' => self::summary($ws->id, AgentSettings::current($ws->id)),
        ]);
    }

    public function discard(Request $request, AgentConfig $config): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $user = $request->user()?->getAuthIdentifier();
        $discarded = $config->discard($ws, is_string($user) ? $user : null);

        return response()->json(['discarded' => $discarded, 'draft' => self::summary($ws->id, AgentSettings::current($ws->id))]);
    }

    /** «Revisar» las instrucciones del borrador (#33): lo que choca o está roto en cada sección y cómo arreglarlo. */
    public function reviewInstructions(ReviewInstructions $review): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();

        return response()->json(['sections' => $review->handle($ws, AgentConfig::draft($ws->id)->settings)]);
    }

    private static function find(string $publicId): AgentVersion
    {
        $model = AgentVersion::findByPublicId($publicId);
        abort_if($model === null, 404);

        return $model;
    }

    /**
     * @param  Collection<int, AgentVersion>  $versions
     * @return Collection<string, string>
     */
    private static function names(Collection $versions): Collection
    {
        return User::query()->whereIn('id', $versions->pluck('published_by')->filter()->unique()->values()->all())->pluck('name', 'id');
    }

    /**
     * @param  Collection<string, string>  $names
     * @return array<string, mixed>
     */
    private static function versionRow(AgentVersion $v, Collection $names): array
    {
        return [
            'id' => $v->publicId(), 'number' => $v->number, 'published_at' => $v->published_at->toIso8601String(),
            'published_by' => $v->published_by !== null ? ($names[$v->published_by] ?? null) : null,
            'source' => $v->source ?? 'publish', 'restored_from' => $v->restored_from,
            'changes' => array_map(fn ($c) => ['kind' => (string) ($c['kind'] ?? ''), 'key' => (string) ($c['key'] ?? ''), 'name' => $c['name'] ?? null,
                'change' => (string) ($c['change'] ?? 'changed'), 'fields' => $c['fields'] ?? null], array_values((array) ($v->changes ?? []))),
            'can_undo' => AgentConfig::canUndo($v),
        ];
    }

    /**
     * Cuántos cambios faltan por publicar, desde cuándo y la última publicación.
     *
     * @return array{pending: int, updated_at: string|null, published_at: string|null, version: int|null, restored_from: int|null}
     */
    public static function summary(string $workspaceId, AgentSettings $published): array
    {
        $pending = count(AgentConfig::changes($workspaceId));
        $updated = AgentConfig::draftMeta($published)['updated_at'];
        if ($pending > 0) {
            $procedure = AgentProcedure::query()->where('workspace_id', $workspaceId)->where('reviewed', true)->max('updated_at');
            $procedureAt = $procedure !== null ? (string) Carbon::parse((string) $procedure)->toIso8601String() : null;
            $dates = array_filter([$updated, $procedureAt]);
            $updated = $dates !== [] ? max($dates) : null;
        }
        $last = AgentVersion::latestFor($workspaceId);

        $restored = AgentConfig::draftMeta($published)['restored_from'];

        return ['pending' => $pending, 'updated_at' => $pending > 0 ? $updated : null,
            'published_at' => $last?->number > 0 ? $last->published_at->toIso8601String() : null, 'version' => $last?->number > 0 ? $last->number : null,
            'restored_from' => $pending > 0 ? $restored : null];
    }
}
