<?php

declare(strict_types=1);

namespace App\Domain\ImaginaProposals\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * El Imagina Proposals del negocio (0.80.0, modulos.md M19), uno por negocio. El secreto lo genera Proposals al crear su
 * webhook con la dirección de aquí; sin él todavía no se acepta ningún aviso.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $secret
 * @property array<string, string>|null $stages a qué etapa del embudo principal pasa el lead: `{viewed, signed, paid}`
 * @property CarbonInterface|null $last_event_at
 * @property string|null $last_result test | moved | noted | no_contact | no_lead
 * @property string|null $created_by
 * @property CarbonInterface|null $created_at
 */
class ProposalConnection extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'prc';

    /** Lo que le puede pasar a una propuesta, en orden. */
    public const STEPS = ['viewed', 'signed', 'paid'];

    protected $fillable = ['workspace_id', 'secret', 'stages', 'last_event_at', 'last_result', 'created_by'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'stages' => 'array', 'last_event_at' => 'datetime'];
    }

    public function isReady(): bool
    {
        return (string) $this->secret !== '';
    }

    /** La dirección que se pega en Proposals. */
    public function url(): string
    {
        return rtrim((string) config('app.url'), '/').'/webhooks/imagina-proposals/'.$this->publicId();
    }
}
