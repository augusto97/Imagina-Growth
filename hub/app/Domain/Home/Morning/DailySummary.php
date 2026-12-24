<?php

declare(strict_types=1);

namespace App\Domain\Home\Morning;

use App\Domain\Home\Brief\BriefContext;
use App\Domain\Notices\Models\NoticePreference;
use App\Domain\Notices\Support\NoticePreferences;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Holidays\Holidays;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * El resumen de cada mañana (0.15.0; desde la 0.89.0, con los puntos de «Para hoy»: docs/diseno/se-mantiene-solo.md §2.2): a cada dueño o
 * administrador que lo tenga prendido en «Mis avisos» (`daily_summary`), a la hora que eligió en la zona del negocio y por donde lo pidió.
 * Qué dice lo decide `MorningNotices`; cómo sale, `MorningNoticeSender`. Es un aviso interno: solo hechos calculados y sin datos de clientes.
 *
 * - **Nunca más de uno al día** por persona y negocio: antes de armarlo se aparta el día (`home_brief_notices`), así que dos trabajadores a
 *   la vez, una vuelta de más o un cambio de hora no mandan dos.
 * - **Se decide una vez, a su hora:** si no hay nada que decir, ese día no llega nada. Lo que pase después espera a la mañana siguiente.
 * - **Solo cuenta el que salió:** si no pudo, se intenta a la hora siguiente hasta el mediodía; después ya no son «buenos días».
 * - **Solo días hábiles**, si la persona lo eligió: el primero después de un descanso cuenta todo ese tramo.
 */
final class DailySummary
{
    public const UNTIL = 12;

    /** Entre uno y otro pasan al menos estas horas: si el negocio cambia de zona, el día siguiente puede llegar enseguida. */
    private const HOURS_APART = 12;

    /** A quien lleva estos días sin entrar, cada cosa se le dice una vez: no se le repite cada semana. */
    private const AWAY_DAYS = 30;

    public function __construct(private readonly MorningNotices $notices, private readonly MorningNoticeSender $sender, private readonly CurrentWorkspace $current) {}

    /** ¿Es hora de avisarle a alguien de ese negocio? */
    public static function open(Workspace $workspace, CarbonImmutable $now): bool
    {
        $hour = self::local($workspace, $now)->hour;

        return $hour >= NoticePreferences::FIRST_HOUR && $hour < self::UNTIL;
    }

    /** @return int a cuántas personas les salió */
    public function handle(Workspace $workspace, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        if (! self::open($workspace, $now)) {
            return 0;
        }

        return $this->current->run($workspace, function () use ($workspace, $now): int {
            $local = self::local($workspace, $now);
            // Lo que se sabe del negocio se lee una vez para todos.
            $known = StrategyContext::for($workspace);
            $sent = 0;
            foreach (self::people($workspace, $local) as $person) {
                if (self::claim($workspace, $person['user'], $local)) {
                    $sent += $this->tell($workspace, new BriefContext($local, $known, $person['role'], (string) $person['user']->id), $person) ? 1 : 0;
                }
            }

            return $sent;
        });
    }

    /** @param array{user: User, role: WorkspaceRole, prefs: array<string, bool|int|string>, saved: NoticePreference|null} $person */
    private function tell(Workspace $workspace, BriefContext $context, array $person): bool
    {
        $user = $person['user'];
        try {
            $from = $context->now->subDay();
            while ($person['prefs']['business_days'] === true && ! self::isBusinessDay($workspace, $from)) {
                $from = $from->subDay();
            }
            $notice = $this->notices->for($workspace, $context, $user, $from, weekly: ! self::isAway($user, $context->now));
            if ($notice === null) {
                return false; // nada que decir: el día queda decidido
            }
            $sent = $this->sender->send($workspace, $user, $person['prefs'], $person['saved'], $notice, $context->now->toDateString());
        } catch (Throwable $e) {
            report($e);
            $sent = false;
        }
        $mine = DB::table('home_brief_notices')->where('workspace_id', $workspace->id)->where('user_id', $user->id);
        if (! $sent) {
            $mine->update(['sent_on' => $context->now->subDay()->toDateString()]); // no salió: a la hora siguiente se intenta otra vez

            return false;
        }
        $mine->update(['sent_at' => $context->now->utc()]);
        $this->notices->markTold($workspace, $user, $notice, $context->now);

        return true;
    }

    /**
     * A quién le toca en esta vuelta: ya es su hora y el de hoy no está decidido.
     *
     * @return list<array{user: User, role: WorkspaceRole, prefs: array<string, bool|int|string>, saved: NoticePreference|null}>
     */
    private static function people(Workspace $workspace, CarbonImmutable $local): array
    {
        $managers = $workspace->users()->wherePivotIn('role', [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value])->get();
        $decided = DB::table('home_brief_notices')->where('workspace_id', $workspace->id)->where('sent_on', '>=', $local->toDateString())->pluck('user_id')->all();
        $saved = NoticePreference::query()->whereIn('user_id', $managers->modelKeys())->get()->keyBy('user_id');
        $out = [];
        foreach ($managers as $user) {
            $role = WorkspaceRole::from((string) $user->getRelationValue('pivot')?->getAttribute('role'));
            $row = $saved->get($user->id);
            $prefs = NoticePreferences::for((string) $user->id, $role, $row instanceof NoticePreference ? $row : new NoticePreference)['daily_summary'];
            $on = $prefs['email'] === true || $prefs['push'] === true || $prefs['whatsapp'] === true;
            if ($on && $local->hour >= $prefs['hour'] && ! in_array($user->id, $decided, true) && ($prefs['business_days'] !== true || self::isBusinessDay($workspace, $local))) {
                $out[] = ['user' => $user, 'role' => $role, 'prefs' => $prefs, 'saved' => $row instanceof NoticePreference ? $row : null];
            }
        }

        return $out;
    }

    /** Aparta el resumen de hoy para esa persona: solo lo consigue uno. */
    private static function claim(Workspace $workspace, User $user, CarbonImmutable $local): bool
    {
        $mine = ['workspace_id' => $workspace->id, 'user_id' => $user->id];
        DB::table('home_brief_notices')->insertOrIgnore($mine + ['sent_on' => $local->subDay()->toDateString()]);

        return DB::table('home_brief_notices')->where($mine)->where('sent_on', '<', $local->toDateString())
            ->where(fn ($q) => $q->whereNull('sent_at')->orWhere('sent_at', '<=', $local->subHours(self::HOURS_APART)->utc()))
            ->update(['sent_on' => $local->toDateString()]) === 1;
    }

    private static function local(Workspace $workspace, CarbonImmutable $now): CarbonImmutable
    {
        return $now->setTimezone((string) ($workspace->timezone ?: 'America/Bogota'));
    }

    private static function isBusinessDay(Workspace $workspace, CarbonImmutable $day): bool
    {
        return $day->isWeekday() && ! Holidays::isHoliday((string) $workspace->country, $day);
    }

    /** ¿Hace un mes que no entra al panel? Quien acaba de llegar al equipo cuenta desde que se creó. */
    private static function isAway(User $user, CarbonImmutable $now): bool
    {
        $seen = array_filter([DB::table('user_sessions')->where('user_id', $user->id)->max('last_seen_at'), $user->last_login_at, $user->created_at]);
        $last = $seen === [] ? null : max(array_map(fn (mixed $at) => CarbonImmutable::parse($at, 'UTC')->getTimestamp(), $seen));

        return $last !== null && $last < $now->subDays(self::AWAY_DAYS)->getTimestamp();
    }
}
