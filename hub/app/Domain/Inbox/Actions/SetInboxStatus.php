<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Jobs\AskIfBack;
use App\Domain\Inbox\Models\InboxStatus;
use App\Domain\Inbox\Realtime\InboxPeopleChanged;
use App\Domain\Inbox\Support\StatusMoved;
use App\Domain\Inbox\Support\TeamStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **La** puerta para cambiar el estado de una persona que atiende (0.88.0, `Support\TeamStatus`): lo hace ella, alguien que
 * administra o la app («Ausente»). Vale para todos sus aparatos porque se guarda en el hub, y el latido de ninguno lo cambia
 * (`InboxPresence::heartbeat`).
 *
 * Gana el último que cambia, salvo que mande `$seen` (la `version` de lo que veía en su pantalla): si entre tanto cambió, no lo
 * pisa y dice cómo quedó (`StatusMoved`). Así quien administra no le borra a alguien la pausa que se acaba de poner, ni un
 * «15 minutos más» de un celular viejo revive una pausa que ya terminó.
 */
final class SetInboxStatus
{
    public function __construct(private readonly InboxPresence $presence) {}

    /**
     * @param  string|null  $by  quién lo cambia (ella misma, alguien que administra) o null si es la app
     * @param  string|null  $seen  la `version` que veía quien lo cambia
     *
     * @throws StatusMoved si ya no era el que veía
     */
    public function handle(string $workspaceId, string $userId, string $status, ?CarbonImmutable $backAt, ?string $by, ?string $seen = null): InboxStatus
    {
        // Con reintentos: la primera vez, dos aparatos a la vez chocan al crear la fila (es una por persona y negocio).
        $row = DB::transaction(function () use ($workspaceId, $userId, $status, $backAt, $by, $seen): InboxStatus {
            $row = InboxStatus::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->lockForUpdate()->first();
            if ($seen !== null && $seen !== TeamStatus::version($row)) {
                throw new StatusMoved($row);
            }
            $values = ['status' => $status, 'back_at' => $backAt, 'set_by' => $by, 'since' => now()];
            $row ??= InboxStatus::query()->createOrFirst(['workspace_id' => $workspaceId, 'user_id' => $userId], $values);
            $row->forceFill($values)->save();

            return $row;
        }, 3);

        // Quien se pone «Disponible» tiene la app abierta: cuenta desde ya. Si se lo pone otra persona, desde que su app avise.
        if ($status !== TeamStatus::AVAILABLE || $by === $userId) {
            $this->presence->heartbeat($workspaceId, $userId, $status === TeamStatus::AVAILABLE);
        }
        if ($row->back_at !== null) {
            AskIfBack::dispatch($workspaceId, $userId, TeamStatus::version($row))->delay($row->back_at)->afterCommit();
        }
        event(new InboxPeopleChanged($workspaceId, $userId));

        return $row;
    }
}
