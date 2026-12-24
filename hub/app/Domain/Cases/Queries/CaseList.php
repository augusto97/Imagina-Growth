<?php

declare(strict_types=1);

namespace App\Domain\Cases\Queries;

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseAccess;
use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Queries\ContactSearch;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * «Conversaciones → Casos» (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.5): primero lo vencido, después lo que se vence antes. Cada quien ve los
 * suyos (`CaseAccess`), y las cifras y los conteos salen de las mismas consultas que la lista.
 *
 * El periodo es para mirar hacia atrás: los que ya se cerraron. Los abiertos salen siempre todos. Una búsqueda no mira el periodo: quien busca
 * el 1042 lo encuentra aunque se haya cerrado hace un año. «Sin responsable» cuenta también los de alguien que ya no atiende.
 *
 * @phpstan-type Filters array{state: string, days: int, q: string}
 */
final class CaseList
{
    public const STATES = ['open', 'mine', 'unassigned', 'soon', 'late', 'waiting', 'resolved', 'all'];

    /** 0 = todo. */
    public const PERIODS = [30, 90, 365, 0];

    public const PER_PAGE = 30;

    /**
     * @param  Filters  $filters
     * @return array{data: list<array<string, mixed>>, next_page: int|null, totals: array<string, int>, figures: array{open: int, late: int, resolved: int, on_time: int, days: int|float|null}, any: bool} `any`: hay alguno que pueda ver, aunque no salga con estos filtros
     */
    public function page(Workspace $ws, array $filters, int $page, string $userId, bool $seesAll): array
    {
        $agents = AssignConversation::agents($ws->id);
        $rows = $this->filtered($ws, $filters, $userId, $seesAll, $agents)->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)->get()->all();
        $figures = $this->figures($filters['days'], $userId, $seesAll);

