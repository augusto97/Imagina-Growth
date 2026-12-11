<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un chat que llegó de un anuncio (0.29.0, R4): lo deja `AdChatOrigin::record` con cada entrante que trae el anuncio.
 *
 * @property string $workspace_id
 * @property string $contact_id
 * @property string|null $conversation_id
 * @property string $message_id
 * @property string $channel
 * @property string $platform
 * @property string|null $source_type
 * @property string|null $ad_id
 * @property bool $has_click_id
 * @property Carbon $arrived_at
 */
class AdChatArrival extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    protected $table = 'ad_chat_arrivals';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['has_click_id' => 'boolean', 'arrived_at' => 'datetime'];
    }
}
