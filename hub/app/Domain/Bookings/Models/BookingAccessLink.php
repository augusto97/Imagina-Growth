<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * El enlace personal de la agenda (0.79.0, docs/diseno/acciones-chat-citas-pago.md §5.3): abre la página de reservas como
 * esa persona. Solo se guarda la huella del enlace (sha256): en claro se muestra una vez, al crearlo.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $contact_id
 * @property string $token_hash
 * @property string $created_via chat | team | page
 * @property string|null $created_by
 * @property CarbonInterface $expires_at
 * @property CarbonInterface|null $last_used_at
 * @property int $uses
 * @property CarbonInterface|null $revoked_at
 */
class BookingAccessLink extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'bal';

    protected $fillable = ['workspace_id', 'contact_id', 'token_hash', 'created_via', 'created_by', 'expires_at', 'last_used_at', 'uses', 'revoked_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_used_at' => 'datetime', 'uses' => 'integer', 'revoked_at' => 'datetime'];
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }
}
