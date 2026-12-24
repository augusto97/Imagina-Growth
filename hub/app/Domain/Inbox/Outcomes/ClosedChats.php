<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Outcomes;

use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Los chats por cómo terminaron (0.88.0, docs/diseno/equipo-en-orden.md §4). **La misma consulta** para la lista de la bandeja y para «Cómo
 * terminaron los chats» (`OutcomeStats`): así una cifra abre exactamente esos chats. Cada chat cuenta una vez, con su último cierre; el
 * periodo va por días del negocio, con el último incluido.
 */
final class ClosedChats
{
    /** Se cerró sin decir cómo terminó. */
    public const NONE = 'none';

    /** Quien cierra sin ser una persona: la IA, la inactividad y las automatizaciones (0.93.0). */
    public const NOT_PEOPLE = ['ai', 'system', ChatActor::FLOW];

    /** Los filtros de la lista. */
    public const FILTERS = ['outcome', 'closed_by', 'closed_from', 'closed_to'];

    /** @return array<string, list<string>> las reglas para validarlos */
    public static function rules(): array
    {
        return [
            'outcome' => ['nullable', 'string', 'regex:/^[a-z0-9_]{2,24}$/'],
            'closed_by' => ['nullable', 'string', 'regex:/^(ai|system|flow|usr_[0-9A-Z]{26})$/'],
            'closed_from' => ['nullable', 'date_format:Y-m-d'],
            'closed_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:closed_from'],
        ];
    }

    /** @param array<string, mixed> $f */
    public static function asked(array $f): bool
    {
        return array_filter(array_intersect_key($f, array_flip(self::FILTERS)), fn ($v): bool => $v !== null && $v !== '') !== [];
    }

    /**
     * @param  Builder<Conversation>  $query
     * @param  array<string, mixed>  $f
     */
    public static function filter(Workspace $workspace, Builder $query, array $f): void
    {
        if (! self::asked($f)) {
            return;
        }
        $query->whereNotNull('outcome_at');
        $outcome = (string) ($f['outcome'] ?? '');
        if ($outcome !== '') {
            $outcome === self::NONE ? $query->whereNull('outcome') : $query->where('outcome', $outcome);
        }
        $by = (string) ($f['closed_by'] ?? '');
        if ($by !== '') {
            $query->where('outcome_by', in_array($by, self::NOT_PEOPLE, true) ? $by : (PrefixedId::decode(User::ID_PREFIX, $by) ?? '-'));
        }
        $day = fn (string $key): ?CarbonImmutable => ($f[$key] ?? '') !== '' ? CarbonImmutable::parse((string) $f[$key], self::timezone($workspace))->startOfDay() : null;
        if (($from = $day('closed_from')) !== null) {
            $query->where('outcome_at', '>=', $from->utc());
        }
        if (($to = $day('closed_to')) !== null) {
            $query->where('outcome_at', '<', $to->addDay()->utc());
        }
    }

    public static function timezone(Workspace $workspace): string
    {
        return (string) ($workspace->timezone ?: 'America/Bogota');
    }
}
