<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Incidents\Models\ChatIncident;
use App\Domain\Intelligence\Ai\Agent\Models\AgentMoment;
use App\Domain\Intelligence\Ai\Agent\Moments\AgentMoments;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Carbon\CarbonImmutable;

/**
 * Los avisos de «Muchos escriben por lo mismo» (0.93.0, docs/avisos.md §2): uno cuando empieza y otro cuando ya nadie escribe por eso; si vuelve a
 * subir, otro que lo dice. A quienes administran la bandeja y a quien está atendiendo ahora, por los canales y en las horas que eligió cada quien,
 * menos a quien dijo «Ya lo sé».
 */
final class IncidentNotices
{
    public function __construct(private readonly InboxPresence $presence) {}

    public function started(Workspace $workspace, ChatIncident $incident): void
    {
        $this->send($workspace, $incident, 'conversation.incident', $incident->title(), self::since($workspace, $incident).' '.(AgentMoments::told($workspace->id)
            ? __('Mira los chats, respóndeles a todos o dile al agente qué contestar.') : __('Mira los chats y respóndeles a todos.')));
    }

    public function again(Workspace $workspace, ChatIncident $incident, int $now): void
    {
        $this->send($workspace, $incident, 'conversation.incident', trans_choice('{1} Volvieron a escribir por esto: :name|[2,*] Volvieron a escribir :count personas: :name', $now, ['name' => $incident->name()]),
            self::sentence(__('Se había calmado y otra vez pasa de lo normal. Van :count personas desde que empezó, :when', ['count' => $incident->people, 'when' => self::when($workspace, CarbonImmutable::instance($incident->started_at))])));
    }

    public function ended(Workspace $workspace, ChatIncident $incident, int $left): void
    {
        // El aviso que le dejaron al agente sigue puesto: si ya se arregló, está diciendo algo que no es.
        $moment = AgentMoments::told($workspace->id) ? AgentMoment::query()->where('incident_id', $incident->id)->live()->orderByDesc('ends_at')->first() : null;
        $this->send($workspace, $incident, 'conversation.incident_over', $left === 0 ? __('Ya nadie escribe por esto: :name', ['name' => $incident->name()]) : __('Volvió a lo normal: :name', ['name' => $incident->name()]),
            trim(trans_choice('{1} En total escribió una persona.|[2,*] En total escribieron :count personas.', $incident->people).($moment !== null
                ? ' '.__('Tu agente todavía dice «:text» (vale hasta :until). Si ya quedó, quítale el aviso.', ['text' => $moment->text, 'until' => AgentMoments::until($workspace, CarbonImmutable::instance($moment->ends_at))]) : '')));
    }

    private function send(Workspace $workspace, ChatIncident $incident, string $kind, string $title, string $body): void
    {
        $managers = AssignConversation::managers($workspace->id);
        $attending = $this->presence->online($workspace->id, AssignConversation::agents($workspace->id));
        $people = array_values(array_filter(array_unique([...$managers, ...$attending]), fn (string $id): bool => ! $incident->knows($id)));
        if ($people === []) {
            return;
        }
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: $kind, group: 'conversations', title: $title, body: $body, path: 'bandeja?problema='.$incident->publicId(),
            dedupe: 'incident:'.$incident->id.':'.$incident->round.':'.$kind, subjectType: 'chat_incident', subjectId: $incident->id, userIds: $people,
        ));
    }

    /** «Empezó a las 10:40 a. m. A esta hora lo normal es una.»: desde cuándo y por qué es noticia. */
    public static function since(Workspace $workspace, ChatIncident $incident): string
    {
        $usual = (int) round($incident->usual);

        return self::sentence(__('Empezó :when', ['when' => self::when($workspace, CarbonImmutable::instance($incident->started_at))]))
            .($usual > 0 ? ' '.trans_choice('{1} A esta hora lo normal es una.|[2,*] A esta hora lo normal son :count.', $usual) : '');
    }

    /** Con un solo punto al final: «a. m.» ya trae el suyo. */
    private static function sentence(string $text): string
    {
        return rtrim($text, '.').'.';
    }

    /** «a las 10:40 a. m.» o «ayer a las 11:50 p. m.», en la hora del negocio. */
    public static function when(Workspace $workspace, CarbonImmutable $at): string
    {
        $local = $at->setTimezone(BusinessHours::timezone($workspace))->settings(['locale' => 'es']);
        $time = ($local->hour % 12 === 1 ? 'a la ' : 'a las ').$local->isoFormat('h:mm a');

        return match (true) {
            $local->isToday() => $time,
            $local->isYesterday() => 'ayer '.$time,
            default => 'el '.$local->isoFormat('D [de] MMMM').' '.$time,
        };
    }
}
