<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\AiRoute;
use App\Domain\Intelligence\Ai\Data\AiTool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * El último recurso cuando el proveedor de IA no acepta lo que pide una herramienta de otra app (0.90.0, `AiTool::$strict` en false): el agente
 * contesta igual, sin ellas. Un esquema ajeno se traduce antes a uno nuestro (`AgentApps\Support\ToolFields`), así que no debería pasar; pero si
 * pasa, no puede dejar sin respuesta a los clientes de un negocio ni quitarle el modo estricto a toda la plataforma.
 *
 * Con las mismas herramientas no se vuelve a intentar en unas horas; si cambia alguna, sí. `failing` lo dice en la pantalla de esas apps.
 */
final class LooseTools
{
    public const HOURS = 6;

    /**
     * Las que se pueden mandar: sin las de otras apps si el proveedor ya las rechazó tal como están.
     *
     * @param  list<AiTool>  $tools
     * @return list<AiTool>
     */
    public static function accepted(AiRequest $request, AiRoute $route, array $tools): array
    {
        $own = self::own($tools);

        return count($own) !== count($tools) && Cache::has(self::key($request, $route, $tools)) ? $own : $tools;
    }

    /**
     * El pedido no pasó: ¿pasa sin ellas? Solo en la primera vuelta; en las demás el proveedor ya las había aceptado.
     *
     * @template T
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  list<AiTool>  $tools
     * @param  callable(list<AiTool>): T  $send
     * @return T|null null: no eran ellas, o no hay
     */
    public static function retry(AiRequest $request, AiRoute $route, array $messages, array $tools, callable $send): mixed
    {
        $own = self::own($tools);
        if (count($own) === count($tools) || count($messages) > count($request->messages)) {
            return null;
        }
        try {
            $response = $send($own);
        } catch (Throwable) {
            return null;
        }
        Log::warning('igr.ai.loose_tools_rejected', ['feature' => $request->feature, 'workspace' => $request->workspaceId, 'model' => $route->model,
            'tools' => array_map(fn (AiTool $t): string => $t->name, self::loose($tools))]);
        Cache::put(self::key($request, $route, $tools), true, now()->addHours(self::HOURS));
        Cache::put(self::failingKey($request->workspaceId), true, now()->addHours(self::HOURS));

        return $response;
    }

    /** ¿Las herramientas de otras apps de este negocio se quedaron por fuera hace poco? */
    public static function failing(string $workspaceId): bool
    {
        return Cache::has(self::failingKey($workspaceId));
    }

    /** Cambió cuáles tiene: se vuelve a intentar. */
    public static function forget(string $workspaceId): void
    {
        Cache::forget(self::failingKey($workspaceId));
    }

    /**
     * @param  list<AiTool>  $tools
     * @return list<AiTool>
     */
    private static function own(array $tools): array
    {
        return array_values(array_filter($tools, fn (AiTool $t): bool => $t->strict));
    }

    /**
     * @param  list<AiTool>  $tools
     * @return list<AiTool>
     */
    private static function loose(array $tools): array
    {
        return array_values(array_filter($tools, fn (AiTool $t): bool => ! $t->strict));
    }

    /** @param  list<AiTool>  $tools */
    private static function key(AiRequest $request, AiRoute $route, array $tools): string
    {
        return 'igr-ai:loose:'.$request->workspaceId.':'.sha1($route->provider.'|'.$route->model.'|'.json_encode(array_map(fn (AiTool $t): array => [$t->name, $t->inputSchema], self::loose($tools))));
    }

    private static function failingKey(string $workspaceId): string
    {
        return 'igr-ai:loose-failing:'.$workspaceId;
    }
}
