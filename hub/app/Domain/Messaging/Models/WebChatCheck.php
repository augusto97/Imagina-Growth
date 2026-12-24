<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Una comprobación de quién es la persona del chat de la web (0.90.0, docs/diseno/conexiones-abiertas.md §6).
 *
 * Empieza cuando se le pide (`channel` vacío: la tarjeta espera su correo o su WhatsApp), sigue con el código que pidió
 * (`code_hash`, `expires_at`, `attempts`) y, si lo escribe bien, vale 24 horas (`verified_at`, `valid_until`) en ese navegador:
 * el que tiene su ID en el `chat_token` (`ChatToken`). `ended_at`: la cerró, se comprobó con otro código o salió.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $site_id
 * @property string $conversation_id
 * @property string|null $contact_id de quién es; vacío si ese dato no es de nadie
 * @property string $asked_by agent | team | visitor | store
 * @property string|null $asked_user_id
 * @property string|null $message_id
 * @property string|null $channel email | whatsapp | session
 * @property string|null $to_bidx
 * @property string|null $to_mask
 * @property string|null $code_hash
 * @property int $attempts
 * @property string|null $send_error
 * @property Carbon|null $sent_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $verified_at
 * @property Carbon|null $valid_until
 * @property string|null $from_message_id
 * @property Carbon|null $ended_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WebChatCheck extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'wcc';

    public const EMAIL = 'email';

    public const WHATSAPP = 'whatsapp';

    /** Entró con su cuenta de la tienda: la firma del sitio hace las veces del código. */
    public const SESSION = 'session';

    protected $table = 'web_chat_checks';

    protected $fillable = ['workspace_id', 'site_id', 'conversation_id', 'contact_id', 'asked_by', 'asked_user_id', 'message_id', 'channel', 'to_bidx', 'to_mask',
        'code_hash', 'attempts', 'send_error', 'sent_at', 'expires_at', 'verified_at', 'valid_until', 'from_message_id', 'ended_at'];

    protected $hidden = ['code_hash', 'to_bidx'];

    /** @var array<string, mixed> */
    protected $attributes = ['attempts' => 0];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'sent_at' => 'datetime',
            'expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'valid_until' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /** ¿Todavía vale para dar sus datos? */
    public function isValid(): bool
    {
        return $this->verified_at !== null && $this->ended_at === null && $this->valid_until !== null && $this->valid_until->isFuture();
    }

    /** ¿Espera un código que todavía sirve? */
    public function waitsForCode(int $maxAttempts): bool
    {
        return $this->channel !== null && $this->verified_at === null && $this->ended_at === null
            && $this->expires_at !== null && $this->expires_at->isFuture() && $this->attempts < $maxAttempts;
    }
}
