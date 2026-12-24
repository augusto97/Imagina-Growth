<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Pace;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Queries\CampaignListResults;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * El ritmo que se propone (0.93.0, docs/diseno/reglas-y-ritmo.md §5), con cifras del propio negocio y diciendo cuáles:
 *
 * - **Cuánta gente responde:** las campañas de WhatsApp de los últimos meses, con las mismas cifras de la lista (`CampaignListResults`).
 * - **Cuántos chats atiende el equipo en una hora de las buenas:** en cuántos chats distintos escribieron las personas en cada hora de reloj
 *   del último mes. Se usa el percentil 75: ni la hora récord ni las muertas.
 * - **Cuántas de esas respuestas le tocan a una persona,** si la IA atiende sola: el resto lo resuelve ella.
 *
 * Con eso, las tandas ocupan a lo sumo la mitad de lo que el equipo puede atender: los clientes de siempre también escriben. Sin historia no
 * se inventa nada: parte de 50 cada 10 minutos y lo dice. Por correo o SMS la gente no contesta en los chats: van tandas fijas.
 */
final class PaceProposal
{
    /** Con menos personas que hayan recibido campañas no se sabe cuánta gente responde. */
    private const MIN_SENT = 100;

    /** Con menos horas de atención en el mes no se sabe cuánto rinde el equipo. */
    private const MIN_HOURS = 10;

    private const CAMPAIGN_DAYS = 180;

    private const CAMPAIGNS = 10;

    private const TEAM_DAYS = 30;

    /** La parte de lo que atiende el equipo que puede ocupar una campaña. */
    private const SHARE = 0.5;

    /** Tamaños amables: los que se entienden de un vistazo. */
    public const SIZES = [10, 20, 30, 50, 75, 100, 150, 200, 300, 500, 750, 1000];

    private const REMEMBER_SECONDS = 3600;

    public function __construct(private readonly CampaignListResults $results) {}

    /**
     * El ritmo propuesto y de dónde sale.
     *
     * @return array{pace: Pace, basis: array{campaigns: int, sent: int, replied: int, reply_rate: float|null, per_hour: int|null, hours: int, to_people: float|null, chats_per_hour: float|null}}
     */
    public function handle(Workspace $workspace, Campaign $campaign): array
    {
        if ($campaign->channel !== Channel::WhatsApp->value) {
            // Tandas fijas: nadie responde un correo en los chats, y un SMS casi nunca.
            return ['pace' => new Pace($campaign->channel === Channel::Email->value ? 500 : 200, 10),
                'basis' => ['campaigns' => 0, 'sent' => 0, 'replied' => 0, 'reply_rate' => null, 'per_hour' => null, 'hours' => 0, 'to_people' => null, 'chats_per_hour' => null]];
        }
        /** @var array{campaigns: int, sent: int, replied: int, reply_rate: float|null, per_hour: int|null, hours: int, to_people: float|null} $basis */
        $basis = Cache::remember(RedisKey::for($workspace->id, 'campaigns:pace:basis'), self::REMEMBER_SECONDS,
            fn (): array => $this->replies($workspace) + $this->team($workspace->id));
        [$size, $every] = self::fits($basis['reply_rate'], $basis['per_hour'], $basis['to_people']);
        $pauseAt = $basis['per_hour'] === null ? 30 : max(10, min(100, (int) (round($basis['per_hour'] / 5) * 5)));

        return [
            'pace' => new Pace($size, $every, Pace::LEGAL, null, $pauseAt, Pace::resumeFor($pauseAt)),
            'basis' => $basis + ['chats_per_hour' => $basis['reply_rate'] === null ? null : self::chatsPerHour($size, $every, $basis['reply_rate'], $basis['to_people'])],
        ];
    }

    /** Los chats nuevos por hora que le llegarían al equipo con ese ritmo. */
    public static function chatsPerHour(int $size, int $every, float $replyRate, ?float $toPeople): float
    {
        return round($size * 60 / $every * $replyRate * ($toPeople ?? 1.0), 1);
    }

