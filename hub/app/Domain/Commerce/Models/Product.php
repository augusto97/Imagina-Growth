<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $site_id
 * @property string $external_id
 * @property string $content_hash
 * @property string|null $gtin GTIN, EAN o UPC (8 a 14 dígitos), desde el evento v15; null si la tienda no lo tiene
 * @property CarbonInterface|null $source_updated_at
 * @property bool $plus_tax su precio se muestra con «+ IVA» (0.98.0, `ProductTax`): la tienda no lo sabe
 */
class Product extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'prd';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['category_ids' => 'array', 'source_updated_at' => 'datetime', 'deleted_at' => 'datetime', 'plus_tax' => 'boolean'];
    }
}
