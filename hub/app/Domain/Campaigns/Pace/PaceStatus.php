<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Pace;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * En qué va una campaña por tandas y por qué (0.93.0, docs/diseno/reglas-y-ritmo.md §5): lo que muestra la página de la campaña y la lista.
 *
 * `state`: `not_started`; `sending`, sale una tanda; `between`, espera la siguiente; `chats`, el equipo tiene muchos sin responder; `hours`,
 * no es el horario elegido; `legal`, no es hora permitida; `limit` o `warmup`, el tope del número o del dominio nuevo; `ab`, espera la versión
 * ganadora; `plain`, solo faltan los que esperan a que Meta apruebe el mensaje sin cupón; `paused`, la detuvo una persona u otra cosa (lo dice
 * `hold`), y `done`.
 *
 * Los chats que esperan se dicen aunque la campaña esté detenida por otra cosa: arreglar una no salta la otra.
 *
 * @phpstan-import-type Forecast from PaceForecast
 *
 * @phpstan-type Status array{state: string, next_at: string|null, chats: int|null, waiting: array{since: string, chats: int}|null, ignoring: bool,
 *     batch: array{n: int, sent: int, at: string}|null, pauses: array{count: int, last: array{from: string, to: string, chats: int}|null}, left_out: int, forecast: Forecast|null}
 */
final class PaceStatus
{
    /** Menos de esto no es una espera: la tanda sale en la vuelta que sigue. */
    private const SOON_SECONDS = 90;

    public function __construct(private readonly PaceForecast $forecast) {}

    /** @return Status|null null si la campaña no lleva ritmo */
    public function handle(Workspace $workspace, Campaign $campaign, ?CarbonImmutable $now = null): ?array
    {
        $pace = Pace::of($campaign);
        if ($pace === null) {
            return null;
        }
        $now = ($now ?? CarbonImmutable::now())->utc();
        $state = $campaign->pace_state ?? [];
        $done = in_array($campaign->status, [Campaign::SENT, Campaign::CANCELLED], true);
        $forecast = $done ? null : $this->forecast->handle($workspace, $campaign, $pace, $now);
        $running = $campaign->started_at !== null && ! $done;
        $waiting = $running && is_array($state['waiting'] ?? null) ? ['since' => (string) $state['waiting']['since'], 'chats' => (int) $state['waiting']['chats']] : null;
        $openedAt = isset($state['batch']['at']) ? CarbonImmutable::parse((string) $state['batch']['at'])->utc() : null;
        $starts = $forecast['starts_at'] ?? null;
        $holds = $starts !== null && CarbonImmutable::parse($starts)->greaterThan($now->addSeconds(self::SOON_SECONDS)) ? $forecast['waits_for'] ?? null : null;

        return [
            'state' => match (true) {
                $done => 'done',
                $campaign->status === Campaign::PAUSED => 'paused',
                $campaign->started_at === null => 'not_started',
                isset($campaign->coupon_need['wait']) && ($forecast['people'] ?? 0) === 0 => 'plain',
                // Fuera del horario que se eligió no se miran los chats: eso es lo que la tiene quieta.
                $holds === 'hours' || $holds === 'legal' => $holds,
                $waiting !== null && ! isset($state['ignore']) => 'chats',
                default => $holds ?? 'sending',
            },
            'next_at' => $holds !== null ? $starts : null,
            'chats' => $pace->watchesChats() && ! $done ? CampaignPace::chatsWaiting($workspace->id) : null,
            'waiting' => $waiting,
            'ignoring' => isset($state['ignore']) && ! $done,
            'batch' => $openedAt === null || ! $running ? null : ['n' => (int) ($state['batch']['n'] ?? 1), 'sent' => CampaignPace::sentSince($campaign->id, $openedAt), 'at' => $openedAt->toIso8601String()],
            'pauses' => ['count' => (int) ($state['pauses']['count'] ?? 0), 'last' => $state['pauses']['last'] ?? null],
            'left_out' => $done ? self::leftOut($campaign) : (int) ($forecast['left_out'] ?? 0),
            'forecast' => $forecast,
        ];
    }

    /** A cuántas personas no les alcanzó el tiempo en una que ya terminó. */
    private static function leftOut(Campaign $campaign): int
    {
        return CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', CampaignRecipient::SKIPPED)->where('reason', PolicyDecision::TOO_LATE)->count();
    }
}
