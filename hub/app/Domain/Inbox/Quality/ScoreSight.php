<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Quality;

use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * **La** regla de quién ve una nota (0.88.0, docs/diseno/equipo-en-orden.md §7). La de un chat que atendió una persona habla de ella: la ven
 * quienes administran la bandeja y, si el dueño lo prende (`QualityRules`), ella misma. La de un chat que no atendió nadie del equipo la ve
 * quien puede abrir ese chat, como desde la 0.18.0. Mientras no se sepa de quién es (`people_at`), solo quienes administran.
 *
 * Es para la nota y su porqué. Un comentario siempre le llega a la persona (`ScoreCards::comment`), y el tema del chat lo ve cualquiera.
 */
final class ScoreSight
{
    private function __construct(public readonly string $me, public readonly bool $manages, public readonly bool $own) {}

    public static function for(Workspace $workspace, string $userId): self
    {
        return new self($userId, Gate::allows('ws.manageInbox'), QualityRules::peopleSee($workspace));
    }

    /** La de quien hace la petición, en el negocio en el que está. */
    public static function current(): self
    {
        return self::for(app(CurrentWorkspace::class)->get(), (string) auth()->id());
    }

    /**
     * @param  Builder<ConversationScore>  $query
     * @return Builder<ConversationScore>
     */
    public function apply(Builder $query): Builder
    {
        return $this->manages ? $query : $query->whereNotNull('people_at')
            ->where(fn (Builder $q) => $q->whereNull('user_id')->when($this->own, fn (Builder $w) => $w->orWhere('user_id', $this->me)));
    }

    public function sees(ConversationScore $score): bool
    {
        return $this->manages || ($score->people_at !== null && ($score->user_id === null || ($this->own && $score->user_id === $this->me)));
    }
}
