<?php

declare(strict_types=1);

namespace App\Domain\Home\Morning;

use App\Domain\Home\Brief\Brief;
use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSources;
use App\Domain\Home\Brief\BriefStates;
use App\Domain\Home\Brief\Fixes\FixHandlers;
use App\Domain\Home\Brief\MorningBrief;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Home\Queries\Yesterday;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Qué dice el resumen de la mañana de cada persona (0.89.0, docs/diseno/se-mantiene-solo.md §2.2): cómo fue ayer y los puntos de «Para hoy»
 * que tocan. Son los mismos tres del Inicio (`MorningBrief`), en su orden; de esos van los que no se le han avisado, los que empeoraron la
 * mitad más y los que llevan una semana. Sin nada nuevo ni movimiento no hay aviso (null).
 *
 * Lo que grita en rojo arriba del Inicio y los chats que esperan van con lo de ayer cada vez que hay aviso, pero por sí solos no hacen uno
 * diario: el rojo, una vez; los chats, si alguien más empezó a esperar. Lo que se arregló se olvida: si vuelve a pasar, es nuevo.
 *
 * Corre con el espacio de trabajo activo.
 *
 * @phpstan-import-type Alert from MorningNotice
 * @phpstan-import-type Point from MorningNotice
 */
final class MorningNotices
{
    /** Las claves de lo que no es un punto, en `home_brief_states`. */
    private const WAITING = 'chats_waiting';

    private const ALERT = 'alert:';

    public function __construct(
        private readonly MorningBrief $brief,
        private readonly BriefSources $sources,
        private readonly HomeConversations $conversations,
        private readonly Yesterday $yesterday,
        private readonly FixHandlers $fixes,
    ) {}

    /**
     * @param  CarbonImmutable  $from  desde qué día se cuenta: ayer, o el último día hábil
     * @param  bool  $weekly  si cada semana se le repite lo que sigue sin arreglar
     */
    public function for(Workspace $workspace, BriefContext $context, User $user, CarbonImmutable $from, bool $weekly = true): ?MorningNotice
    {
        [$brief, $alerts, $waiting] = $this->now($workspace, $context);
        $told = $this->told($workspace, $context, $user, [
            ...array_map(fn (array $a) => self::ALERT.$a['key'], $alerts), ...($waiting['count'] > 0 ? [self::WAITING] : []),
            ...array_map(fn (BriefPoint $p) => $p->key, [...$brief->all(), ...$brief->noticeOnly]),
        ]);
        $new = fn (string $key, ?float $value): bool => BriefStates::due($value, $told[$key] ?? null, $context->now, $weekly)
            || ($key === self::WAITING && $waiting['latest']?->greaterThan(BriefStates::noticedAt($told[$key])) === true);
        $notice = $this->write($workspace, $context, $user, $from, $brief, $alerts, $waiting['count'], $new);

        return $notice->hasNews() || $notice->happened !== '' ? $notice : null;
    }

    /** Lo de hoy completo, se le haya dicho o no: lo que responde «Pregúntale a la IA» a «¿qué hago hoy?», con las mismas palabras. */
    public function today(Workspace $workspace, BriefContext $context, User $user): MorningNotice
    {
        [$brief, $alerts, $waiting] = $this->now($workspace, $context);

        return $this->write($workspace, $context, $user, $context->now->subDay(), $brief, $alerts, $waiting['count'], fn (): bool => true);
    }

    /** Lo que se le dijo queda con su cifra: no se repite mientras no empeore o pase una semana. */
    public function markTold(Workspace $workspace, User $user, MorningNotice $notice, CarbonImmutable $now): void
    {
        $values = [];
        foreach ($notice->points as $point) {
            $values[$point['key']] = $point['value'];
        }
        foreach ($notice->alerts as $alert) {
            $values[self::ALERT.$alert['key']] = $alert['value'];
        }
        if ($notice->waiting > 0) {
            $values[self::WAITING] = (float) $notice->waiting;
        }
        BriefStates::markNoticed($workspace, (string) $user->id, $values, $now);
    }

    /**
     * Lo que pasa ahora: los puntos, lo que grita en rojo y los chats que esperan. Si en el Inicio no está la tarjeta de los chats, los que
     * esperan ya son un punto de la lista y no se dicen dos veces.
     *
     * @return array{0: Brief, 1: list<array{key: string, to: string, count?: int}>, 2: array{count: int, latest: CarbonImmutable|null}}
     */
    private function now(Workspace $workspace, BriefContext $context): array
    {
        $brief = $this->brief->for($workspace, $context);

        return [$brief, MorningBrief::alerts($workspace, $context, $this->conversations),
            $context->strategies->module('inbox') && $brief->find('reply_conversations') === null ? self::waiting($workspace) : ['count' => 0, 'latest' => null]];
    }

