<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * La clave de IA de un negocio para un proveedor (0.70.0): con ella el negocio usa otros modelos, otro proveedor o más
 * esfuerzo, y ese consumo lo paga él. Una por proveedor. `secret` va cifrado y nunca sale en la API ni en los logs (solo
 * `hint`, los últimos 4 caracteres). `models` son los modelos que la clave puede usar, leídos al conectarla.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $provider anthropic | openai | gemini | openrouter
 * @property string $secret
 * @property string|null $hint
 * @property list<string>|null $models
 * @property string $status active | error
 * @property string|null $last_error
 * @property CarbonInterface|null $checked_at
 * @property CarbonInterface|null $failed_at
 * @property string|null $alert_state problema que ya se avisó, `código|modelo` (0.77.0, AiKeyStatus)
 * @property CarbonInterface|null $alert_sent_at
 * @property string|null $created_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class AiProviderKey extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'aik';

    protected $table = 'ai_provider_keys';

    protected $fillable = ['workspace_id', 'provider', 'secret', 'hint', 'models', 'status', 'last_error', 'checked_at', 'failed_at', 'created_by'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'models' => 'array',
            'checked_at' => 'datetime',
            'failed_at' => 'datetime',
            'alert_sent_at' => 'datetime',
        ];
    }

    /** @return list<string> */
    public function modelIds(): array
    {
        return array_values(array_filter(array_map(fn ($m) => is_string($m) ? $m : '', (array) ($this->models ?? [])), fn (string $m) => $m !== ''));
    }
}
