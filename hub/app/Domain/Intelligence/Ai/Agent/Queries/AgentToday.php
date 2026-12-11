<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Queries;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * «Lo de hoy» arriba del estudio del agente (0.32.0, C5), desde el comienzo del día en la zona horaria del negocio:
 *
 * - `attending`: los chats que atendió la IA hoy, con la regla del Inicio (`AgentPerformance::conversations`).
 * - `waiting`: los que la IA pasó a una persona o esperan su aprobación y esta persona ve en la bandeja; es el número
 *   de la vista «Por atender» y del menú (`InboxQuery::badge`, que cuenta con `WaitingChats::needsPerson`), así la
 *   cifra nunca dice más chats de los que se ven al abrirla.
 * - `sold`: lo que vendió la IA hoy (`MoneyGenerated::aiSales`, la misma cifra del Inicio y de la bandeja).
 * - `first_time`: el agente nunca se ha prendido (apagado y sin un solo turno real) o no sabe nada del negocio (ni
 *   ficha ni biblioteca). Mientras sea así, el estudio muestra qué hace el agente en lugar de las cifras.
 */
final class AgentToday
{
    public function __construct(
        private readonly AgentPerformance $performance,
        private readonly MoneyGenerated $money,
        private readonly InboxQuery $inbox,
    ) {}

    /**
     * @return array{since: string, attending: int, waiting: int, sold: array{revenue: string, orders: int, currency: string}, first_time: bool}
     */
    public function handle(Workspace $workspace, string $userId, bool $seesAll): array
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $now = CarbonImmutable::now($tz);
        $today = $now->startOfDay();
        $sales = $this->money->aiSales($workspace, $today, $now->addSecond());

        return [
            'since' => $today->toIso8601String(),
            'attending' => count($this->performance->conversations($today)['attended']),
            'waiting' => $this->inbox->badge($userId, $seesAll)['needs_person'],
            'sold' => ['revenue' => $sales['revenue'], 'orders' => $sales['orders'], 'currency' => (string) ($workspace->currency ?: 'COP')],
            'first_time' => self::firstTime($workspace->id),
        ];
    }

    /** El agente nunca se ha prendido o no tiene conocimiento: ni ficha del negocio ni nada en la biblioteca. */
    public static function firstTime(string $workspaceId): bool
    {
        $settings = AgentSettings::current($workspaceId);
        $everOn = ($settings->enabled && $settings->default_mode !== 'off') || AgentTurn::query()->where('is_test', false)->exists();
        $knows = $settings->profileTexts() !== [] || KnowledgeSource::query()->exists();

        return ! $everOn || ! $knows;
    }
}
