<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Models\SupportCaseFile;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Los casos cuando una persona pide sus datos o que los borren, y cuando ya pasó su tiempo (0.91.0, docs/cumplimiento.md §9 y §10). La fila
 * no se borra nunca: si se fuera, su número se podría repetir. Quedan el número, el tipo y las fechas.
 */
final class CasePrivacy
{
    /** Lo mínimo que se guarda un caso cerrado, aunque los mensajes se guarden menos. */
    public const KEEP_DAYS = 365;

    private const BATCH = 500;

    /** Lo que dice de la persona. */
    private const CLEAN = ['contact_id' => null, 'known' => false, 'sender' => null, 'conversation_id' => null, 'order_id' => null, 'appointment_id' => null, 'reference' => null, 'subject' => null,
        'what' => null, 'answer' => null, 'cancel_reason' => null, 'news_at' => null, 'client_id' => null];

    /**
     * Sus casos, como los ve en su página: lo que contó, lo que se le escribió y la respuesta. Las notas del equipo no van. Corre con el espacio
     * de trabajo activo.
     *
     * @param  list<string>  $contactIds
     * @return list<array<string, mixed>>
     */
    public static function export(array $contactIds): array
    {
        $cases = SupportCase::query()->whereIn('contact_id', $contactIds)->with(['events' => fn ($q) => $q->where('visible', true), 'files' => fn ($q) => $q->where('visible', true)])->orderBy('number')->get();

        return array_values($cases->map(fn (SupportCase $c): array => [
            'number' => $c->number, 'kind' => $c->kind, 'status' => $c->status, 'subject' => $c->subject, 'what' => $c->what, 'reference' => $c->reference, 'form' => $c->sender,
            'received_at' => $c->received_at->toIso8601String(), 'due_at' => $c->due_at->toIso8601String(), 'resolved_at' => $c->resolved_at?->toIso8601String(), 'answer' => $c->answer,
            'cancelled_at' => $c->cancelled_at?->toIso8601String(), 'cancel_reason' => $c->cancel_reason, 'rating' => $c->rating,
            'history' => array_values($c->events->map(fn (SupportCaseEvent $e): array => ['at' => $e->created_at?->toIso8601String(), 'what' => $e->kind, 'by' => $e->actor, 'text' => $e->body])->all()),
            'files' => array_values($c->files->map(fn (SupportCaseFile $f): array => ['at' => $f->created_at?->toIso8601String(), 'name' => $f->name, 'by' => $f->actor])->all()),
        ])->all());
    }

    /**
     * Sin ella: ni los textos, ni los archivos, ni con qué chat o pedido iba. Uno abierto se anula: ya no hay a quién contestarle.
     *
     * @param  list<string>  $contactIds
     */
    public static function forget(string $workspaceId, array $contactIds): int
    {
        $clean = self::clean(fn (): Builder => DB::table('support_cases')->where('workspace_id', $workspaceId)->whereIn('contact_id', $contactIds));
        if ($clean > 0) {
            CaseMark::refresh($workspaceId, $contactIds);
        }

        return $clean;
    }

    /** Los que se cerraron hace tanto como dura un mensaje, y nunca menos de un año. */
    public static function expire(CarbonInterface $messagesUntil, bool $count = false): int
    {
        $until = $messagesUntil->copy()->min(now()->subDays(self::KEEP_DAYS));
        $closed = fn (): Builder => DB::table('support_cases')->whereNotNull('what')->where(fn (Builder $q) => $q
            ->where(fn (Builder $r) => $r->where('status', 'resolved')->where('resolved_at', '<', $until))
            ->orWhere(fn (Builder $r) => $r->where('status', 'cancelled')->where('cancelled_at', '<', $until)));

        return $count ? $closed()->count() : self::clean($closed);
    }

    /** @param  Closure(): Builder  $of  los que faltan: deja de traer los que ya quedaron limpios */
    private static function clean(Closure $of): int
    {
        $total = 0;
        do {
            $rows = $of()->orderBy('id')->limit(self::BATCH)->get(['id', 'workspace_id']);
            foreach ($rows->groupBy('workspace_id') as $workspaceId => $cases) {
                /** @var list<string> $ids */
                $ids = $cases->pluck('id')->all();
                CaseFiles::purge((string) $workspaceId, $ids);
                DB::table('support_case_events')->where('workspace_id', $workspaceId)->whereIn('case_id', $ids)->update(['body' => null, 'message_id' => null, 'client_id' => null]);
                DB::table('notices')->where('workspace_id', $workspaceId)->where('subject_type', 'case')->whereIn('subject_id', $ids)->delete(); // llevan su nombre
                $these = fn (): Builder => DB::table('support_cases')->where('workspace_id', $workspaceId)->whereIn('id', $ids);
                $these()->whereIn('status', SupportCase::OPEN)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'waiting_on' => null, 'check_on' => null]);
                // De último: mientras tenga a la persona, si algo falla se vuelve a encontrar.
                $these()->update(self::CLEAN + ['updated_at' => now()]);
            }
            $total += $rows->count();
        } while ($rows->count() === self::BATCH);

        return $total;
    }
}
