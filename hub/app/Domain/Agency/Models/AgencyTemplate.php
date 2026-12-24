<?php

declare(strict_types=1);

namespace App\Domain\Agency\Models;

use App\Support\Ids\HasPrefixedUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Plantilla maestra de la agencia (M22): un flujo, segmento, widget, plantilla, campaña, el agente o un kit en forma portable
 * (`Portable\PortableExporter`), sin IDs de un espacio de trabajo ni datos de contactos. `payload` es su última versión; las anteriores, en
 * `versions` (0.94.0). Al borrarla, las piezas de los clientes se quedan: solo dejan de estar unidas.
 *
 * @property string $id
 * @property string $account_id
 * @property string $kind
 * @property string $name
 * @property string|null $description
 * @property array<string, mixed> $payload
 * @property int $version
 * @property string|null $source_workspace_id
 * @property string|null $source_piece_id
 * @property string|null $created_by
 */
class AgencyTemplate extends Model
{
    use HasPrefixedUlid;

    public const ID_PREFIX = 'atp';

    protected $fillable = ['account_id', 'kind', 'name', 'description', 'payload', 'version', 'source_workspace_id', 'source_piece_id', 'created_by'];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['payload' => 'array', 'version' => 'integer'];
    }

    protected static function booted(): void
    {
        static::deleted(function (self $template): void {
            AgencyTemplateVersion::query()->where('template_id', $template->id)->delete();
            AgencyInstall::query()->where('template_id', $template->id)->delete();
            AgencyRollout::query()->where('template_id', $template->id)->update(['template_id' => null]);
        });
    }

    /** @return HasMany<AgencyTemplateVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(AgencyTemplateVersion::class, 'template_id');
    }
}