        return [
            'data' => $this->present($ws, array_values(array_slice($rows, 0, self::PER_PAGE)), $agents),
            'next_page' => count($rows) > self::PER_PAGE ? $page + 1 : null,
            'totals' => $this->totals($ws, $filters, $userId, $seesAll, $agents),
            'figures' => $figures,
            'any' => $rows !== [] || $figures['open'] + $figures['resolved'] > 0 || $this->visible($userId, $seesAll)->exists(),
        ];
    }

    /**
     * @param  Filters  $filters
     * @param  list<string>|null  $agents  quienes atienden, si ya se buscaron
     * @return Builder<SupportCase>
     */
    public function filtered(Workspace $ws, array $filters, string $userId, bool $seesAll, ?array $agents = null): Builder
    {
        $query = $this->visible($userId, $seesAll);
        self::search($query, $ws, $filters['q']);
        $since = $filters['q'] === '' ? self::since($filters['days']) : null;
        match ($filters['state']) {
            'resolved' => $query->where('support_cases.status', 'resolved')->when($since !== null, fn (Builder $q) => $q->where('support_cases.resolved_at', '>=', $since)),
            'all' => $since === null ? null : $query->where(fn (Builder $w) => $w->whereIn('support_cases.status', SupportCase::OPEN)
                ->orWhere('support_cases.resolved_at', '>=', $since)->orWhere('support_cases.cancelled_at', '>=', $since)),
            default => $query->whereIn('support_cases.status', $filters['state'] === 'waiting' ? ['waiting'] : SupportCase::OPEN),
        };
        match ($filters['state']) {
            'mine' => $query->where('support_cases.owner_id', $userId),
            'unassigned' => $query->where(fn (Builder $w) => $w->whereNull('support_cases.owner_id')->orWhereNotIn('support_cases.owner_id', $agents ?? AssignConversation::agents($ws->id))),
            'late' => $query->where('support_cases.due_at', '<', now()),
            'soon' => $query->where('support_cases.due_at', '>=', now())->where('support_cases.due_at', '<', CaseDeadline::soonBefore($ws)),
            default => null,
        };

        return match ($filters['state']) {
            'resolved' => $query->orderByDesc('support_cases.resolved_at')->orderByDesc('support_cases.id'),
            'all' => $query->orderByRaw("support_cases.status NOT IN ('".implode("', '", SupportCase::OPEN)."')")
                ->orderByRaw('COALESCE(support_cases.resolved_at, support_cases.cancelled_at) DESC')->orderBy('support_cases.due_at')->orderBy('support_cases.id'),
            default => $query->orderBy('support_cases.due_at')->orderBy('support_cases.id'),
        };
    }

    /** El caso, si quien pregunta lo puede ver. */
    public function find(string $publicId, string $userId, bool $seesAll): ?SupportCase
    {
        $id = PrefixedId::decode(SupportCase::ID_PREFIX, $publicId);

        return $id !== null ? $this->visible($userId, $seesAll)->find($id) : null;
    }

    /**
     * Los que se le pasaron de la fecha, del más viejo al más nuevo, para «Para hoy» (0.89.0): los mismos de «Vencidos».
     *
     * @return array{count: int, oldest: CarbonInterface|null, cases: list<SupportCase>} `oldest`: cuándo se venció el primero; `cases`, los tres primeros
     */
    public function late(Workspace $ws, string $userId, bool $seesAll): array
    {
        $query = $this->filtered($ws, ['state' => 'late', 'days' => 0, 'q' => ''], $userId, $seesAll);
        $cases = array_values((clone $query)->limit(3)->get()->all());

        return ['count' => count($cases) < 3 ? count($cases) : $query->reorder()->count(), 'oldest' => $cases[0]->due_at ?? null, 'cases' => $cases];
    }

    /**
     * Las cuatro cifras del periodo: cuántos siguen abiertos (y cuántos de esos se pasaron), cuántos se resolvieron, cuántos a tiempo y los días
     * hábiles que tardaron en promedio. Los anulados no cuentan.
     *
     * @return array{open: int, late: int, resolved: int, on_time: int, days: int|float|null}
     */
    public function figures(int $days, string $userId, bool $seesAll): array
    {
        $since = self::since($days);
        $open = $this->visible($userId, $seesAll)->whereIn('support_cases.status', SupportCase::OPEN)
            ->toBase()->selectRaw('COUNT(*) AS n, SUM(support_cases.due_at < ?) AS late', [now()])->first();
        $done = $this->visible($userId, $seesAll)->where('support_cases.status', 'resolved')->when($since !== null, fn (Builder $q) => $q->where('support_cases.resolved_at', '>=', $since))
            ->toBase()->selectRaw('COUNT(*) AS n, SUM(support_cases.resolved_at <= support_cases.due_at) AS on_time, AVG(support_cases.took) AS days')->first();
        $average = $done?->days !== null ? round((float) $done->days, 1) : null;

        return ['open' => (int) ($open->n ?? 0), 'late' => (int) ($open->late ?? 0), 'resolved' => (int) ($done->n ?? 0), 'on_time' => (int) ($done->on_time ?? 0),
            'days' => $average !== null && floor($average) === $average ? (int) $average : $average];
    }

    /**
     * Las filas de la pantalla.
     *
     * @param  list<SupportCase>  $cases
     * @param  list<string>|null  $agents  quienes atienden, si ya se buscaron
     * @return list<array<string, mixed>>
     */
    public function present(Workspace $ws, array $cases, ?array $agents = null): array
    {
        if ($cases === []) {
            return [];
        }
        $agents ??= AssignConversation::agents($ws->id);
        $ids = fn (string $column): array => array_values(array_unique(array_filter(array_map(fn (SupportCase $c) => $c->getAttribute($column), $cases))));
        $people = Contact::query()->whereIn('id', $ids('contact_id'))->get()->keyBy('id');
        $open = Contact::query()->whereIn('id', $ids('contact_id'));
        ContactAccess::scope($open);
        $openIds = array_flip($open->pluck('id')->all());
        $users = User::query()->whereIn('id', $ids('owner_id'))->pluck('name', 'id')->all();
        $teams = $ids('team_id') === [] ? [] : InboxTeam::query()->whereIn('id', $ids('team_id'))->pluck('name', 'id')->all();
        $orders = $ids('order_id') === [] ? [] : Order::query()->whereIn('id', $ids('order_id'))->pluck('number', 'id')->all();

        return array_map(function (SupportCase $c) use ($ws, $people, $openIds, $users, $teams, $orders, $agents): array {
            $contact = $people->get($c->contact_id);
            $steps = $c->steps ?? [];

            return [
                'id' => $c->publicId(), 'number' => $c->number, 'kind' => $c->kind, 'status' => $c->status, 'waiting_on' => $c->waiting_on, 'check_on' => $c->check_on?->toDateString(),
                'title' => $c->title(), 'via' => $c->created_via,
                'contact' => $contact instanceof Contact ? ['id' => $contact->publicId(), 'name' => $contact->displayName() ?: ($c->sender['name'] ?? null),
                    'phone' => ContactAccess::phone($contact->phone !== null ? (string) $contact->phone : null), 'can_open' => isset($openIds[$contact->id])] : null,
                // Quien ya no atiende sigue saliendo, para que alguien lo tome.
                'owner' => $c->owner_id !== null ? ['id' => PrefixedId::encode(User::ID_PREFIX, $c->owner_id), 'name' => $users[$c->owner_id] ?? null, 'here' => in_array($c->owner_id, $agents, true)] : null,
                'team' => $c->team_id !== null && isset($teams[$c->team_id]) ? ['id' => PrefixedId::encode(InboxTeam::ID_PREFIX, $c->team_id), 'name' => $teams[$c->team_id]] : null,
                'received_at' => $c->received_at->toIso8601String(), 'due_at' => $c->due_at->toIso8601String(), 'due_on' => CaseDeadline::local($ws, $c->due_at)->toDateString(),
                'tone' => CaseDeadline::tone($ws, $c), 'left' => $c->isOpen() ? CaseDeadline::left($ws, $c->due_at) : null,
                'resolved_at' => $c->resolved_at?->toIso8601String(), 'took' => $c->took, 'on_time' => $c->onTime(), 'rating' => $c->rating, 'reopened' => $c->reopened,
                // Uno que llegó solo y nadie ha abierto, o lo que el cliente agregó después.
                'news' => $c->news_at === null ? null : (! in_array($c->created_via, ['chat', 'team'], true) && $c->news_at->lte(($c->created_at ?? now())->copy()->addSeconds(2)) ? 'new' : 'added'),
                'order' => $orders[$c->order_id ?? ''] ?? null,
                'reference' => isset($orders[$c->order_id ?? '']) ? null : $c->reference, // lo que escribió, si no se encontró el pedido
                'steps' => $steps !== [] ? ['done' => count(array_filter(array_column($steps, 'done_at'))), 'total' => count($steps)] : null,
            ];
        }, $cases);
    }

    /**
     * Para la franja del chat, el perfil y «ya tiene uno abierto»: las mismas filas. Del que lleva otra persona, solo el número, en qué va, su
     * fecha y quién lo tiene; `id` null, porque no lo puede abrir.
     *
     * @param  list<SupportCase>  $cases
     * @return list<array<string, mixed>>
     */
    public function brief(Workspace $ws, array $cases, string $userId, bool $seesAll): array
    {
        if ($cases === []) {
            return [];
        }
        $sees = $seesAll ? null : array_flip($this->visible($userId, false)->whereIn('support_cases.id', array_map(fn (SupportCase $c): string => $c->id, $cases))->pluck('id')->all());
        $rows = $this->present($ws, $cases);
        foreach ($cases as $i => $case) {
            $rows[$i]['reopen_until'] = ($until = CaseDeadline::reopenUntil($ws, $case)) !== null && $until->isFuture() ? CaseDeadline::local($ws, $until)->toDateString() : null;
            if ($sees !== null && ! isset($sees[$case->id])) {
                $rows[$i] = array_replace($rows[$i], ['id' => null, 'title' => '', 'contact' => null, 'order' => null, 'reference' => null, 'rating' => null, 'news' => null, 'steps' => null]);
            }
        }

        return $rows;
    }

    /**
     * Los que hay que tener a la vista en el chat de una persona: los abiertos, primero el que se vence antes. Sin ninguno, el que se respondió hace
     * poco si después volvió a escribir: quizás no quedó resuelto. Si no tiene, cuesta una sola consulta.
     *
     * @return list<array<string, mixed>>
     */
    public function ofChat(Workspace $ws, Conversation $chat, string $userId, bool $seesAll): array
    {
        $wrote = $chat->last_inbound_at;
        $cases = SupportCase::query()->where('contact_id', $chat->contact_id)->where(fn (Builder $w) => $w->whereIn('status', SupportCase::OPEN)
            ->when($wrote !== null, fn (Builder $q) => $q->orWhere(fn (Builder $x) => $x->where('status', 'resolved')->where('resolved_at', '<', $wrote)->where('resolved_at', '>=', now()->subDays(CaseDesk::REOPEN_DAYS + 1)))))
            ->orderByRaw("status = 'resolved'")->orderBy('due_at')->limit(4)->get();
        $open = $cases->filter(fn (SupportCase $c): bool => $c->isOpen())->take(3);
        $shown = $open->isNotEmpty() ? $open : $cases->filter(fn (SupportCase $c): bool => CaseDeadline::reopenUntil($ws, $c)?->isFuture() === true)->sortByDesc('resolved_at')->take(1);

        return $this->brief($ws, array_values($shown->all()), $userId, $seesAll);
    }

    /** @return Builder<SupportCase> */
    public function visible(string $userId, bool $seesAll): Builder
    {
        return CaseAccess::visible(SupportCase::query(), $userId, $seesAll);
    }

    /**
     * Cuántos hay en cada filtro, con la búsqueda y el periodo de la pantalla.
     *
     * @param  Filters  $filters
     * @param  list<string>  $agents
     * @return array<string, int>
     */
    private function totals(Workspace $ws, array $filters, string $userId, bool $seesAll, array $agents): array
    {
        $out = [];
        $here = $agents === [] ? '0' : implode(', ', array_fill(0, count($agents), '?'));
        $open = $this->filtered($ws, ['state' => 'open'] + $filters, $userId, $seesAll)->reorder()->toBase()->selectRaw(
            "COUNT(*) AS open, SUM(support_cases.owner_id = ?) AS mine, SUM(support_cases.owner_id IS NULL OR support_cases.owner_id NOT IN ({$here})) AS unassigned,
            SUM(support_cases.due_at >= ? AND support_cases.due_at < ?) AS soon, SUM(support_cases.due_at < ?) AS late, SUM(support_cases.status = 'waiting') AS waiting",
            [$userId, ...$agents, now(), CaseDeadline::soonBefore($ws), now()])->first();
        foreach (self::STATES as $state) {
            $out[$state] = in_array($state, ['resolved', 'all'], true) ? $this->filtered($ws, ['state' => $state] + $filters, $userId, $seesAll)->reorder()->count() : (int) ($open->{$state} ?? 0);
        }

        return $out;
    }

    /**
     * Por el número del caso («1042», «#1042», «caso 1042»), la persona (nombre, correo o teléfono) o su pedido.
     *
     * @param  Builder<SupportCase>  $query
     */
    private static function search(Builder $query, Workspace $ws, string $q): void
    {
        $q = trim($q);
        if ($q === '') {
            return;
        }
        $contacts = Contact::query()->select('id');
        ContactSearch::apply($contacts, $ws, $q);
        $orders = Order::query()->select('id')->where(fn (Builder $w) => $w->where('number', ltrim($q, '#'))->orWhere('external_id', ltrim($q, '#')));
        $number = preg_match('/^(?:caso\s*)?(?:#|n[.º°]*\s*)?(\d{4,9})$/iu', $q, $m) === 1 ? (int) $m[1] : null;
        $query->where(fn (Builder $w) => $w->whereIn('support_cases.contact_id', $contacts)
            ->orWhereIn('support_cases.order_id', $orders)
            ->orWhere('support_cases.reference', 'like', '%'.addcslashes($q, '%_\\').'%')
            ->when($number !== null, fn (Builder $x) => $x->orWhere('support_cases.number', $number)));
    }

    private static function since(int $days): ?CarbonImmutable
    {
        return $days > 0 ? CarbonImmutable::now()->subDays($days) : null;
    }
}
