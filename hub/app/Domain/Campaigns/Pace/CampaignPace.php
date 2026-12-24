<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Pace;

use App\Domain\Campaigns\Actions\HoldCampaign;
use App\Domain\Campaigns\Actions\ReviewCampaign;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Consent\Policy\LegalWindow;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\NumberStyle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * La compuerta de las tandas (0.93.0, docs/diseno/reglas-y-ritmo.md §5): cuántas personas más pueden recibir la campaña en este momento. La
 * pregunta `CampaignSender::sendDue` en cada vuelta, antes de tomar a nadie. Una campaña sin ritmo nunca pasa por aquí.
 *
 * - **Una tanda no se pasa aunque un trabajo se corte o haya dos a la vez:** lo que ya salió de ella no se anota aparte, se cuentan los
 *   mensajes de la campaña desde que se abrió, y abrir la siguiente se decide con la fila de la campaña bloqueada.
 * - **Esperar a que el equipo alcance no es una pausa** (`paused`): la campaña sigue enviándose y solo no toma a nadie más. Por eso no se
 *   confunde con la de una persona ni con la del canal (`HoldCampaign`), y resolver una no salta la otra.
 * - Los chats que esperan son los de siempre (`WaitingChats`). Se detiene con más de `pause_at` y sigue con `resume_at` o menos.
 * - Antes de abrir otra tanda se mira cómo cayó lo que ya salió (`FirstBatch`).
 *
 * `campaigns.pace_state`: `batch {n, at}` la tanda abierta; `waiting {since, chats}` mientras espera por los chats; `ignore {at, by}` si
 * alguien dijo «Seguir ya»; `trial {accepted_at, by}` si alguien dijo que siga después de un aviso; `pauses {count, last {from, to, chats}}`;
 * `told {chats}` cuándo se avisó por última vez.
 */
final class CampaignPace
{
    /** Como mucho un aviso por los chats en este rato: se detiene y sigue sola varias veces al día, y no hay que hacer nada. */
    private const QUIET_HOURS = 20;

    /** Con más países y zonas distintas que estos no se ordena por la hora de cierre. */
    private const MAX_PLACES = 60;

    public function __construct(private readonly HoldCampaign $hold, private readonly RecordAuditLog $audit) {}

    /** Los chats que esperan a una persona ahora mismo: la cifra del menú y de «Ahora». */
    public static function chatsWaiting(string $workspaceId): int
    {
        return WaitingChats::waiting(DB::table('conversations')->where('conversations.workspace_id', $workspaceId), WaitingChats::inboxCutoff($workspaceId), WaitingChats::asking([$workspaceId]))->count();
    }

    /** Cuántas personas más pueden salir ahora: lo que le falta a la tanda abierta o, si ya toca, una nueva. 0 = hay que esperar. */
    public function room(Workspace $workspace, Campaign $campaign, CarbonImmutable $now): int
    {
        $pace = Pace::of($campaign);
        if ($pace === null) {
            return PHP_INT_MAX;
        }
        if (! $pace->isOpen($workspace, $now)) {
            return 0;
        }
        $chats = $pace->watchesChats() ? self::chatsWaiting($workspace->id) : 0;
        $problem = null;
        $stopped = false;
        $room = DB::transaction(function () use ($campaign, $chats, $now, &$problem, &$stopped): int {
            $row = Campaign::query()->lockForUpdate()->find($campaign->id);
            $pace = $row === null ? null : Pace::of($row);
            if ($row === null || $row->status !== Campaign::SENDING) {
                return 0; // la detuvieron en este instante
            }
            if ($pace === null) {
                return PHP_INT_MAX; // le quitaron el ritmo: sale lo que falta
            }
            $state = $row->pace_state ?? [];
            $was = isset($state['waiting']);
            if (self::waits($pace, $state, $chats, $now)) {
                $stopped = ! $was;
                self::save($row, $state);

                return 0;
            }
            $openedAt = isset($state['batch']['at']) ? CarbonImmutable::parse((string) $state['batch']['at'])->utc() : null;
            $out = $openedAt === null ? 0 : self::sentSince($row->id, $openedAt);
            if ($openedAt !== null && $out > 0 && $pace->nextAfter($openedAt)->greaterThan($now)) {
                self::save($row, $state);

                return max(0, $pace->size - $out);
            }
            if (! self::someoneIsDue($row->id, $now)) {
                self::save($row, $state);

                return 0;
            }
            if ($openedAt !== null && $out === 0) {
                // A nadie de esta tanda se le pudo escribir todavía (en su país ya no era hora): la tanda empieza con el primero que sale.
                $state['batch']['at'] = $now->startOfSecond()->toIso8601String();
                self::save($row, $state);

                return $pace->size;
            }
            if ($openedAt !== null && ! isset($state['trial']['accepted_at']) && ($problem = FirstBatch::problem($row)) !== null) {
                self::save($row, $state);

                return 0;
            }
            $state['batch'] = ['n' => (int) ($state['batch']['n'] ?? 0) + 1, 'at' => $now->startOfSecond()->toIso8601String()];
            self::save($row, $state);

            return $pace->size;
        });
        $campaign->refresh();
        if ($problem !== null) {
            $this->hold->pause($workspace, $campaign, ['reason' => FirstBatch::REASON, 'account_id' => null, 'message' => $problem['message'], 'manual' => true],
                __('Tu campaña se detuvo para que la revises'), __('«:name»: :why Los demás no la han recibido: decide si sigue.', ['name' => $campaign->name, 'why' => $problem['message']]));
        } elseif ($stopped) {
            $this->tellAboutChats($workspace, $campaign, $chats, $now);
        }

        return $room;
    }