    /**
     * @param  list<array{key: string, to: string, count?: int}>  $alerts
     * @param  Closure(string, float|null): bool  $new  si esa clave, con esa cifra, no se le ha dicho
     */
    private function write(Workspace $workspace, BriefContext $context, User $user, CarbonImmutable $from, Brief $brief, array $alerts, int $waiting, Closure $new): MorningNotice
    {
        $points = array_slice(array_values(array_filter([...$brief->noticeOnly, ...$brief->top], fn (BriefPoint $p) => $new($p->key, $p->magnitude))), 0, MorningBrief::TOP);
        $since = $from->isSameDay($context->now->subDay()) ? __('home.daily.yesterday') : __('home.daily.since', ['day' => $from->isoFormat('dddd')]);

        return new MorningNotice(
            greeting: self::greeting($user),
            since: $since,
            happened: $context->strategies->module('inbox') ? self::happened($workspace, $this->yesterday->of($workspace, $context->now, $from), $since) : '',
            waiting: $waiting,
            newWaiting: $waiting > 0 && $new(self::WAITING, (float) $waiting),
            alerts: array_map(fn (array $a) => self::alert($a, $user, $new(self::ALERT.$a['key'], isset($a['count']) ? (float) $a['count'] : null)), $alerts),
            points: array_map($this->point(...), $points),
            others: count(array_filter($brief->all(), fn (BriefPoint $p) => ! in_array($p, $points, true))),
        );
    }

    /**
     * Lo que ya se le avisó y sigue pasando; lo que se arregló se olvida.
     *
     * @param  list<string>  $happening  lo que se sabe que sigue
     * @return array<string, \stdClass>
     */
    private function told(Workspace $workspace, BriefContext $context, User $user, array $happening): array
    {
        $told = BriefStates::noticed($workspace, (string) $user->id);
        $missing = array_diff(array_keys($told), $happening);
        $ours = array_filter($missing, fn (string $key) => $key === self::WAITING || str_starts_with($key, self::ALERT));
        // Un punto que ya no sale en su lista puede seguir sin arreglar: lo descartó, o la fuente solo muestra los primeros.
        $gone = [...array_values($ours), ...$this->sources->gone($workspace, $context, array_values(array_diff($missing, $ours)))];
        BriefStates::forget($workspace, (string) $user->id, $gone);

        return array_diff_key($told, array_flip($gone));
    }

    /** @return array{count: int, latest: CarbonImmutable|null} los que esperan a una persona y desde cuándo espera el último que llegó */
    private static function waiting(Workspace $workspace): array
    {
        $row = HomeConversations::waitingQuery($workspace->id)->selectRaw('COUNT(*) AS c, MAX(COALESCE(conversations.awaiting_since, conversations.last_inbound_at)) AS latest')->first();

        return ['count' => (int) ($row->c ?? 0), 'latest' => isset($row->latest) ? CarbonImmutable::parse((string) $row->latest, 'UTC') : null];
    }

    /** @param array{attended: int, resolved_alone: int, sales: array{total: string, orders: int}} $facts */
    private static function happened(Workspace $workspace, array $facts, string $since): string
    {
        [$n, $alone, $orders] = [$facts['attended'], $facts['resolved_alone'], $facts['sales']['orders']];
        $attended = match (true) {
            $n === 0 => '',
            $alone >= $n => trans_choice('home.daily.attended_all', $n, ['since' => $since, 'n' => Money::number($n)]),
            $alone > 0 => __('home.daily.attended_some', ['since' => $since, 'n' => Money::number($n), 'alone' => Money::number($alone)]),
            default => trans_choice('home.daily.attended', $n, ['since' => $since, 'n' => Money::number($n)]),
        };
        $sales = $orders === 0 ? '' : trans_choice('home.daily.'.($attended === '' ? 'sales_since' : 'sales'), $orders,
            ['since' => $since, 'n' => Money::number($orders), 'amount' => Money::format((float) $facts['sales']['total'], (string) ($workspace->currency ?: 'COP'))]);

        return trim($attended.' '.$sales);
    }

    private static function greeting(User $user): string
    {
        $first = trim(explode(' ', trim((string) $user->name))[0]);

        return __('home.daily.greeting', ['name' => $first !== '' ? ', '.self::plain($first) : '']);
    }

    /**
     * @param  array{key: string, to: string, count?: int}  $alert
     * @return Alert
     */
    private static function alert(array $alert, User $user, bool $new): array
    {
        $n = $alert['count'] ?? 1;

        return ['key' => $alert['key'], 'title' => trans_choice('home.daily.alerts.'.$alert['key'].'.title', $n, ['n' => $n]), 'body' => __('home.daily.alerts.'.$alert['key'].'.body'),
            // La IA apagada en la plataforma solo la arregla quien la administra.
            'to' => $alert['key'] === 'ai_off' && ! $user->is_platform_admin ? null : $alert['to'], 'value' => isset($alert['count']) ? (float) $alert['count'] : null, 'new' => $new];
    }

    /** @return Point */
    private function point(BriefPoint $p): array
    {
        return ['key' => $p->key, 'title' => self::plain($p->title), 'why' => self::plain($p->why), 'action' => $p->action,
            'to' => $this->fixes->kind($p) === 'link' ? $p->fix['to'] : MorningNotice::pointPath($p->key), 'value' => $p->magnitude];
    }

    /** En una línea y sin enlaces: un punto puede llevar lo que preguntó un cliente. */
    private static function plain(string $text): string
    {
        return trim((string) preg_replace(['/\[([^\]]*)\]\([^)]*\)/u', '~(?:[a-z][a-z0-9+.-]*://|www\.)\S+~iu', '/\s+/u'], ['$1', '', ' '], strip_tags($text)));
    }
}
