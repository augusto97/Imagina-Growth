<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un envío del editor que todavía se puede deshacer (0.88.0, `Actions\HeldSends`): lo que salió con un clic, en orden. Cada parte
 * de `items` es lo que recibe `SendInboxMessage` (`type` text, media o location, con su propio `client_id`), su lugar en el envío
 * (`n`) y, si es un archivo, los datos con los que se subió (`upload`, `InboxMedia::pending`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string $user_id
 * @property string $client_id
 * @property list<array<string, mixed>>|null $items lo que falta por salir; null cuando ya salió
 * @property bool $keep_ai
 * @property string|null $quick_reply_id la respuesta rápida que se usó: lo que hace además con el chat, cuando salga (§2.3)
 * @property string $status held | releasing | sent | undone | failed
 * @property CarbonImmutable $clicked_at con milisegundos
 * @property CarbonImmutable $release_at con milisegundos
 * @property CarbonImmutable|null $locked_until
 * @property array<string, mixed>|null $problem por qué no salió: `{status, reason, until, message, until_local?, partly}`
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class HeldSend extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'ihs';

    protected $table = 'inbox_held_sends';

    /** La hora del clic va con milisegundos: dos envíos seguidos no se cruzan. */
    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['workspace_id', 'conversation_id', 'user_id', 'client_id', 'items', 'keep_ai', 'quick_reply_id', 'status', 'clicked_at', 'release_at', 'locked_until', 'problem'];

    protected $hidden = ['items', 'problem'];

    /**
     * Lo que hizo la respuesta rápida al salir (`RunQuickReplySteps::afterSend`), para decirlo en la pantalla. No se guarda.
     *
     * @var array{done: list<string>, missing: list<string>, undo: string|null}|null
     */
    public ?array $did = null;

    protected function casts(): array
    {
        return [
            'items' => 'encrypted:array', 'keep_ai' => 'boolean', 'clicked_at' => 'immutable_datetime', 'release_at' => 'immutable_datetime', 'locked_until' => 'immutable_datetime',
            'problem' => 'encrypted:array',
        ];
    }
}