    /**
     * Cuántas y cada cuánto, para ocupar a lo sumo la mitad de lo que atiende el equipo.
     *
     * @return array{0: int, 1: int}
     */
    private static function fits(?float $rate, ?int $perHour, ?float $toPeople): array
    {
        if ($rate === null || $perHour === null) {
            return [50, 10];
        }
        // Si nadie respondió las anteriores, se cuenta como si respondiera una de cada cien: no se manda a todos por eso.
        $people = $perHour * self::SHARE / (max(0.01, $rate) * ($toPeople ?? 1.0));
        foreach ([10, 30, 60] as $every) {
            $size = self::nice($people * $every / 60);
            if ($size !== null) {
                return [$size, $every];
            }
        }

        return [self::SIZES[0], 60];
    }

    /** El tamaño amable más grande que no se pasa, o null si ni el más pequeño cabe. */
    private static function nice(float $size): ?int
    {
        $best = null;
        foreach (self::SIZES as $option) {
            $best = $option <= $size ? $option : $best;
        }

        return $best;
    }

    /** @return array{campaigns: int, sent: int, replied: int, reply_rate: float|null} */
    private function replies(Workspace $workspace): array
    {
        $now = CarbonImmutable::now();
        // Ayer o antes: quien la recibió hoy todavía puede responder.
        $campaigns = Campaign::query()->where('channel', Channel::WhatsApp->value)->whereNotNull('started_at')
            ->whereBetween('started_at', [$now->subDays(self::CAMPAIGN_DAYS)->utc(), $now->subDay()->utc()])
            ->orderByDesc('started_at')->limit(self::CAMPAIGNS)->get();
        $sent = $replied = $count = 0;
        foreach ($this->results->figures($workspace, $campaigns) as $row) {
            if ($row['delivery']['sent'] < 1) {
                continue;
            }
            $count++;
            $sent += $row['delivery']['sent'];
            $replied += $row['money']['replied'];
        }

        return ['campaigns' => $count, 'sent' => $sent, 'replied' => $replied, 'reply_rate' => $sent < self::MIN_SENT ? null : round($replied / $sent, 4)];
    }

    /** @return array{per_hour: int|null, hours: int, to_people: float|null} */
    private function team(string $workspaceId): array
    {
        $since = CarbonImmutable::now()->subDays(self::TEAM_DAYS)->utc();
        $messages = fn () => DB::table('conversation_events as e')->join('conversations as v', 'v.id', '=', 'e.conversation_id')
            ->where('e.workspace_id', $workspaceId)->where('e.kind', 'message')->where('e.created_at', '>=', $since)
            ->tap(fn ($q) => ContactRelationship::onlyBusiness($q, 'v.contact_id'));
        $byHour = array_map(intval(...), $messages()->whereNotIn('e.actor', ChatActor::NOT_PEOPLE)
            ->selectRaw("DATE_FORMAT(e.created_at, '%Y-%m-%d %H') AS h, COUNT(DISTINCT e.conversation_id) AS n")->groupBy('h')->orderBy('n')->pluck('n')->all());
        $toPeople = null;
        if (WaitingChats::aiAnswers($workspaceId)) {
            $row = $messages()->whereNotIn('e.actor', array_values(array_diff(ChatActor::NOT_PEOPLE, ['ai'])))
                ->selectRaw("COUNT(DISTINCT e.conversation_id) AS total, COUNT(DISTINCT CASE WHEN e.actor <> 'ai' THEN e.conversation_id END) AS people")->first();
            // Aunque la IA lo resuelva casi todo, nunca se cuenta con que nadie del equipo hará falta.
            $toPeople = $row === null || (int) $row->total < 20 ? null : max(0.1, round((int) $row->people / (int) $row->total, 2));
        }

        return [
            'per_hour' => count($byHour) < self::MIN_HOURS ? null : max(1, $byHour[(int) ceil(count($byHour) * 0.75) - 1]),
            'hours' => count($byHour),
            'to_people' => $toPeople,
        ];
    }
}
