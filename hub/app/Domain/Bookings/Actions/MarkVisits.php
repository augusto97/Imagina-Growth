<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Actions;

use App\Domain\Bookings\Jobs\AnnounceMarkedVisits;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Queries\UnmarkedVisits;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\UndoDelete;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Marca varias citas de una vez (0.94.0): quién llegó y quién no. Lo que sale al cumplir una cita (la reseña, la encuesta) espera a que ya no
 * se pueda deshacer (`AnnounceMarkedVisits`); así deshacer no deja a nadie con un mensaje de algo que no pasó. A las de hace más de
 * `UnmarkedVisits::OLD_DAYS` días no se les escribe, salvo que lo pidan.
 *
 * Deshacer no deja nada guardado: cómo estaban viaja cerrado en la respuesta, como en `UndoDelete`.
 */
final class MarkVisits
{
    public const MAX = 100;

    public function __construct(private readonly ChangeAppointment $change, private readonly RecordAuditLog $audit) {}

    /**
     * @param  array<string, bool>  $arrived  por cita (ULID), si la persona llegó
     * @return array{marked: int, skipped: int, undo: string|null}
     */
    public function handle(Workspace $workspace, array $arrived, bool $writeOld): array
    {
        $before = [];
        $announce = [];
        foreach (UnmarkedVisits::query($workspace)->whereIn('appointments.id', array_map('strval', array_keys($arrived)))->get() as $visit) {
            $status = $arrived[$visit->id] ? 'completed' : 'no_show';
            $was = $visit->status;
            try {
                $this->change->mark($workspace, $visit, $status, announce: false);
            } catch (InvalidArgumentException) {
                continue; // la cancelaron en ese momento
            }
            if ($was === $status) {
                $visit->touch(); // la app ya la tenía así; ahora lo dice una persona, y los tableros lo cuentan enseguida
            } else {
                $announce[] = ['id' => $visit->id, 'status' => $status, 'quiet' => ! $writeOld && UnmarkedVisits::old($visit)];
            }
            $before[$visit->id] = [$was, $status];
            if ($status === 'completed') {
                $this->audit->handle('appointment.complete', $visit, [], $workspace->id);
            } else {
                $this->audit->handle('appointment.no-show', $visit, [], $workspace->id); // `VisitOutcome::SAID`
            }
        }
        if ($announce !== []) {
            $token = Str::random(16);
            AnnounceMarkedVisits::hold(array_column($announce, 'id'), $token);
            AnnounceMarkedVisits::dispatch($workspace->id, $announce, $token)->delay(now()->addMinutes(UndoDelete::MINUTES)->addSeconds(10))->afterCommit();
        }

        return ['marked' => count($before), 'skipped' => count($arrived) - count($before), 'undo' => $before === [] ? null : Crypt::encryptString(json_encode([
            'kind' => 'visits', 'workspace_id' => $workspace->id, 'by' => Auth::id(), 'until' => now()->addMinutes(UndoDelete::MINUTES)->getTimestamp(), 'before' => $before,
        ], JSON_THROW_ON_ERROR))];
    }

    /**
     * Las deja como estaban. La que alguien cambió después se queda como está.
     *
     * @return int cuántas volvieron
     *
     * @throws ValidationException
     */
    public function undo(Workspace $workspace, string $token): int
    {
        try {
            $sealed = json_decode(Crypt::decryptString($token), true);
        } catch (DecryptException) {
            $sealed = null;
        }
        if (! is_array($sealed) || ($sealed['kind'] ?? null) !== 'visits' || ($sealed['workspace_id'] ?? null) !== $workspace->id
            || ($sealed['by'] ?? null) !== Auth::id() || (int) ($sealed['until'] ?? 0) < now()->getTimestamp()) {
            throw ValidationException::withMessages(['undo' => __('Ya pasó el tiempo para deshacerlo.')]);
        }
        $before = (array) $sealed['before'];
        AnnounceMarkedVisits::hold(array_map('strval', array_keys($before)), 'undone');
        $undone = 0;
        foreach (Appointment::query()->whereIn('id', array_map('strval', array_keys($before)))->get() as $visit) {
            [$was, $marked] = $before[$visit->id];
            if (! $this->change->unmark($workspace, $visit, (string) $marked, (string) $was)) {
                continue;
            }
            $was === $marked && $visit->touch();
            $this->audit->handle('appointment.mark-undone', $visit, [], $workspace->id); // `VisitOutcome::UNDONE`
            $undone++;
        }

        return $undone;
    }
}
