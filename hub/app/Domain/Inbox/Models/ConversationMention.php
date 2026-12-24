<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Support\Cache\RequestMemo;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A alguien del equipo lo nombraron con «@» en una nota interna de un chat (0.88.0, docs/diseno/equipo-en-orden.md §3). Mientras no
 * venza, puede abrir ese chat aunque no sea suyo; quién abre qué lo dice `Support\ChatAccess`, nadie más lee esta tabla para eso.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string $note_id
 * @property string $user_id a quién nombraron
 * @property string|null $mentioned_by quién escribió la nota
 * @property string|null $team_id el equipo que nombraron, si le llegó por él
 * @property CarbonInterface|null $seen_at cuándo abrió el chat después
 * @property CarbonInterface|null $expires_at
 * @property CarbonInterface|null $created_at
 */
class ConversationMention extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'cmt';

    /** Cuántos días puede abrir el chat; si lo vuelven a nombrar, cuentan otros tantos. */
    public const DAYS = 30;

    private const MEMO_BUCKET = 'inbox.mentions';

    protected $fillable = ['workspace_id', 'conversation_id', 'note_id', 'user_id', 'mentioned_by', 'team_id', 'seen_at', 'expires_at'];

    protected function casts(): array
    {
        return ['seen_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /**
     * Los nombramientos que todavía valen de una persona.
     *
     * @return Builder<ConversationMention>
     */
    public static function active(string $userId): Builder
    {
        return self::query()->where('user_id', $userId)->where('expires_at', '>', now());
    }

    /**
     * Los chats donde nombraron a una persona y todavía puede abrir, y si le falta ver alguno de esos nombramientos. Una consulta por
     * petición de lectura: la usan la lista, sus números y cada fila.
     *
     * @return array<string, bool> `conversations.id` → ¿le falta verlo?
     */
    public static function chatsOf(string $userId): array
    {
        $current = app(CurrentWorkspace::class);

        return RequestMemo::current()->remember(self::MEMO_BUCKET, ($current->has() ? $current->id() : '-').'|'.$userId, function () use ($userId): array {
            $out = [];
            foreach (self::active($userId)->toBase()->selectRaw('conversation_id, MAX(CASE WHEN seen_at IS NULL THEN 1 ELSE 0 END) AS unseen')->groupBy('conversation_id')->get() as $row) {
                $out[(string) $row->conversation_id] = (int) $row->unseen === 1;
            }

            return $out;
        }, 8);
    }

    /** Se le acaban todos (salió del equipo o ya no atiende la bandeja): desde ya no puede abrir esos chats ni le quedan por ver. */
    public static function endFor(string $userId): int
    {
        $ended = self::active($userId)->update(['expires_at' => now(), 'seen_at' => now(), 'updated_at' => now()]);
        RequestMemo::current()->forget(self::MEMO_BUCKET);

        return $ended;
    }

    protected static function booted(): void
    {
        $forget = fn () => RequestMemo::current()->forget(self::MEMO_BUCKET);
        static::saved($forget);
        static::deleted($forget);
    }
}
