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
use Illuminate\Support\Facades\Gate;

/**
 * Borrador y publicar (0.17.0, inteligencia.md §6.13): lo que falta publicar («Antes / Después»), «Publicar», «Descartar
 * cambios», las últimas versiones y «Revisar» las instrucciones del borrador. Rutas en routes/api/agent.php.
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
        $names = User::query()->whereIn('id', $versions->pluck('published_by')->filter()->unique()->values()->all())->pluck('name', 'id');

        return response()->json([
            'changes' => AgentConfig::changes($ws->id),
            'draft' => self::summary($ws->id, $published),
            'versions' => $versions->map(fn (AgentVersion $v) => [
                'id' => $v->publicId(), 'number' => $v->number, 'published_at' => $v->published_at->toIso8601String(),
                'published_by' => $v->published_by !== null ? ($names[$v->published_by] ?? null) : null, 'changes' => count((array) ($v->changes ?? [])),
            ])->values(),
            'can_manage' => Gate::allows('ws.manageInbox'),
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

    /**
     * Cuántos cambios faltan por publicar, desde cuándo y la última publicación.
     *
     * @return array{pending: int, updated_at: string|null, published_at: string|null, version: int|null}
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

        return ['pending' => $pending, 'updated_at' => $pending > 0 ? $updated : null,
            'published_at' => $last?->number > 0 ? $last->published_at->toIso8601String() : null, 'version' => $last?->number > 0 ? $last->number : null];
    }
}
