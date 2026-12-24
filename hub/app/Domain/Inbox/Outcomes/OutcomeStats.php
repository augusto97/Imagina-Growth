<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Outcomes;

use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;

/**
 * «Cómo terminaron los chats» (0.88.0, docs/diseno/equipo-en-orden.md §4): cuántos chats se cerraron en el periodo y con qué resultado, por
 * persona y por canal. Sale de la misma consulta de la lista (`ClosedChats`), con lo que quien mira puede abrir y sin la familia, el
 * equipo ni los proveedores. **No es dinero**: «Vendido» lo dice quien cierra; las ventas salen de los pedidos y de los cobros.
 */
final class OutcomeStats
{
    /**
     * Las celdas sueltas (resultado, quién lo cerró y canal) y con qué nombrarlas: la pantalla suma lo que haga falta sin volver a pedirlo.
     *
     * @param  string  $from  el primer día (`Y-m-d`, en la hora del negocio)
     * @param  string  $to  el último, incluido
     * @return array{from: string, to: string, since: string|null, total: int, outcomes: list<array{key: string, name: string, color: string, archived: bool}>, people: list<array{id: string, name: string|null}>, channels: list<string>, cells: list<array{outcome: string|null, by: string, channel: string, chats: int}>}
     */
    public function handle(Workspace $workspace, string $userId, bool $seesAll, string $from, string $to): array
    {
        $query = ChatAccess::own(Conversation::query(), $userId, $seesAll)->whereNotIn('contact_id', ContactRelationship::nonBusinessIds());
        ClosedChats::filter($workspace, $query, ['closed_from' => $from, 'closed_to' => $to]);
        $rows = $query->toBase()->selectRaw('outcome, outcome_by, channel_account_id, COUNT(*) AS n')->groupBy('outcome', 'outcome_by', 'channel_account_id')->get();
        $channels = ChannelAccount::query()->whereIn('id', $rows->pluck('channel_account_id')->unique()->all())->get(['id', 'channel'])->mapWithKeys(fn (ChannelAccount $a): array => [$a->id => $a->channel->value]);
        $cells = [];
        foreach ($rows as $r) {
            $by = PrefixedId::isUlid((string) $r->outcome_by) ? PrefixedId::encode(User::ID_PREFIX, (string) $r->outcome_by) : (in_array((string) $r->outcome_by, ClosedChats::NOT_PEOPLE, true) ? (string) $r->outcome_by : 'system');
            $channel = (string) ($channels[$r->channel_account_id] ?? 'whatsapp');
            $id = $r->outcome.'|'.$by.'|'.$channel;
            $cells[$id] = ['outcome' => $r->outcome !== null ? (string) $r->outcome : null, 'by' => $by, 'channel' => $channel, 'chats' => ($cells[$id]['chats'] ?? 0) + (int) $r->n];
        }
        $cells = array_values($cells);

        return ['from' => $from, 'to' => $to, 'since' => $this->since($workspace), 'total' => array_sum(array_column($cells, 'chats')), 'outcomes' => $this->outcomes($workspace, $cells), 'people' => $this->people($cells),
            'channels' => array_values(array_unique(array_column($this->sorted($cells, 'channel'), 'channel'))), 'cells' => $cells];
    }

    /** El día en que se cerró el primero que cuenta: los de antes no dicen cómo terminaron, y la pantalla lo aclara. */
    private function since(Workspace $workspace): ?string
    {
        // `MIN` no mira los nulos: sin pedirlo aparte sale directo del índice, y no recorre todos los cierres del negocio.
        $first = Conversation::query()->min('outcome_at');

        return $first !== null ? CarbonImmutable::parse((string) $first, 'UTC')->setTimezone(ClosedChats::timezone($workspace))->toDateString() : null;
    }

