<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents;

use App\Domain\Inbox\Incidents\Models\ChatIncident;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * «Muchos escriben por lo mismo» (0.93.0, docs/diseno/reglas-y-ritmo.md §4), un negocio a la vez y cada pocos minutos (`igr:inbox:incidents`).
 * Mira quiénes escribieron en la última hora (`IncidentWindow`), pone al día los problemas que ya se conocen y busca otros en los que quedan
 * (`IncidentGroups`); uno nuevo es noticia si se sale de lo normal para ese día y esa hora (`UsualVolume`).
 *
 * - **Un problema, un aviso.** Mientras siga, solo cambia la cifra. Termina cuando en una hora no escribe por eso más gente de la normal, y si
 *   vuelve a subir en `AGAIN_HOURS` es el mismo, no otro.
 * - **Sin IA también funciona:** ella solo le pone el nombre, una vez. Si dice que no hablan de lo mismo, no se avisa y no se le vuelve a
 *   preguntar por eso en unas horas.
 */
final class ReviewIncidents
{
    /** Si vuelven a escribir por lo mismo antes de estas horas, es el mismo problema. */
    public const AGAIN_HOURS = 24;

    /** Cuánto se deja en paz un grupo que la IA dijo que no habla de lo mismo. */
    private const LEAVE_SECONDS = 6 * 3600;

    public function __construct(
        private readonly IncidentWindow $window,
        private readonly UsualVolume $usual,
        private readonly AskIncidentName $names,
        private readonly IncidentNotices $notices,
    ) {}

    /** ¿El negocio quiere enterarse? Viene prendido (docs/diseno/reglas-y-ritmo.md §4) y se apaga en Ajustes. */
    public static function on(Workspace $workspace): bool
    {
        return $workspace->setting('inbox.incidents', true) !== false;
    }

    /** Con el negocio como contexto. */
    public function handle(Workspace $workspace): void
    {
        if (! self::on($workspace)) {
            // Apagado no deja a nadie mirando un problema de ayer.
            ChatIncident::query()->open()->update(['ended_at' => now()]);

            return;
        }
        $now = CarbonImmutable::now();
        $writers = $this->window->now($now);
        $total = count($writers);
        foreach (ChatIncident::query()->where(fn ($q) => $q->open()->orWhere(fn ($e) => $e->endedSince($now->subHours(self::AGAIN_HOURS))))->orderBy('started_at')->get() as $incident) {
            $same = array_filter($writers, fn (Writer $w): bool => IncidentGroups::belongs($w->about(), $incident->words));
            $this->follow($workspace, $incident, $same, $now);
            $writers = array_diff_key($writers, $same);
        }
        foreach (IncidentGroups::find($writers) as $group) {
            if (Cache::has(self::left($workspace, $group))) {
                continue;
            }
            $usual = $this->usual->of($workspace, $group, $now);
            if ($usual->unusual(count($group->people), $total, $group->failing)) {
                $this->start($workspace, $group, array_values(array_intersect_key($writers, array_flip($group->people))), $usual);
            }
        }
    }

    /** @param  array<string, Writer>  $same  los que escribieron por eso en la última hora */
    private function follow(Workspace $workspace, ChatIncident $incident, array $same, CarbonImmutable $now): void
    {
        $ended = $incident->ended_at !== null;
        if ($ended && count($same) < $incident->threshold) {
            return; // se calmó y sigue así
        }
        $this->remember($incident, array_values($same));
        if ($ended) {
            $incident->forceFill(['ended_at' => null, 'round' => $incident->round + 1])->save();
            $this->notices->again($workspace, $incident, count($same));

            return;
        }
        $quiet = count($same) <= (int) floor($incident->usual);
        $incident->forceFill($quiet ? ['ended_at' => $now] : [])->save();
        if ($quiet) {
            $this->notices->ended($workspace, $incident, count($same));
        }
    }

    /** @param  list<Writer>  $people */
    private function start(Workspace $workspace, IncidentGroup $group, array $people, Usual $usual): void
    {
        $said = IncidentText::of($people, $group->words);
        $name = $this->names->handle($workspace, $said['samples'], $said['campaign']);
        if ($name === '' || ($name === null && $said['labels'] === [])) {
            Cache::put(self::left($workspace, $group), 1, self::LEAVE_SECONDS);

            return;
        }
        $incident = DB::transaction(function () use ($workspace, $group, $people, $usual, $name, $said): ChatIncident {
            $first = CarbonImmutable::createFromTimestampUTC(min([now()->getTimestamp(), ...array_map(fn (Writer $w): int => $w->first, $people)]));
            $incident = ChatIncident::query()->create(['workspace_id' => $workspace->id, 'name' => $name, 'words' => $group->words, 'labels' => $said['labels'], 'failing' => $group->failing,
                'usual' => $usual->people, 'threshold' => $usual->needs($group->failing), 'started_at' => $first, 'last_at' => $first]);
            $this->remember($incident, $people);

            return $incident;
        });
        $this->notices->started($workspace, $incident);
    }

    /**
     * Anota sus chats y pone al día cuántas personas van: las distintas desde que empezó.
     *
     * @param  list<Writer>  $people
     */
    private function remember(ChatIncident $incident, array $people): void
    {
        $chats = [];
        foreach ($people as $writer) {
            $chats += $writer->chats;
        }
        if ($chats === []) {
            return;
        }
        $table = fn () => DB::table('chat_incident_chats')->where('incident_id', $incident->id);
        $known = $table()->whereIn('conversation_id', array_keys($chats))->pluck('wrote_at', 'conversation_id')->all();
        $new = [];
        foreach ($chats as $chat => $at) {
            $wrote = CarbonImmutable::createFromTimestampUTC($at);
            if (! isset($known[$chat])) {
                $new[] = ['workspace_id' => $incident->workspace_id, 'incident_id' => $incident->id, 'conversation_id' => (string) $chat, 'wrote_at' => $wrote, 'created_at' => now()];
            } elseif (CarbonImmutable::parse((string) $known[$chat], 'UTC')->lessThan($wrote)) {
                $table()->where('conversation_id', (string) $chat)->update(['wrote_at' => $wrote]);
            }
        }
        foreach (array_chunk($new, 200) as $rows) {
            DB::table('chat_incident_chats')->insert($rows);
        }
        $people = max($incident->people, DB::table('chat_incident_chats')->join('conversations', 'conversations.id', '=', 'chat_incident_chats.conversation_id')
            ->where('chat_incident_chats.incident_id', $incident->id)->distinct()->count('conversations.contact_id'));
        $incident->forceFill(['people' => $people, 'last_at' => CarbonImmutable::createFromTimestampUTC(max($chats))->max($incident->last_at)])->save();
    }

    private static function left(Workspace $workspace, IncidentGroup $group): string
    {
        return RedisKey::for($workspace->id, 'incidents:left:'.$group->key());
    }
}