    /**
     * ¿Tiene que esperar a que el equipo alcance? Con distancia entre los dos números, para que no prenda y apague cada minuto. Deja en
     * `$state` desde cuándo espera y, cuando sigue, cuánto esperó.
     *
     * @param  array<string, mixed>  $state
     */
    private static function waits(Pace $pace, array &$state, int $chats, CarbonImmutable $now): bool
    {
        $waiting = is_array($state['waiting'] ?? null) ? $state['waiting'] : null;
        if ($pace->watchesChats() && ! isset($state['ignore']) && ($waiting !== null ? $chats > (int) $pace->resumeAt : $chats > (int) $pace->pauseAt)) {
            $state['waiting'] = ['since' => $waiting['since'] ?? $now->toIso8601String(), 'chats' => $chats];

            return true;
        }
        if ($waiting !== null) {
            unset($state['waiting']);
            $state['pauses'] = ['count' => (int) ($state['pauses']['count'] ?? 0) + 1,
                'last' => ['from' => (string) $waiting['since'], 'to' => $now->toIso8601String(), 'chats' => (int) $waiting['chats']]];
        }

        return false;
    }

    /** Los que ya salieron de la tanda abierta: los mensajes de la campaña desde que se abrió. */
    public static function sentSince(string $campaignId, CarbonImmutable $openedAt): int
    {
        return Message::query()->where('campaign_id', $campaignId)->where('created_at', '>=', $openedAt->startOfSecond())->count();
    }

    /**
     * Con gente de varios países, primero a quienes se les acaba antes la hora permitida de hoy: así nadie queda para mañana por esperar su
     * turno detrás de quien todavía tiene toda la tarde. Con un solo país no cambia nada.
     *
     * @param  Builder<CampaignRecipient>  $due
     * @return Builder<CampaignRecipient>
     */
    public static function firstToClose(Builder $due, Workspace $workspace, CarbonImmutable $now): Builder
    {
        $places = DB::table('contacts as c')->whereIn('c.id', (clone $due)->select('contact_id'))->distinct()->limit(self::MAX_PLACES + 1)->get(['c.country', 'c.timezone']);
        $closes = [];
        foreach ($places as $i => $place) {
            $closes[$i] = LegalWindow::closing((string) ($place->country ?: ($workspace->country ?: 'CO')), $now, $place->timezone !== null ? (string) $place->timezone : null)?->getTimestamp() ?? PHP_INT_MAX;
        }
        if (count(array_unique($closes)) < 2 || count($closes) > self::MAX_PLACES) {
            return $due;
        }
        $order = array_values(array_unique($closes));
        sort($order);
        $cases = '';
        $values = [];
        foreach ($places as $i => $place) {
            $cases .= ' WHEN c.country <=> ? AND c.timezone <=> ? THEN ?';
            array_push($values, $place->country, $place->timezone, (int) array_search($closes[$i], $order, true));
        }

        return $due->orderByRaw("(SELECT CASE{$cases} ELSE 99 END FROM contacts c WHERE c.id = campaign_recipients.contact_id)", $values);
    }

    private static function someoneIsDue(string $campaignId, CarbonImmutable $now): bool
    {
        return CampaignRecipient::query()->where('campaign_id', $campaignId)->whereIn('status', [CampaignRecipient::PENDING, CampaignRecipient::DEFERRED])
            ->where('scheduled_for', '<=', $now)->exists();
    }