    /**
     * Para la descarga: primero el total de cada resultado y después una fila por persona y canal.
     *
     * @return list<list<string|int|float>>
     */
    public function rows(Workspace $workspace, string $userId, bool $seesAll, string $from, string $to): array
    {
        $s = $this->handle($workspace, $userId, $seesAll, $from, $to);
        $names = array_column($s['outcomes'], 'name', 'key');
        $sum = fn (callable $of): int => array_sum(array_column(array_filter($s['cells'], $of), 'chats'));
        $out = [[], [(string) __('Cómo terminaron los chats'), (string) __('Chats'), (string) __('Parte (%)')]];
        foreach ([...array_map('strval', array_keys($names)), null] as $key) {
            $n = $sum(fn (array $c): bool => $c['outcome'] === $key);
            $out[] = [$key === null ? (string) __('Sin resultado') : $names[$key], $n, $s['total'] > 0 ? round($n * 100 / $s['total'], 1) : 0];
        }
        if ($s['total'] === 0) {
            return $out;
        }
        $out[] = [];
        $out[] = [(string) __('Quién lo cerró'), (string) __('Canal'), ...array_values($names), (string) __('Sin resultado'), (string) __('Chats')];
        foreach ($s['people'] as $p) {
            foreach ($s['channels'] as $channel) {
                $mine = fn (array $c): bool => $c['by'] === $p['id'] && $c['channel'] === $channel;
                if (($all = $sum($mine)) === 0) {
                    continue;
                }
                $out[] = [(string) match ($p['id']) {
                    'ai' => __('La IA'),
                    'system' => __('Por inactividad'),
                    ChatActor::FLOW => __('Una automatización'),
                    default => $p['name'] ?? __('Alguien que ya no está'),
                }, self::channelName($channel), ...array_map(fn ($key): int => $sum(fn (array $c): bool => $mine($c) && $c['outcome'] === (string) $key), array_keys($names)),
                    $sum(fn (array $c): bool => $mine($c) && $c['outcome'] === null), $all];
            }
        }

        return $out;
    }

    /**
     * En el orden de la lista del negocio; los archivados, solo si algún chat del periodo terminó así.
     *
     * @param  list<array{outcome: string|null, by: string, channel: string, chats: int}>  $cells
     * @return list<array{key: string, name: string, color: string, archived: bool}>
     */
    private function outcomes(Workspace $workspace, array $cells): array
    {
        $found = array_unique(array_filter(array_column($cells, 'outcome')));
        $list = array_values(array_filter(CloseOutcomes::of($workspace)['outcomes'], fn (array $o): bool => ! $o['archived'] || in_array($o['key'], $found, true)));

        return array_map(fn (array $o): array => ['key' => $o['key'], 'name' => $o['name'], 'color' => $o['color'], 'archived' => $o['archived']], $list);
    }

    /**
     * Quién cerró, de más a menos chats; la IA y la inactividad, al final.
     *
     * @param  list<array{outcome: string|null, by: string, channel: string, chats: int}>  $cells
     * @return list<array{id: string, name: string|null}>
     */
    private function people(array $cells): array
    {
        $ids = array_values(array_unique(array_column($this->sorted($cells, 'by'), 'by')));
        $people = array_values(array_diff($ids, ClosedChats::NOT_PEOPLE));
        $names = User::query()->whereIn('id', array_map(fn (string $id): string => (string) PrefixedId::decode(User::ID_PREFIX, $id), $people))->pluck('name', 'id');

        return array_map(fn (string $id): array => ['id' => $id, 'name' => in_array($id, ClosedChats::NOT_PEOPLE, true) ? null : ($names[(string) PrefixedId::decode(User::ID_PREFIX, $id)] ?? null)],
            [...$people, ...array_values(array_intersect(ClosedChats::NOT_PEOPLE, $ids))]);
    }

    /**
     * @param  list<array{outcome: string|null, by: string, channel: string, chats: int}>  $cells
     * @param  'by'|'channel'  $field
     * @return list<array{outcome: string|null, by: string, channel: string, chats: int}>
     */
    private function sorted(array $cells, string $field): array
    {
        $totals = [];
        foreach ($cells as $c) {
            $totals[$c[$field]] = ($totals[$c[$field]] ?? 0) + $c['chats'];
        }
        usort($cells, fn (array $a, array $b): int => [$totals[$b[$field]], $a[$field]] <=> [$totals[$a[$field]], $b[$field]]);

        return $cells;
    }

    private static function channelName(string $channel): string
    {
        return (string) match ($channel) {
            'whatsapp' => 'WhatsApp',
            'messenger' => 'Messenger',
            'instagram' => 'Instagram',
            'web' => __('Chat de la web'),
            'email' => __('Correo'),
            default => $channel,
        };
    }
}
