<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Inbox\Models\InboxTeam;
use Illuminate\Database\Eloquent\Builder;

/**
 * Qué casos ve cada quien (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.5): lo mismo que en los chats (`InboxQuery::visible`). Quien ve todos los
 * contactos (`viewAllContacts`), todos. Los demás, los suyos, los que abrieron, los de su equipo que nadie ha tomado y los del chat que atienden.
 */
final class CaseAccess
{
    /**
     * @param  Builder<SupportCase>  $query
     * @return Builder<SupportCase>
     */
    public static function visible(Builder $query, string $userId, bool $seesAll): Builder
    {
        if ($seesAll) {
            return $query;
        }
        $teams = InboxTeam::idsOf($userId);

        return $query->where(fn (Builder $w) => $w->where('support_cases.owner_id', $userId)->orWhere('support_cases.created_by', $userId)
            ->when($teams !== [], fn (Builder $t) => $t->orWhere(fn (Builder $x) => $x->whereNull('support_cases.owner_id')->whereIn('support_cases.team_id', $teams)))
            ->orWhereExists(fn ($c) => $c->selectRaw('1')->from('conversations')->whereColumn('conversations.workspace_id', 'support_cases.workspace_id')
                ->whereColumn('conversations.id', 'support_cases.conversation_id')->where('conversations.assignee_id', $userId)));
    }

    public static function sees(SupportCase $case, string $userId, bool $seesAll): bool
    {
        return $seesAll || self::visible(SupportCase::query()->whereKey($case->id), $userId, false)->exists();
    }
}
