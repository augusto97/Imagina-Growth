<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\Flows\Watches\WatchRule;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Collection;

/**
 * Lo que una automatización tenía elegido y ya no existe (0.93.0): el equipo que miraba o al que le pasa el chat, el servicio, la etapa del
 * embudo, el canal o el resultado con el que cierra. Sin esto seguía «Activa»: si miraba un solo equipo y lo borraron, no volvía a entrar nadie, y
 * nadie se enteraba. Nunca pasa a mirarlo todo: eso le escribiría a gente que nadie eligió.
 *
 * Con todo bien son una o dos consultas para toda la lista: solo se pregunta por lo que alguna eligió.
 */
final class FlowGone
{
    public const KIND = 'gone';

    /**
     * Lo primero que hay que arreglar en cada una. `all`: por eso no hace nada (ya no entra nadie, o su único paso no puede actuar).
     *
     * @param  Collection<int, Flow>  $flows  las activas
     * @param  array<string, array<string, mixed>|null>  $graphs  la versión que está enviando cada una
     * @return array<string, array{kind: string, waiting: bool, message: string, path: string, blocked: int, all: bool}>
     */
    public static function of(Workspace $workspace, Collection $flows, array $graphs): array
    {
        $exists = [];
        $out = [];
        foreach ($flows as $flow) {
            $start = self::start($workspace, (array) $flow->trigger, $exists);
            if ($start !== null) {
                $graph = $graphs[(string) $flow->id] ?? null;
                $node = array_values(array_filter((array) ($graph['nodes'] ?? []), fn ($n): bool => is_array($n) && ($n['type'] ?? null) === NodeTypes::TRIGGER))[0]['id'] ?? null;
                $out[(string) $flow->id] = ['kind' => self::KIND, 'waiting' => false, 'message' => $start['message'].($start['all'] ? ' '.__('Hasta que elijas otro, no entra nadie.') : ''),
                    'path' => self::path($flow, is_string($node) ? $node : null), 'blocked' => 0, 'all' => $start['all']];
            }
        }

        return $out + self::steps($workspace, $flows, $graphs);
    }

    /**
     * Lo que ya no existe en un comienzo que todavía no se ha publicado: no se puede encender así (`GraphValidator`).
     *
     * @param  array<string, mixed>  $trigger
     */
    public static function problem(Workspace $workspace, array $trigger): ?string
    {
        $exists = [];

        return self::start($workspace, $trigger, $exists)['message'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $trigger
     * @param  array<string, array<string, list<string>>>  $exists  lo que hay hoy en cada momento, para no preguntarlo dos veces
     * @return array{message: string, all: bool}|null
     */
    private static function start(Workspace $workspace, array $trigger, array &$exists): ?array
    {
        $rule = WatchRule::of($trigger);
        $chosen = array_filter($rule->settings ?? [], fn ($value): bool => is_array($value) && $value !== []);
        $moment = $rule !== null && $chosen !== [] ? app(WatchedMoments::class)->get($rule->moment) : null;
        if ($rule === null || $moment === null) {
            return null;
        }
        $exists[$rule->moment] ??= array_map(fn (array $options): array => array_column($options, 'value'), $moment->choices($workspace));
        $gone = $all = false;
        foreach ($chosen as $field => $values) {
            $left = array_intersect((array) $values, $exists[$rule->moment][$field] ?? (array) $values);
            $gone = $gone || count($left) < count((array) $values);
            $all = $all || $left === [];
        }
        if (! $gone) {
            return null;
        }
        $errors = [];
        $moment->settings($workspace, $rule->settings, $errors);
        $message = reset($errors);

        return ['message' => is_string($message) ? $message : (string) __('Algo de lo que elegiste en «Cuándo empieza» ya no existe.'), 'all' => $all];
    }

    /**
     * Los pasos que le pasan el chat a un equipo o a una persona que ya no está, o que lo cierran con un resultado que ya no se usa.
     *
     * @param  Collection<int, Flow>  $flows
     * @param  array<string, array<string, mixed>|null>  $graphs
     * @return array<string, array{kind: string, waiting: bool, message: string, path: string, blocked: int, all: bool}>
     */
    private static function steps(Workspace $workspace, Collection $flows, array $graphs): array
    {
        $uses = [];
        foreach ($graphs as $flowId => $graph) {
            foreach ((array) ($graph['nodes'] ?? []) as $node) {
                $c = is_array($node) ? (array) ($node['config'] ?? []) : [];
                $what = match (is_array($node) ? $node['type'] ?? null : null) {
                    NodeTypes::ASSIGN_AGENT => match ($c['mode'] ?? 'auto') {
                        'team' => ['team', $c['team_id'] ?? null], 'user' => ['user', $c['user_id'] ?? null], default => null,
                    },
                    NodeTypes::CHAT_CLOSE => ['outcome', $c['outcome'] ?? null],
                    default => null,
                };
                if ($what !== null && is_string($what[1]) && $what[1] !== '') {
                    $uses[] = ['flow' => (string) $flowId, 'node' => (string) ($node['id'] ?? ''), 'kind' => $what[0], 'value' => $what[1]];
                }
            }
        }
        if ($uses === []) {
            return [];
        }
        $kinds = array_flip(array_column($uses, 'kind'));
        $public = fn (string $prefix, Collection $ids): array => array_values($ids->map(fn ($id): string => PrefixedId::encode($prefix, (string) $id))->all());
        $exists = [
            'team' => isset($kinds['team']) ? $public(InboxTeam::ID_PREFIX, InboxTeam::query()->pluck('id')) : [],
            'user' => isset($kinds['user']) ? $public(User::ID_PREFIX, $workspace->users()->pluck('users.id')) : [],
            'outcome' => isset($kinds['outcome']) ? array_column(CloseOutcomes::options($workspace)['outcomes'], 'key') : [],
        ];
        $byId = $flows->keyBy('id');
        $out = [];
        foreach ($uses as $use) {
            $flow = $byId->get($use['flow']);
            if ($flow === null || isset($out[$use['flow']]) || in_array($use['value'], $exists[$use['kind']], true)) {
                continue;
            }
            $out[$use['flow']] = ['kind' => self::KIND, 'waiting' => false, 'message' => match ($use['kind']) {
                'team' => __('El equipo al que le pasa el chat ya no existe: elige otro.'),
                'user' => __('La persona a la que le pasa el chat ya no está en tu equipo: elige otra.'),
                default => __('Cierra el chat con un resultado que ya no usas: elige otro.'),
            }, 'path' => self::path($flow, $use['node']), 'blocked' => 0, 'all' => self::actions($graphs[$use['flow']] ?? null) <= 1];
        }

        return $out;
    }

    /** @param  array<string, mixed>|null  $graph */
    private static function actions(?array $graph): int
    {
        return count(array_filter((array) ($graph['nodes'] ?? []), fn ($node): bool => is_array($node) && (NodeTypes::TYPES[(string) ($node['type'] ?? '')]['category'] ?? null) === 'action'));
    }

    private static function path(Flow $flow, ?string $node): string
    {
        return 'flujos/'.$flow->publicId().($node !== null && $node !== '' ? '?paso='.$node : '');
    }
}
