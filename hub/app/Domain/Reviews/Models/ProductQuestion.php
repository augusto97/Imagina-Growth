<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Una pregunta con su respuesta en la ficha de un producto (0.56.0, modulos.md M15). `product_id` es el `products.id`
 * del hub; `conversation_id` y `message_id` solo dicen de qué chat salió (se quitan al borrar el contacto). Lo publicado
 * de cada producto viaja al sitio con `product.qa.set` (`SyncProductQaToSite`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $site_id
 * @property string $product_id
 * @property string $question
 * @property string|null $answer
 * @property string $status
 * @property int $position
 * @property string $source
 * @property string|null $conversation_id
 * @property string|null $message_id
 * @property string|null $created_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class ProductQuestion extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'pq';

    public const STATUSES = ['draft', 'published', 'hidden'];

    public const SOURCES = ['chat', 'manual'];

    protected $guarded = [];

    protected $attributes = ['status' => 'draft', 'source' => 'manual', 'position' => 0];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }
}
