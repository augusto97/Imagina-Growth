<?php

declare(strict_types=1);

namespace App\Domain\Flows\Watches;

use App\Domain\Flows\Graph\Durations;
use App\Domain\Inbox\Support\ResponseClock;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Carbon\CarbonImmutable;

/**
 * Lo que dice el disparador «Cuando algo no pasa» de una automatización (0.93.0): qué no pasa, cuánto tiempo, si solo cuenta el que el
 * negocio está abierto y lo propio de cada momento. Se guarda así, ya revisado por `FlowRules`:
 *
 *     {type: 'watch', moment: 'chat_unanswered', for: {value: 30, unit: 'minutes'}, business_hours: true, settings: {channels: [], teams: []}}
 */
final readonly class WatchRule
{
    public const TYPE = 'watch';

    /** @param  array<string, mixed>  $settings */
    private function __construct(public string $moment, public int $seconds, public bool $inHours, public array $settings) {}

    /** @param  array<string, mixed>|null  $trigger */
    public static function of(?array $trigger): ?self
    {
        $moment = $trigger['moment'] ?? null;
        $seconds = Durations::seconds($trigger['for'] ?? null);

        return ($trigger['type'] ?? null) === self::TYPE && is_string($moment) && $seconds !== null
            ? new self($moment, $seconds, ($trigger['business_hours'] ?? false) === true, (array) ($trigger['settings'] ?? [])) : null;
    }

    /**
     * Cómo se llama el comienzo en un recorrido (`context.trigger`): «watch.chat_unanswered». Null si no empieza así.
     *
     * @param  array<string, mixed>|null  $trigger
     */
    public static function name(?array $trigger): ?string
    {
        return ($trigger['type'] ?? null) === self::TYPE && is_string($trigger['moment'] ?? null) ? self::TYPE.'.'.$trigger['moment'] : null;
    }

    /** Lo que empezó a esperar en ese momento o antes ya cumplió su tiempo a esa hora. */
    public function startedBy(Workspace $workspace, CarbonImmutable $at): CarbonImmutable
    {
        if (! $this->inHours) {
            return $at->utc()->subSeconds($this->seconds);
        }
        $hours = AgentAttention::teamHours($workspace, AgentSettings::current($workspace->id));

        return BusinessHours::openMinutesEarlier($workspace, $hours, $at, intdiv($this->seconds, 60))->utc();
    }

    /** Los segundos entre las dos fechas como los cuenta la regla: todos, o los del horario. Sirve para lo que lleva y para lo que falta. */
    public function elapsed(Workspace $workspace, CarbonImmutable $since, CarbonImmutable $at): int
    {
        [$from, $to] = $since->lte($at) ? [$since, $at] : [$at, $since];

        return $this->inHours ? ResponseClock::openTime($workspace, $from, $to, AgentAttention::teamHours($workspace, AgentSettings::current($workspace->id))) : (int) $from->diffInSeconds($to);
    }

    /** Cambia con lo que espera o cuánto: entonces la regla es otra y vuelve a contar desde ese momento (`WatchList::sync`). */
    public function signature(): string
    {
        return sha1((string) json_encode([$this->moment, $this->seconds, $this->inHours, $this->settings]));
    }
}
