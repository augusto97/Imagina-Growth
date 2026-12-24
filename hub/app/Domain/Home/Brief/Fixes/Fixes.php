<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes;

use App\Domain\Home\Actions\DismissTodayItem;
use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefPresenter;
use App\Domain\Home\Brief\BriefSources;
use App\Domain\Home\Models\HomeBriefFix;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * El arreglo listo de un punto de «Para hoy» (0.89.0, docs/diseno/se-mantiene-solo.md §2.4): prepararlo, hacerlo y deshacerlo. Cada tipo lo
 * sabe hacer su `FixHandler`; aquí va lo que vale para todos:
 *
 * - **Preparar no cambia nada.** Devuelve la hoja; si el texto lo escribe la IA, el panel la vuelve a pedir con `write` y se escribe una vez.
 * - **Nada se hace sin que la persona lo haya visto así:** al aprobar se arma la hoja otra vez y, si las cifras cambiaron desde que la abrió
 *   (`seen`), se la muestra de nuevo en vez de aprobar. También si el punto ya es otro (la pregunta que sigue).
 * - **Tocar dos veces no lo hace dos veces:** un candado por punto, y lo que ya quedó hecho responde lo mismo.
 * - **Quien no puede aprobar lo deja para aprobación:** le llega a quien administra, con lo mismo que esa persona vio.
 *
 * Corre con el espacio de trabajo activo.
 */
final class Fixes
{
    /** Segundos que se espera a quien ya lo está preparando o aprobando. */
    private const WAIT = 20;

    public function __construct(
        private readonly FixHandlers $handlers,
        private readonly BriefSources $sources,
        private readonly DismissTodayItem $dismiss,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input  lo que eligió en la hoja; con `write`, que la IA escriba el texto si falta
     * @return array<string, mixed> `{point, sheet, requested}` (sin hoja si el arreglo está en otra pantalla) o `{gone, done}` si el punto ya no está
     */
    public function prepare(Workspace $workspace, User $user, BriefContext $context, string $key, array $input = []): array
    {
        $open = function (array $input) use ($workspace, $user, $context, $key): array {
            $point = $this->sources->find($workspace, $context, $key);
            $stored = self::stored($key);
            if ($point === null || $stored?->hides($point) === true) {
                return self::gone($stored, $context);
            }
            $row = self::row($workspace, $point, $stored);
            $sheet = $this->handlers->for($point)?->sheet($workspace, $point, new FixRequest($user, $context, $row, $input + (array) $row->kept('input')));

            return self::opened($point, $sheet, $row, $user);
        };
        if (($input['write'] ?? false) !== true) {
            return $open($input);
        }
        try {
            return $this->lock($workspace, $key)->block(self::WAIT, fn (): array => $open($input));
        } catch (LockTimeoutException) {
            // Otra persona lo está escribiendo: se ve la hoja con el texto de la galería.
            return $open(Arr::except($input, ['write']));
        }
    }

    /**
     * @param  string  $mode  `approve`, `edit`, `decline`, `request` o la acción de lo que lo frena (`FixSheet::offers`)
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $seen  las cifras que vio (`sheet.seen`)
     * @return array<string, mixed> `{result}`, `{changed, point, sheet, requested}` si cambió desde que la abrió, o `{gone, done}`
     */
    public function apply(Workspace $workspace, User $user, BriefContext $context, string $key, string $mode, array $input, array $seen): array
    {
        return $this->alone($workspace, $key, function () use ($workspace, $user, $context, $key, $mode, $input, $seen): array {
            $stored = self::stored($key);
            $subject = is_string($seen['subject'] ?? null) ? $seen['subject'] : '';
            if ($stored?->status === HomeBriefFix::DONE && $stored->kept('subject') === $subject && self::allowed($stored, $context)) {
                return ['result' => self::outcome($stored)];
            }
            $point = $this->sources->find($workspace, $context, $key);
            if ($point === null || $stored?->hides($point) === true) {
                return self::gone($stored, $context);
            }
            $handler = $this->handlers->for($point) ?? throw ValidationException::withMessages(['mode' => __('brief.fix.errors.elsewhere')]);
            $row = self::row($workspace, $point, $stored);
            $request = new FixRequest($user, $context, $row, Arr::except($input, ['write']) + (array) $row->kept('input'));
            $sheet = $handler->sheet($workspace, $point, $request);
            if ($subject !== HomeBriefFix::subjectOf($point) || (in_array($mode, ['approve', 'request'], true) && ! $sheet->sameAs($seen))) {
                return ['changed' => true] + self::opened($point, $sheet, $row, $user);
            }
            self::assertOffered($sheet, $mode);
            if ($mode === 'request') {
                return ['result' => $this->request($workspace, $request, $point, $sheet)->present()];
            }
            $result = $handler->act($mode, $workspace, $point, $request, $sheet);
            if ($result->status === FixResult::DONE) {
                $row->forceFill([
                    'status' => HomeBriefFix::DONE, 'applied_by' => $user->id, 'applied_at' => now(),
                    'result' => $result->present() + ['refs' => $result->refs, 'by' => $handler::class, 'ability' => $point->ability,
                        'hidden_until' => $result->hideDays > 0 ? now()->addDays($result->hideDays)->toIso8601String() : null],
                ])->save();
            }

            return ['result' => $result->present()];
        });
    }

    /** @return array<string, mixed> `{message}`: cómo quedó; deshacer dos veces responde lo mismo */
    public function undo(Workspace $workspace, User $user, BriefContext $context, string $key): array
    {
        return $this->alone($workspace, $key, function () use ($workspace, $user, $context, $key): array {
            $row = self::stored($key);
            $result = $row->result ?? [];
            $handler = $this->handlers->named((string) ($result['by'] ?? ''));
            if ($row === null || $handler === null || ($result['undo'] ?? false) !== true || ! self::allowed($row, $context)) {
                throw ValidationException::withMessages(['key' => __('brief.fix.errors.nothing_to_undo')]);
            }
            if ($row->status === HomeBriefFix::UNDONE) {
                return ['message' => (string) ($result['undone'] ?? '')];
            }
            $message = $handler->undo($workspace, $row, new FixRequest($user, $context, $row));
            $row->forceFill(['status' => HomeBriefFix::UNDONE, 'result' => ['undone' => $message] + $result])->save();

            return ['message' => $message];
        });
    }

    /** Lo deja para quien sí puede aprobarlo, con lo mismo que vio, y le llega el aviso a quien administra el negocio. */
    private function request(Workspace $workspace, FixRequest $request, BriefPoint $point, FixSheet $sheet): FixResult
    {
        $row = $request->stored;
        $row->forceFill([
            'status' => HomeBriefFix::REQUESTED, 'prepared_by' => $request->user->id,
            'content' => array_replace($row->content ?? [], $sheet->keep, ['input' => $request->input, 'requested' => ['by' => $request->user->id, 'at' => now()->toIso8601String()]]),
        ])->save();
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'brief.requested', group: 'connections', title: __('brief.fix.requested.notice', ['name' => (string) $request->user->name, 'title' => $sheet->title]), body: $point->title,
            path: '?punto='.rawurlencode($point->key), dedupe: 'brief.requested:'.$row->id.':'.$request->context->now->toDateString(), excludeUserId: $request->user->id,
        ));
        if ($point->dismissible) {
            $this->dismiss->handle($workspace, $request->user->id, $point->key, 'later');
        }
        $this->audit->handle('brief.requested', $row, ['point' => $point->key, 'title' => $sheet->title], $workspace->id, null, $request->user->id);

