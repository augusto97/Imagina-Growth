<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Flows\Models\Flow;
use App\Domain\Notices\Actions\NotifyTeam;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * El otro sistema al que avisa una automatización no respondió (0.84.0, revisión M13): queda anotado hasta que vuelva a responder. Lo
 * muestra el estado de la automatización (`Health\FlowHealth`) y el equipo recibe un solo aviso por paso, aunque les pase a muchas personas.
 */
final class WebhookDown
{
    /** Días que dura la marca si nadie más pasa por ese paso. */
    private const DAYS = 7;

    /** @param string $answer lo que respondió, en palabras («respondió con el error 503», «no contestó») */
    public static function mark(Workspace $workspace, Flow $flow, string $nodeId, string $host, string $answer): void
    {
        $message = __('No pudimos avisar a :host: :answer. Revisa la dirección o ese sistema.', ['host' => $host, 'answer' => $answer]);
        $key = self::key($workspace->id, $flow->id);
        $first = Cache::add($key, ['node' => $nodeId, 'message' => $message, 'since' => now()->getTimestamp()], now()->addDays(self::DAYS));
        if (! $first) {
            return;
        }
        app(NotifyTeam::class)->handle($workspace, new TeamNotice(
            kind: 'flow.webhook_down', group: 'connections',
            title: __('«:name» no pudo avisar a otro sistema', ['name' => $flow->name]),
            body: $message,
            path: self::path($flow->publicId(), $nodeId),
            dedupe: 'flow.webhook_down:'.$flow->id.':'.now()->getTimestamp(),
            subjectType: 'flow', subjectId: $flow->id,
        ));
    }

    /** Volvió a responder. */
    public static function clear(string $workspaceId, string $flowId): void
    {
        Cache::forget(self::key($workspaceId, $flowId));
    }

    /**
     * Las que tienen ese problema ahora, con el paso y qué pasó.
     *
     * @param  list<string>  $flowIds
     * @return array<string, array{node: string, message: string}>
     */
    public static function of(string $workspaceId, array $flowIds): array
    {
        if ($flowIds === []) {
            return [];
        }
        $keys = array_combine($flowIds, array_map(fn (string $id): string => self::key($workspaceId, $id), $flowIds));
        $found = Cache::many(array_values($keys));
        $out = [];
        foreach ($keys as $flowId => $key) {
            $mark = $found[$key] ?? null;
            if (is_array($mark) && is_string($mark['node'] ?? null) && is_string($mark['message'] ?? null)) {
                $out[$flowId] = ['node' => $mark['node'], 'message' => $mark['message']];
            }
        }

        return $out;
    }

    public static function path(string $flowPublicId, string $nodeId): string
    {
        return "flujos/{$flowPublicId}?paso=".rawurlencode($nodeId);
    }

    private static function key(string $workspaceId, string $flowId): string
    {
        return RedisKey::for($workspaceId, 'flow-webhook-down:'.$flowId);
    }
}
