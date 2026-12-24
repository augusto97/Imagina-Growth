<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Support;

use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadTask;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Quién ve o cambia un lead (0.90.0): alguien desde el panel, la persona que conectó Claude o ChatGPT, o un token que no es de nadie. Con
 * esto el panel y el conector (`Mcp`) usan las mismas acciones con las mismas reglas: quien no ve todos los contactos (un asesor) solo ve
 * y cambia los leads que tiene a cargo.
 */
final class LeadViewer
{
    public function __construct(public readonly ?string $userId, public readonly bool $seesAll) {}

    /** Quien está usando el panel. */
    public static function panel(): self
    {
        $id = auth()->id();

        return new self($id !== null ? (string) $id : null, Gate::allows('ws.viewAllContacts'));
    }

    public function sees(Lead $lead): bool
    {
        return $this->seesAll || ($this->userId !== null && $lead->owner_id === $this->userId);
    }

    /**
     * Las tareas que puede completar o mover: las suyas (en el lead de otro también le pueden dejar una).
     */
    public function handles(LeadTask $task): bool
    {
        return $this->seesAll || ($this->userId !== null && $task->owner_id === $this->userId);
    }

    /**
     * @param  Builder<Lead>  $leads
     * @return Builder<Lead>
     */
    public function scope(Builder $leads): Builder
    {
        return $this->seesAll ? $leads : $leads->where('owner_id', $this->userId ?? '-');
    }

    /** Quién queda en la historia del lead. */
    public function actor(): string
    {
        return $this->userId ?? 'api';
    }

    /** @return 'user'|'api' */
    public function by(): string
    {
        return $this->userId !== null ? 'user' : 'api';
    }
}