        return new FixResult(FixResult::DONE, __('brief.fix.requested.done'));
    }

    private static function assertOffered(FixSheet $sheet, string $mode): void
    {
        if ($sheet->offers($mode)) {
            return;
        }
        if ($sheet->blocked !== null) {
            throw ValidationException::withMessages(['mode' => $sheet->blocked['text']]);
        }

        throw new AuthorizationException(__('Tu rol no permite hacer esto. Pídeselo a quien administra el negocio.'));
    }

    /** @return array<string, mixed> */
    private static function opened(BriefPoint $point, ?FixSheet $sheet, HomeBriefFix $row, User $user): array
    {
        $asked = $row->status === HomeBriefFix::REQUESTED ? (array) $row->kept('requested') : [];

        return [
            'point' => BriefPresenter::point($point, true),
            'sheet' => $sheet === null ? null : array_replace($sheet->present(), ['seen' => ['subject' => HomeBriefFix::subjectOf($point)] + $sheet->watch]),
            'requested' => $asked === [] ? null : ['by' => User::query()->whereKey((string) $asked['by'])->value('name'), 'at' => $asked['at'], 'mine' => $asked['by'] === $user->id],
        ];
    }

    /**
     * El punto ya no está: alguien lo arregló (y se dice cómo quedó) o dejó de pasar.
     *
     * @return array{gone: true, done: array<string, mixed>|null}
     */
    private static function gone(?HomeBriefFix $stored, BriefContext $context): array
    {
        $done = $stored?->status === HomeBriefFix::DONE && self::allowed($stored, $context) ? array_replace(self::outcome($stored), ['go' => false, 'undo' => false, 'more' => null]) : null;

        return ['gone' => true, 'done' => $done];
    }

    /** @return array<string, mixed> lo que quedó hecho, sin lo que es del servidor */
    private static function outcome(HomeBriefFix $done): array
    {
        return Arr::except($done->result ?? [], ['refs', 'by', 'ability', 'hidden_until', 'undone']);
    }

    /** ¿Puede ver lo que quedó hecho? El que hacía falta para ver el punto. */
    private static function allowed(HomeBriefFix $done, BriefContext $context): bool
    {
        $ability = $done->result['ability'] ?? null;

        return ! is_string($ability) || $context->role->can($ability);
    }

    private static function stored(string $key): ?HomeBriefFix
    {
        return HomeBriefFix::query()->where('point_key', $key)->first();
    }

    /** Lo guardado de este arreglo. Si el punto ya habla de otra cosa se empieza de cero; si volvió después de arreglado, se puede aprobar otra vez con el mismo texto. */
    private static function row(Workspace $workspace, BriefPoint $point, ?HomeBriefFix $stored): HomeBriefFix
    {
        $row = $stored ?? new HomeBriefFix(['workspace_id' => $workspace->id, 'point_key' => $point->key]);
        $subject = HomeBriefFix::subjectOf($point);
        if ($row->kept('subject') !== $subject) {
            return $row->fill(['kind' => $point->fix['kind'], 'status' => HomeBriefFix::DRAFT, 'content' => ['subject' => $subject], 'result' => null, 'prepared_by' => null]);
        }
        if (in_array($row->status, [HomeBriefFix::DONE, HomeBriefFix::UNDONE], true)) {
            $row->fill(['status' => HomeBriefFix::DRAFT, 'result' => null])->save();
        }

        return $row;
    }

    /**
     * @param  Closure(): array<string, mixed>  $do
     * @return array<string, mixed>
     */
    private function alone(Workspace $workspace, string $key, Closure $do): array
    {
        try {
            return $this->lock($workspace, $key)->block(self::WAIT, $do);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['key' => __('brief.fix.errors.busy')]);
        }
    }

    private function lock(Workspace $workspace, string $key): Lock
    {
        return Cache::lock('igr:home:fix:'.$workspace->id.':'.sha1($key), 150);
    }
}
