<?php

declare(strict_types=1);

namespace App\Domain\Billing\Consumption\Savings\Tips;

use App\Domain\Billing\Consumption\Savings\SavingsPeriod;
use App\Domain\Billing\Consumption\Savings\SavingTip;
use App\Domain\Billing\Consumption\Savings\Tally;
use App\Domain\Inbox\Quality\ScorePeople;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;

/**
 * Las respuestas seguidas del mismo autor que cabían en un solo mensaje (0.94.0): Meta cobra cada una. Seguidas es a menos de dos minutos, sin
 * que la persona escribiera en medio, y solo de texto: una foto o un enlace de pago van aparte porque tienen que ir aparte.
 *
 * Los primeros 1.000 mensajes del chat de cada número son gratis cada mes, así que de más cuentan, por número y mes, solo hasta los que Meta de
 * verdad cobró: con dos respuestas de más y una sola cobrada, el ahorro es una.
 */
final class SplitReplies implements SavingTip
{
    /** Más lejos que esto ya es otra cosa que se acordó de decir. */
    private const SECONDS = 120;

    /** Lo que cabe en un mensaje de texto de WhatsApp. */
    private const FITS = 4096;

    /** Pares que se leen, del más nuevo al más viejo: el texto va cifrado y se abre uno por uno. Con más, el resto se calcula en proporción. */
    private const READ = 3000;

    /** El mes en que Meta lo cobró y el número. */
    private const BY = "CONCAT(DATE_FORMAT(m.created_at, '%Y-%m'), '|', m.channel_account_id)";

    public function find(SavingsPeriod $period): ?array
    {
        $paid = [];
        foreach ($period->totals($period->billed()->where(fn ($q) => $q->where('m.kind', 'service')->orWhere('m.as_chat', true)), self::BY) as $row) {
            $paid[$row['key']][] = $row;
        }
        if ($paid === []) {
            return null; // todo cabe en los gratis: contestar en varios no cuesta nada
        }
        [$extra, $authors] = $this->extra($period, array_keys($paid));
        $tally = new Tally($period->rates);
        foreach ($paid as $key => $rows) {
            $charged = array_sum(array_column($rows, 'messages'));
            $n = min($extra[$key] ?? 0, $charged);
            foreach ($rows as $row) {
                $part = $n * $row['messages'] / $charged; // de cada país, en proporción
                $tally->add(['country' => $row['country'], 'messages' => (int) round($part), 'usd' => $row['usd'] * $part / $row['messages'],
                    'local' => $row['local'] === null ? null : $row['local'] * $part / $row['messages']], 'service', null);
            }
        }
        $agent = $authors['ai'] ?? 0;
        unset($authors['ai']);
        arsort($authors);

        return $tally->found([
            'agent' => (int) round($tally->messages * $agent / max(1, $agent + array_sum($authors))), // los del agente con IA; el resto, de las personas
            'people' => array_map('strval', array_keys($authors)),
        ]);
    }

    /**
     * Cuántas sobran por mes y número, y cuántas de cada autor.
     *
     * @param  list<string>  $keys  `AAAA-MM|número` donde Meta cobró alguna
     * @return array{0: array<string, int>, 1: array<string, int>}
     */
    private function extra(SavingsPeriod $period, array $keys): array
    {
        $pairs = $this->pairs($period, array_values(array_unique(array_map(fn (string $k): string => explode('|', $k)[1], $keys))));
        $total = count($pairs);
        $pairs = array_slice($pairs, 0, self::READ);
        $scale = $pairs === [] ? 1 : $total / count($pairs);
        $ids = array_values(array_unique(array_merge(array_column($pairs, 'id'), array_column($pairs, 'prev'))));
        $who = $text = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $who += ScorePeople::authors($period->workspace->id, $chunk);
            foreach (Message::query()->withoutGlobalScopes()->where('workspace_id', $period->workspace->id)->whereIn('id', $chunk)->get(['id', 'payload']) as $message) {
                $text[$message->id] = self::plain((array) $message->payload);
            }
        }
        $extra = $authors = $length = [];
        foreach (array_reverse($pairs) as $pair) {
            [$id, $prev] = [$pair->id, $pair->prev];
            $author = $who[$id] ?? '';
            if (! isset($text[$id], $text[$prev]) || $author !== ($who[$prev] ?? null) || ($author !== 'ai' && ! PrefixedId::isUlid($author))) {
                continue;
            }
            $long = ($length[$prev] ?? mb_strlen($text[$prev])) + 1 + mb_strlen($text[$id]);
            if ($long > self::FITS || ! in_array($pair->billed, $keys, true)) {
                continue;
            }
            $length[$id] = $long;
            $extra[$pair->billed] = ($extra[$pair->billed] ?? 0) + 1;
            $authors[$author] = ($authors[$author] ?? 0) + 1;
        }

        return [array_map(fn (int $n): int => (int) floor($n * $scale), $extra), $authors];
    }

    /**
     * Cada respuesta que salió pegada a la anterior del mismo chat, de la más nueva a la más vieja.
     *
     * @param  list<string>  $accounts
     * @return list<\stdClass> `id`, `prev` y `billed` (`AAAA-MM|número`)
     */
    private function pairs(SavingsPeriod $period, array $accounts): array
    {
        $chats = DB::table('messages as m')->where('m.workspace_id', $period->workspace->id)->where('m.channel', 'whatsapp')->whereIn('m.channel_account_id', $accounts)
            ->whereNotNull('m.conversation_id')->where('m.created_at', '>=', $period->since->utc())->where('m.created_at', '<', $period->now->utc())
            ->selectRaw(self::BY." AS billed, m.id, m.created_at, m.direction, m.source_type, m.delivered_at IS NOT NULL OR m.status IN ('delivered', 'read') AS arrived");
        foreach (['id' => 'prev', 'created_at' => 'prev_at', 'direction' => 'prev_direction', 'source_type' => 'prev_source'] as $column => $as) {
            $chats->selectRaw("LAG(m.{$column}) OVER (PARTITION BY m.conversation_id ORDER BY m.created_at, m.id) AS {$as}");
        }

        return array_values(DB::query()->fromSub($chats, 't')
            ->where('t.direction', 'out')->where('t.prev_direction', 'out')->where('t.source_type', 'inbox')->where('t.prev_source', 'inbox')->where('t.arrived', 1)
            ->whereRaw('t.created_at <= t.prev_at + INTERVAL '.self::SECONDS.' SECOND')
            ->orderByDesc('t.id')->get(['t.id', 't.prev', 't.billed'])->all());
    }

    /**
     * El texto de un mensaje que solo lleva texto, o null.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function plain(array $payload): ?string
    {
        $text = trim((string) ($payload['text'] ?? ''));
        $more = array_filter(array_intersect_key($payload, array_flip(['media', 'upload', 'interactive', 'options', 'location', 'wa', 'sell', 'reply_to'])));

        return $text === '' || $more !== [] ? null : $text;
    }
}
