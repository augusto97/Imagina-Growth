<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cómo va cada acción propia (0.87.0, docs/diseno/acciones-revisor.md §3.5): **el** lugar donde se anota que el sistema del
 * negocio está fallando y que volvió.
 *
 * - `record`: lo que pasó en un uso real (el agente consultó o el cliente confirmó). Con `STREAK` fallas seguidas del
 *   sistema la acción se pausa sola: el agente deja de ofrecerla `REST_MINUTES` minutos y a quien administra le llega qué
 *   revisar, una vez. Después se vuelve a ofrecer: si falla, otra espera sin otro aviso; si funciona, se quita solo y se
 *   avisa que volvió.
 * - Solo cuenta lo que es del sistema (`faultOf`). Un 404 o un 422 suele ser del dato que dio el cliente: rompe la cuenta
 *   (el sistema contestó), pero no da por arreglada una que estaba pausada.
 * - `proven`: una persona la probó contra el sistema de verdad y salió bien. Las pruebas que fallan, «Pruébalo» y las
 *   simulaciones no pasan por aquí.
 *
 * `status` no cambia: es lo que decidió una persona. Pausarla, activarla o cambiar la llamada olvida lo anterior (`CLEAN`).
 */
final class ActionHealth
{
    /** Fallas seguidas del sistema que la pausan. */
    public const STREAK = 3;

    /** Minutos que deja de ofrecerse antes de volver a intentarlo. */
    public const REST_MINUTES = 30;

    /** Una falla con más días que estos ya no cuenta como seguida. */
    public const STREAK_DAYS = 7;

    /** Sin fallas anotadas. */
    public const CLEAN = ['fail_streak' => 0, 'fail_error' => null, 'fail_status' => null, 'failed_at' => null, 'down_since' => null, 'down_until' => null];

    /**
     * El motivo cuando la falla es del sistema del negocio; null si salió bien o si es del dato que dio el cliente (400, 404,
     * 409, 422 y los demás 4xx).
     */
    public static function faultOf(?string $error, ?int $status): ?string
    {
        return match (true) {
            in_array($error, ['timeout', 'connection', 'unsafe_url', 'http_5xx', 'not_json', 'too_large'], true) => $error,
            $error !== 'http_4xx' || $status === null => null,
            in_array($status, [401, 403, 407], true) => 'auth',
            $status === 402 => 'unpaid',
            $status === 408 => 'timeout',
            $status === 429 => 'busy',
            // Las redirecciones no se siguen (`SafeHttp`): la dirección cambió. Y el sistema ya no acepta la llamada como está.
            $status < 400 || in_array($status, [405, 406, 415, 426], true) => 'changed',
            default => null,
        };
    }

    public static function fault(ActionOutcome $outcome): ?string
    {
        return $outcome->ok ? null : self::faultOf($outcome->error, $outcome->httpStatus);
    }

    /** Cuántas acciones del espacio de trabajo activo están fallando (pausadas o a la espera de una que funcione). */
    public static function failing(): int
    {
        return AgentAction::query()->where('status', 'active')->whereNotNull('down_since')->count();
    }

    /** ¿Está pausada porque falló y todavía no se vuelve a ofrecer? */
    public static function resting(AgentAction $action): bool
    {
        return $action->down_since !== null && $action->down_until !== null && $action->down_until->isFuture();
    }

