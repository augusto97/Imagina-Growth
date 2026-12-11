<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * «Lo que dicen los clientes» de un producto (0.34.0, W10, modulos.md M15): el resumen con IA de sus reseñas
 * publicadas, que la ficha muestra sin llamar a la IA. Lo escribe `RefreshProductReviewSummaries`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $site_id
 * @property string $external_product_id
 * @property string $summary
 * @property list<string>|null $positives
 * @property list<string>|null $negatives
 * @property int $reviews_count
 * @property string|float|null $average
 * @property string $fingerprint
 * @property CarbonInterface $generated_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class ProductReviewSummary extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'prs';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'positives' => 'array',
            'negatives' => 'array',
            'reviews_count' => 'integer',
            'generated_at' => 'datetime',
        ];
    }

    /** @return array{text: string, positives: list<string>, negatives: list<string>, count: int, updated_at: string|null} */
    public function present(): array
    {
        return [
            'text' => $this->summary,
            'positives' => array_values(array_map('strval', $this->positives ?? [])),
            'negatives' => array_values(array_map('strval', $this->negatives ?? [])),
            'count' => $this->reviews_count,
            'updated_at' => $this->generated_at->toIso8601String(),
        ];
    }
}
