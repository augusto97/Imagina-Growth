<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Moments;

use App\Domain\Intelligence\Ai\Agent\Models\AgentMoment;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Pone, cambia y quita un aviso del momento (0.93.0). Vale desde ya: no pasa por el borrador del agente, porque mañana ya no sirve. */
final class SaveMoment
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @throws MomentRefused */
    public function create(Workspace $workspace, string $text, CarbonImmutable $until, string $userId, ?string $incidentId = null): AgentMoment
    {
        $text = self::clean($text);
        $moment = DB::transaction(function () use ($workspace, $text, $until, $userId, $incidentId): AgentMoment {
            // Dos personas a la vez no dejan seis.
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->value('id');
            if (AgentMoments::live($workspace->id)->count() >= AgentMoments::MAX) {
                throw new MomentRefused('moment', (string) __('Ya hay :max avisos puestos. Quita uno que ya no haga falta para poner otro.', ['max' => AgentMoments::MAX]));
            }

            return AgentMoment::query()->create(['workspace_id' => $workspace->id, 'text' => $text, 'ends_at' => $until, 'incident_id' => $incidentId, 'created_by' => $userId]);
        });
        $this->audit->handle('agent.moment_created', null, ['moment' => $moment->publicId(), 'until' => $until->toIso8601String()], $workspace->id, null, $userId);

        return $moment;
    }

    /** @throws MomentRefused */
    public function update(AgentMoment $moment, ?string $text, ?CarbonImmutable $until, string $userId): AgentMoment
    {
        $changes = array_filter(['text' => $text !== null ? self::clean($text) : null, 'ends_at' => $until], fn (mixed $v): bool => $v !== null);
        // Lo que venció o quitaron mientras lo cambiaban no revive: se escribe otro.
        if ($changes !== [] && AgentMoment::query()->whereKey($moment->id)->live()->update($changes) === 0) {
            throw new MomentRefused('moment', (string) __('Ese aviso ya no está puesto. Escribe uno nuevo.'));
        }
        $this->audit->handle('agent.moment_updated', null, ['moment' => $moment->publicId()], $moment->workspace_id, null, $userId);

        return $moment->refresh();
    }

    /** Quitarlo dos veces, o cuando ya venció, no cambia nada. */
    public function remove(AgentMoment $moment, string $userId): void
    {
        if (AgentMoment::query()->whereKey($moment->id)->live()->update(['removed_at' => now(), 'removed_by' => $userId]) > 0) {
            $this->audit->handle('agent.moment_removed', null, ['moment' => $moment->publicId()], $moment->workspace_id, null, $userId);
        }
    }

    /** @throws MomentRefused */
    private static function clean(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', UntrustedText::clean($text)));
        if (mb_strlen($text) < 3) {
            throw new MomentRefused('text', (string) __('Escribe qué está pasando, como «Hoy cerramos a las 3».'));
        }
        if (mb_strlen($text) > AgentMoments::LENGTH) {
            throw new MomentRefused('text', (string) __('Escríbelo más corto: caben :max letras.', ['max' => AgentMoments::LENGTH]));
        }

        return $text;
    }
}