    /** Un uso real de la acción. Nunca corta la respuesta al cliente: el sistema del negocio ya se llamó. */
    public function record(AgentAction $action, ActionOutcome $outcome): void
    {
        try {
            [$change, $row] = $this->note($action, $outcome);
            if ($change !== null && $row !== null) {
                Log::info('igr.agent.action_'.$change, ['action' => $row->id, 'fault' => $row->fail_error, 'http_status' => $row->fail_status]);
                $this->tell($row, $change);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Una persona la probó contra el sistema de verdad y funcionó: se ofrece otra vez y se les avisa a los demás. */
    public function proven(AgentAction $action, ?string $userId): void
    {
        if ($this->clean($action)) {
            $this->tell($action, 'back', $userId);
        }
    }

    /** @return array{0: 'down'|'back'|null, 1: AgentAction|null} qué cambió y cómo quedó */
    private function note(AgentAction $action, ActionOutcome $outcome): array
    {
        $fault = self::fault($outcome);

        return DB::transaction(function () use ($action, $outcome, $fault): array {
            $row = AgentAction::query()->where('workspace_id', $action->workspace_id)->lockForUpdate()->find($action->id);
            // La pausaron, la borraron o cambiaron la llamada mientras el sistema contestaba: ya no dice nada de la de ahora.
            if ($row === null || $row->status !== 'active' || $row->version_hash !== $action->version_hash) {
                return [null, null];
            }
            if ($outcome->ok) {
                return [$this->clean($row) ? 'back' : null, $row];
            }
            if ($fault === null) {
                if ($row->down_since === null) {
                    $this->clean($row);
                }

                return [null, $row];
            }
            $recent = $row->failed_at !== null && $row->failed_at->greaterThan(now()->subDays(self::STREAK_DAYS));
            $streak = min(($recent ? $row->fail_streak : 0) + 1, 1000);
            $down = $row->down_since !== null || $streak >= self::STREAK;
            $first = $down && $row->down_since === null;
            self::write($row, [
                'fail_streak' => $streak, 'fail_error' => $fault, 'fail_status' => $outcome->httpStatus, 'failed_at' => now(),
                'down_since' => $down ? $row->down_since ?? now() : null, 'down_until' => $down ? now()->addMinutes(self::REST_MINUTES) : null,
            ]);

            return [$first ? 'down' : null, $row];
        });
    }

    /**
     * Lo que ve el estudio de una acción pausada porque falló, o null.
     *
     * @return array{since: string, until: string|null, retrying: bool, error: string|null, http_status: int|null, check: string}|null
     */
    public static function view(AgentAction $action): ?array
    {
        return $action->down_since === null ? null : [
            'since' => $action->down_since->toIso8601String(), 'until' => $action->down_until?->toIso8601String(), 'retrying' => ! self::resting($action),
            'error' => $action->fail_error, 'http_status' => $action->fail_status, 'check' => self::check($action),
        ];
    }

    /** Qué revisar, en palabras de quien no maneja sistemas: qué pasó, con cuál y a quién le toca. */
    public static function check(AgentAction $action): string
    {
        $host = parse_url($action->requestSpec()['url'], PHP_URL_HOST);
        $data = ['system' => is_string($host) && $host !== '' ? $host : __('Tu sistema'), 'code' => (string) $action->fail_status];
        $seconds = max(1, (int) config('igr-ai.actions.timeout_seconds', 8));

        return match ($action->fail_error) {
            'timeout' => __(':system tardó más de :seconds segundos en contestar. Revisa si está lento o avísale a quien lo maneja.', $data + ['seconds' => $seconds]),
            'connection' => __('No pudimos conectarnos con :system. Revisa que esté encendido y que la dirección sea la correcta.', $data),
            'unsafe_url' => __('No encontramos :system en internet. Revisa si cambió la dirección o si se venció el dominio.', $data),
            'http_5xx' => __(':system responde con un error interno (:code). Avísale a quien lo maneja: la falla está allá.', $data),
            'auth' => $action->fail_status === 403
                ? __(':system no nos dejó entrar (:code). Revisa que la clave tenga permiso para esto o pídele a quien lo maneja que nos deje pasar.', $data)
                : __(':system rechazó la clave (:code). Revisa si se venció o la cambiaron y pon la nueva.', $data),
            'unpaid' => __(':system dice que hay un pago pendiente (:code). Revisa si la suscripción de ese sistema está al día.', $data),
            'busy' => __(':system recibe más llamadas de las que acepta (:code). Pídele a quien lo maneja que suba ese límite.', $data),
            'changed' => (int) $action->fail_status < 400
                ? __(':system nos manda a otra dirección (:code). Revisa si cambió y pon la nueva.', $data)
                : __(':system ya no acepta la llamada como está (:code). Pregúntale a quien lo maneja qué cambió y ajusta la acción.', $data),
            'not_json' => __(':system contestó algo que no se entiende, por ejemplo una página de mantenimiento. Avísale a quien lo maneja.', $data),
            'too_large' => __(':system contestó con demasiados datos (más de :kb KB). Pídele a quien lo maneja una respuesta más corta.',
                $data + ['kb' => (int) round(max(1024, (int) config('igr-ai.actions.max_response_bytes', 256 * 1024)) / 1024)]),
            default => __(':system no está contestando bien. Avísale a quien lo maneja.', $data),
        };
    }

    /**
     * Para el contexto del turno (`AgentContext`): lo que el agente sabe hacer pero ahora no puede, para decirlo con honestidad.
     *
     * @return list<string>
     */
    public static function lines(AgentRun $run): array
    {
        return $run->restingActions === [] ? [] : [
            'Por una falla en los sistemas del negocio, ahora no está funcionando: «'.implode('», «', $run->restingActions).'». No tienes esas herramientas en este momento: '
            .'si la persona lo pide, dile con honestidad que ahora no lo puedes hacer, sin inventar el dato ni prometer a qué hora vuelve, y ofrécele intentarlo más tarde o pasarle con una persona.',
        ];
    }

    /** Olvida las fallas. Devuelve si estaba pausada. */
    private function clean(AgentAction $row): bool
    {
        $down = $row->down_since !== null;
        if ($down || $row->fail_streak > 0) {
            self::write($row, self::CLEAN);
        }

        return $down;
    }

    /**
     * Sin tocar `updated_at`: nadie cambió la acción.
     *
     * @param  array<string, mixed>  $values
     */
    private static function write(AgentAction $row, array $values): void
    {
        AgentAction::query()->whereKey($row->id)->toBase()->update($values);
        $row->forceFill($values)->syncOriginalAttributes(array_keys($values));
    }

    /** Un aviso al pausarse y uno al volver, a dueños y administradores («Mis avisos» → Conexiones). */
    private function tell(AgentAction $action, string $change, ?string $excludeUserId = null): void
    {
        $workspace = Workspace::query()->find($action->workspace_id);
        if ($workspace === null) {
            return;
        }
        $back = $change === 'back';
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'agent.action_'.$change, group: 'connections',
            title: $back ? __('«:name» volvió a funcionar', ['name' => $action->name]) : __('Pausamos «:name»: su sistema está fallando', ['name' => $action->name]),
            body: $back ? __('Tu agente ya la ofrece otra vez en los chats.') : self::check($action).' '.__('Tu agente dejó de ofrecerla y la vuelve a intentar cada media hora.'),
            path: 'bandeja/agente?seccion=atiende&parte=acciones&accion='.$action->publicId(),
            dedupe: 'agent.action_'.$change.':'.$action->id.':'.now()->format('U.u'),
            subjectType: 'agent_action', subjectId: $action->id, excludeUserId: $excludeUserId,
        ));
    }
}
