<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Un tipo de contacto propio del negocio para «¿Quién es?» (0.11.0): nombre, ícono y lo que significa. La regla que lo
 * lee es `Contacts\Support\ContactRelationship`; no leas sus columnas sueltas.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $key
 * @property string $name
 * @property string $icon
 * @property bool $is_business
 * @property bool $marketing
 * @property bool $ai_replies
 * @property bool $alerts
 * @property int $position
 * @property string|null $created_by
 */
class ContactRelationshipType extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'crt';

    /** Los íconos que se pueden elegir (la SPA tiene el mismo juego en `RELATIONSHIP_TYPE_ICONS`). */
    public const ICONS = ['tag', 'star', 'briefcase', 'handshake', 'store', 'graduation', 'heart', 'shield', 'truck', 'building', 'megaphone', 'sparkles'];

    /** Cuántos tipos propios puede tener un espacio de trabajo. */
    public const MAX = 20;

    protected $fillable = ['workspace_id', 'key', 'name', 'icon', 'is_business', 'marketing', 'ai_replies', 'alerts', 'position', 'created_by'];

    protected function casts(): array
    {
        return ['is_business' => 'boolean', 'marketing' => 'boolean', 'ai_replies' => 'boolean', 'alerts' => 'boolean', 'position' => 'integer'];
    }
}