    /** @param array<string, mixed> $state */
    private static function save(Campaign $campaign, array $state): void
    {
        if ($state !== ($campaign->pace_state ?? [])) {
            // Sin tocar `updated_at`: la lista se ordena por lo último que hizo una persona, no por cada tanda.
            Campaign::query()->whereKey($campaign->id)->toBase()->update(['pace_state' => $state === [] ? null : json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        }
    }

    /**
     * Cambia el ritmo de una que ya sale o está en pausa (o se lo quita, y sale todo lo que falta): vale desde la tanda que está abierta. Lo
     * que ya salió no cambia y nadie repite.
     */
    public function change(Workspace $workspace, Campaign $campaign, ?Pace $pace): void
    {
        $before = Pace::of($campaign)?->toArray();
        DB::transaction(function () use ($campaign, $pace): void {
            $row = Campaign::query()->lockForUpdate()->findOrFail($campaign->id);
            $state = $row->pace_state ?? [];
            if ($pace === null || ! $pace->watchesChats()) {
                unset($state['waiting'], $state['ignore']);
            }
            // Un solo tope: el del ritmo ya cuenta lo que el número deja salir por día (`DailyRoom`).
            $row->forceFill(['pace' => $pace?->toArray(), 'pace_state' => $state === [] ? null : $state] + ($pace !== null ? ['daily_cap' => null] : []))->save();
        });
        $campaign->refresh();
        // Con otro ritmo alcanzan más o menos personas: las cifras de la campaña dicen lo mismo que la cuenta nueva.
        if ($campaign->send_until !== null && is_array($campaign->compliance_check['waves'] ?? null)) {
            $leftOut = $pace === null ? 0 : (app(PaceForecast::class)->handle($workspace, $campaign, $pace)['left_out'] ?? 0);
            $campaign->forceFill(['compliance_check' => ReviewCampaign::leaveOut($campaign->compliance_check, $leftOut)])->saveQuietly();
        }
        $this->audit->handle('campaign.pace_changed', $campaign, ['before' => $before, 'after' => $pace?->toArray()], $workspace->id);
    }

    /** «Seguir ya»: sigue aunque haya chats esperando, hasta que alguien diga otra cosa. Con `$ignore` en false vuelve a cuidarlos. */
    public function ignoreChats(Workspace $workspace, Campaign $campaign, bool $ignore, ?string $userId): void
    {
        DB::transaction(function () use ($campaign, $ignore, $userId): void {
            $row = Campaign::query()->lockForUpdate()->findOrFail($campaign->id);
            $state = $row->pace_state ?? [];
            if ($ignore) {
                $state['ignore'] = ['at' => CarbonImmutable::now()->toIso8601String(), 'by' => $userId];
            } else {
                unset($state['ignore']);
            }
            self::save($row, $state);
        });
        $campaign->refresh();
        $this->audit->handle($ignore ? 'campaign.pace_ignored_chats' : 'campaign.pace_watched_chats', $campaign, [], $workspace->id);
    }

    /** Alguien vio cómo salieron las primeras tandas y dijo que siga: no se le vuelve a preguntar. */
    public static function accept(Campaign $campaign, ?string $userId): void
    {
        self::save($campaign, ['trial' => ['accepted_at' => CarbonImmutable::now()->toIso8601String(), 'by' => $userId]] + ($campaign->pace_state ?? []));
        $campaign->refresh();
    }

    /** Se acabó el tiempo y no alcanzaron a salir todos: se dice una sola vez a cuántas personas les faltó. */
    public static function tellLeftOut(Campaign $campaign, int $leftOut): void
    {
        $workspace = Workspace::query()->find($campaign->workspace_id);
        if ($workspace !== null) {
            self::notify($workspace, $campaign, 'campaign.pace_late', __('Se acabó el tiempo de tu campaña'),
                trans_choice('{1} «:name» llegó a su hora límite y a 1 persona no le alcanzó a salir.|[2,*] «:name» llegó a su hora límite y a :n personas no les alcanzó a salir.', $leftOut,
                    ['name' => $campaign->name, 'n' => NumberStyle::format($leftOut)]), $campaign->id);
        }
    }

    private function tellAboutChats(Workspace $workspace, Campaign $campaign, int $chats, CarbonImmutable $now): void
    {
        $told = $campaign->pace_state['told']['chats'] ?? null;
        if (is_string($told) && CarbonImmutable::parse($told)->greaterThan($now->subHours(self::QUIET_HOURS))) {
            return;
        }
        self::save($campaign, ['told' => ['chats' => $now->toIso8601String()]] + ($campaign->pace_state ?? []));
        $campaign->refresh();
        self::notify($workspace, $campaign, 'campaign.pace_waiting', __('Tu campaña espera a que respondan los chats'),
            __('«:name» se detuvo: :n chats esperan respuesta. Sigue sola cuando queden :resume.', ['name' => $campaign->name, 'n' => NumberStyle::format($chats), 'resume' => NumberStyle::format((float) Pace::of($campaign)?->resumeAt)]),
            $campaign->id.':'.$now->format('YmdHi'));
    }

    /** A quien creó la campaña y a los administradores, como los demás avisos de una campaña (`HoldCampaign`). */
    private static function notify(Workspace $workspace, Campaign $campaign, string $kind, string $title, string $body, string $dedupe): void
    {
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: $kind, group: 'connections', title: $title, body: mb_substr($body, 0, 300), path: 'campanas/'.$campaign->publicId(), dedupe: $kind.':'.$dedupe,
            subjectType: 'campaign', subjectId: $campaign->id, userIds: $campaign->created_by !== null ? [(string) $campaign->created_by] : [],
        ));
    }
}
