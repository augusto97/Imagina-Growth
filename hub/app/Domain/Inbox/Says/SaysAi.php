<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

use App\Domain\Intelligence\Ai\Support\AiAvailability;
use Illuminate\Support\Facades\DB;

/**
 * ¿La IA está leyendo lo que escriben los clientes? (0.93.0, «Si el cliente dice…»). Mientras no pueda, todo es «no» y nada se queda esperando:
 * aquí se dice por qué y dónde se arregla, para la automatización, el reparto y «Para hoy».
 */
final class SaysAi
{
    /** No contestó en buena parte de lo que se le preguntó en estas horas. */
    public const SILENT = 'silent';

    private const HOURS = 24;

    private const FAILURES = 3;

    public function __construct(private readonly AiAvailability $ai) {}

    /**
     * @return array{reason: string, stops: bool, message: string, action: array{label: string, path: string}}|null null: está leyendo. `stops`: no
     *                                                                                                              lee ninguno
     */
    public function problem(string $workspaceId): ?array
    {
        $reason = $this->ai->reason($workspaceId);
        if ($reason === null) {
            return $this->silent($workspaceId);
        }
        // Los mismos textos con los que se le dice a una estrategia que le falta la IA: el motivo cambia lo que hay que hacer.
        $text = fn (string $part): string => (string) __('strategies.requirements.'.($reason === 'disabled' ? 'ai' : 'ai_'.$reason).'.'.$part);

        return ['reason' => $reason, 'stops' => true, 'message' => $text('missing'), 'action' => ['label' => $text('action'), 'path' => in_array($reason, ['plan', 'budget'], true) ? 'facturacion' : 'ia']];
    }

    /** @return array{reason: string, stops: bool, message: string, action: array{label: string, path: string}}|null */
    private function silent(string $workspaceId): ?array
    {
        $row = DB::table('message_condition_reads')->where('workspace_id', $workspaceId)->where('created_at', '>=', now()->subHours(self::HOURS))
            ->selectRaw('COUNT(*) AS total, COUNT(failed) AS failed')->first();
        $total = (int) ($row->total ?? 0);
        $failed = (int) ($row->failed ?? 0);
        if ($failed < self::FAILURES || $failed * 2 < $total) {
            return null;
        }

        return ['reason' => self::SILENT, 'stops' => false,
            'message' => (string) __('La IA no contestó en :failed de los últimos :total mensajes, y ahí cuenta como «No». Casi siempre se arregla sola; si sigue, revisa tu IA.', ['failed' => $failed, 'total' => $total]),
            'action' => ['label' => (string) __('strategies.requirements.ai.action'), 'path' => 'ia']];
    }
}
