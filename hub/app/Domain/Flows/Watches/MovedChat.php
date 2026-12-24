<?php

declare(strict_types=1);

namespace App\Domain\Flows\Watches;

use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowWatch;
use App\Domain\Flows\Support\LiveRunHint;
use App\Domain\Flows\Support\RunSubject;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Support\Facades\DB;

/**
 * Un chat que quedó en otro (0.93.0): dos perfiles que eran la misma persona, un número partido en dos cuentas o quien comprobó quién es en
 * el chat de la web. La espera es la misma: lo que ya había empezado por el que desaparece sigue en el que queda, a nombre de quien
 * corresponde, y la automatización no vuelve a empezar por él (sería pasárselo otra vez a otra persona y escribirle dos veces lo mismo).
 *
 * Va dentro de la transacción de quien lo llama. Las veces que ya entró se copian, no se mueven: si deshacen la unión, cada uno tiene las suyas.
 */
final class MovedChat
{
    /**
     * @param  list<string>  $contacts  de quién pueden ser los recorridos que siguen
     * @param  string|null  $contactId  a nombre de quién quedan; null: como están
     */
    public static function follow(string $workspaceId, string $from, string $to, array $contacts, ?string $contactId = null): void
    {
        if ($from !== $to) {
            self::hits($workspaceId, $from, $to);
        }
        $prefix = Conversation::ID_PREFIX.'_';
        $runs = FlowRun::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('contact_id', array_values(array_unique($contacts)))
            ->whereIn('status', FlowRun::LIVE)->orderBy('started_at')->orderBy('id')->get()
            ->filter(fn (FlowRun $run): bool => in_array(WatchedRun::thing($run), [$from, $to], true));
        $going = [];
        foreach ($runs as $run) {
            $context = (array) $run->context;
            $run->forceFill(['contact_id' => $contactId ?? $run->contact_id,
                'context' => ['props' => ['conversation_id' => $prefix.$to] + (array) ($context['props'] ?? []), 'watch' => ['thing' => $to] + (array) $context['watch']] + $context]);
            if (isset($going[$run->flow_id])) {
                // Los dos chats esperaban y los dos habían entrado: sigue el que empezó primero.
                $run->forceFill(['status' => FlowRun::EXITED, 'exit_reason' => 'merged', 'ended_at' => now(), 'next_run_at' => null, 'waiting_for' => null])->save();

                continue;
            }
            $going[$run->flow_id] = true;
            $run->save();
            LiveRunHint::mark($workspaceId, $run->flow_id, $run->contact_id, RunSubject::ofRun($run));
        }
    }

    /** Con qué espera entró ya: en el que queda manda la última. Solo las que están prendidas: al prender otra vez, la cuenta empieza de nuevo. */
    private static function hits(string $workspaceId, string $from, string $to): void
    {
        $flows = FlowWatch::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->pluck('flow_id')->all();
        $of = fn (string $thing) => DB::table('flow_watch_hits')->whereIn('flow_id', $flows)->where('thing_id', $thing);
        $kept = $of($to)->pluck('entered_at', 'flow_id');
        foreach ($of($from)->whereNotNull('entered_at')->get() as $hit) {
            if ((string) $hit->entered_at > (string) ($kept[$hit->flow_id] ?? '')) {
                DB::table('flow_watch_hits')->upsert([['thing_id' => $to] + (array) $hit], ['flow_id', 'thing_id'], ['since', 'entered_at', 'tries']);
            }
        }
    }
}
