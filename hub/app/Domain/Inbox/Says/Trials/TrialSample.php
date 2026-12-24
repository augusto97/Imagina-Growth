<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says\Trials;

use App\Domain\Inbox\Says\Burst;
use App\Domain\Inbox\Says\ReadableChats;
use App\Domain\Inbox\Says\SaidText;
use App\Domain\Inbox\Says\Worth;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionWords;
use App\Domain\Messaging\Models\Message;

/**
 * Con qué mensajes se prueba una idea (0.93.0, «Pruébala con tus chats»): lo que escribieron los clientes en las últimas dos semanas, con los
 * mensajes seguidos juntos como se leen de verdad. Si son muchos, los que más se parecen a la idea y los más recientes: nunca una lectura
 * de miles.
 */
final class TrialSample
{
    public const DAYS = 14;

    /** Mensajes seguidos que se leen en una prueba. */
    public const LIMIT = 240;

    /** De esos, cuántos van por parecerse; el resto, por recientes. */
    private const ALIKE = 160;

    private const MESSAGES = 6000;

    /**
     * Los que pueden decir algo, del más nuevo al más viejo.
     *
     * @return list<array{contact: string, ids: list<string>, text: string}>
     */
    public static function groups(): array
    {
        $rows = Message::query()->whereNotNull('conversation_id')->where('created_at', '>=', now()->subDays(self::DAYS))->orderByDesc('id')->limit(self::MESSAGES)
            ->toBase()->get(['id', 'conversation_id', 'contact_id', 'direction', 'created_at']);
        $chats = ReadableChats::among(array_values(array_unique(array_map(strval(...), $rows->pluck('conversation_id')->all()))));
        // Cada seguidilla: de quién es, sus mensajes y cuándo terminó.
        [$who, $ids, $ends, $open] = [[], [], [], []];
        foreach ($rows->reverse() as $row) {
            $chat = (string) $row->conversation_id;
            if (! isset($chats[$chat])) {
                continue;
            }
            if ($row->direction !== 'in') {
                unset($open[$chat]);

                continue;
            }
            $at = strtotime((string) $row->created_at) ?: 0;
            $run = $open[$chat] ?? null;
            if ($run === null || $at - $ends[$run] > Burst::GAP_MINUTES * 60) {
                $open[$chat] = $run = count($ends);
                $who[$run] = $chats[$chat];
            }
            $ids[$run][] = (string) $row->id;
            $ends[$run] = $at;
        }
        $texts = self::texts(array_merge(...array_values($ids)));
        arsort($ends);
        $out = [];
        foreach (array_keys($ends) as $run) {
            $said = array_values(array_filter($ids[$run], fn (string $id): bool => isset($texts[$id])));
            if ($said !== []) {
                $out[] = ['contact' => $who[$run], 'ids' => $said, 'text' => implode(' ', array_map(fn (string $id): string => $texts[$id], $said))];
            }
        }

        return $out;
    }

    /**
     * Los que se van a leer: primero los que más se parecen a la idea.
     *
     * @param  list<array{contact: string, ids: list<string>, text: string}>  $groups
     * @param  list<string>  $ways  la idea y otras formas de decirla
     * @return list<array{contact: string, ids: list<string>}>
     */
    public static function pick(array $groups, array $ways): array
    {
        $forms = array_values(array_filter(array_map(FrictionWords::stems(...), $ways), fn (array $f): bool => $f !== []));
        $scores = [];
        foreach ($groups as $i => $group) {
            $stems = array_flip(FrictionWords::stems(mb_substr($group['text'], 0, 1500)));
            $scores[$i] = $forms === [] ? 0.0 : max(array_map(fn (array $form): float => count(array_intersect_key(array_flip($form), $stems)) / count($form), $forms));
        }
        $order = array_keys($groups);
        usort($order, fn (int $a, int $b): int => $scores[$b] <=> $scores[$a] ?: $a <=> $b);
        $alike = array_slice(array_values(array_filter($order, fn (int $i): bool => $scores[$i] > 0)), 0, self::ALIKE);
        $recent = array_values(array_diff(array_keys($groups), $alike));
        $chosen = array_slice([...$alike, ...$recent], 0, self::LIMIT);

        return array_map(fn (int $i): array => ['contact' => $groups[$i]['contact'], 'ids' => $groups[$i]['ids']], $chosen);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> lo que dice cada uno, si dice algo
     */
    public static function texts(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (Message::query()->whereIn('id', $chunk)->get(['id', 'workspace_id', 'direction', 'payload']) as $message) {
                $text = SaidText::of($message);
                if (Worth::says($text)) {
                    $out[$message->id] = $text;
                }
            }
        }

        return $out;
    }
}
