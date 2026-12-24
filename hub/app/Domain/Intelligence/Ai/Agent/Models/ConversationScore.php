<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * La calificación de un tramo de un chat (0.18.0, inteligencia.md §6.15): nota de 1 a 5 con su motivo en una línea
 * (cifrado), si se resolvió (la IA sola, con el equipo, sin resolver), el sentimiento, el tema y el mensaje donde se
 * torció. El resultado de negocio (`outcome`: venta, cita o lead) sale de los datos, no de la IA. `latest` es la más nueva
 * del chat (la que muestra la bandeja). Una nota baja queda `review_status = pending` en «Por revisar» → «Experiencia».
 *
 * Calidad por asesor (0.88.0, docs/diseno/equipo-en-orden.md §7): `user_id` es de quién es la nota (`Inbox\Quality\ScorePeople`; vacío:
 * nadie del equipo) y `evidence_message_id`, el mensaje del chat que la explica. Todo promedio cuenta solo las `counted()`: a la que
 * alguien marcó «Esta nota no cuenta» le queda `excluded_at`. Quién puede ver cuál lo dice `Inbox\Quality\ScoreSight`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string|null $contact_id
 * @property string|null $user_id
 * @property bool $latest
 * @property int $score
 * @property string|null $reason
 * @property string $resolution ai | team | unresolved
 * @property string $sentiment positive | neutral | negative
 * @property string|null $topic_id
 * @property string|null $flagged_message_id
 * @property string|null $evidence_message_id
 * @property string|null $outcome sale | booking | lead
 * @property string|null $outcome_value_ws
 * @property bool $ai_involved
 * @property int $messages
 * @property Carbon|null $window_from
 * @property Carbon|null $window_until
 * @property string $source
 * @property string|null $review_status pending | taught | procedure | test_case | dismissed
 * @property string|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property Carbon $scored_at
 * @property Carbon|null $people_at cuándo se supo de quién es (vacío: una de antes de la 0.88.0, por completar)
 * @property string|null $comment lo que le dejó quien administra (cifrado)
 * @property string|null $commented_by
 * @property Carbon|null $commented_at
 * @property string|null $reply lo que contestó la persona (cifrado)
 * @property Carbon|null $replied_at
 * @property string|null $recheck la persona pidió revisarla: asked | kept | removed
 * @property string|null $recheck_note por qué (cifrado)
 * @property Carbon|null $recheck_at
 * @property string|null $rechecked_by
 * @property Carbon|null $rechecked_at
 * @property string|null $excluded_by
 * @property Carbon|null $excluded_at
 * @property string|null $ai_agent_id el agente del último turno calificado (0.23.0; null = el principal o sin IA)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ConversationScore extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'acs';

    public const RESOLUTIONS = ['ai', 'team', 'unresolved'];

    public const SENTIMENTS = ['positive', 'neutral', 'negative'];

    public const REVIEW_STATUSES = ['pending', 'taught', 'procedure', 'test_case', 'dismissed'];

    /** Desde esta nota hacia abajo un chat es «nota baja»: filtro de la bandeja y «Experiencia» en «Por revisar». */
    public const LOW = 2;

    public const REASON_MAX = 240;

    public const COMMENT_MAX = 500;

    /** Lo que contesta la persona y por qué pide revisar la nota: una línea. */
    public const REPLY_MAX = 240;

    protected $table = 'ai_conversation_scores';

    protected $fillable = ['workspace_id', 'conversation_id', 'contact_id', 'latest', 'score', 'reason', 'resolution', 'sentiment', 'topic_id',
        'flagged_message_id', 'outcome', 'outcome_value_ws', 'ai_involved', 'messages', 'window_from', 'window_until', 'source', 'review_status',
        'reviewed_by', 'reviewed_at', 'scored_at', 'ai_agent_id', 'user_id', 'evidence_message_id', 'people_at'];

    protected function casts(): array
    {
        return ['latest' => 'boolean', 'score' => 'integer', 'reason' => 'encrypted', 'ai_involved' => 'boolean', 'messages' => 'integer',
            'window_from' => 'datetime', 'window_until' => 'datetime', 'reviewed_at' => 'datetime', 'scored_at' => 'datetime',
            'comment' => 'encrypted', 'reply' => 'encrypted', 'recheck_note' => 'encrypted', 'people_at' => 'datetime', 'commented_at' => 'datetime',
            'replied_at' => 'datetime', 'recheck_at' => 'datetime', 'rechecked_at' => 'datetime', 'excluded_at' => 'datetime'];
    }

    /**
     * Las que cuentan en un promedio: sin las que alguien marcó «Esta nota no cuenta» (0.88.0).
     *
     * @param  Builder<self>  $query
     */
    public function scopeCounted(Builder $query): void
    {
        $query->whereNull('excluded_at');
    }

    public function isLow(): bool
    {
        return $this->score <= self::LOW;
    }
}
