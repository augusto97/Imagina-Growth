<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Forms\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un formulario publicado en Meta (WhatsApp Flows, 0.52.0) para un número oficial: agendar (uno por número), cotizar (uno
 * por cotizador) o calificar (uno por juego de preguntas). Se publica la primera vez que se manda y otra vez solo si su
 * huella cambió (`PublishChatForm`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $channel_account_id
 * @property string $kind booking | quote | qualify
 * @property string|null $source_id
 * @property string $fingerprint
 * @property string|null $meta_flow_id
 * @property string $status published | failed | retired
 * @property string|null $last_error
 * @property CarbonInterface|null $published_at
 * @property CarbonInterface|null $created_at
 */
class WaForm extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'wfm';

    public const PUBLISHED = 'published';

    public const FAILED = 'failed';

    public const RETIRED = 'retired';

    protected $table = 'wa_forms';

    protected $fillable = ['workspace_id', 'channel_account_id', 'kind', 'source_id', 'fingerprint', 'meta_flow_id', 'status', 'last_error', 'published_at'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }
}
