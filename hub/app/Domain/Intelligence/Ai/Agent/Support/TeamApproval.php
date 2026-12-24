<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Actions\AskTeam;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellTeamAnswer;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunner;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;

/**
 * «Le pregunta a tu equipo» (0.90.0, docs/diseno/conexiones-abiertas.md §5): lo que la IA quiere hacer lo autoriza una persona, con sus
 * datos a la vista. Aquí **nunca** se hace la acción: la hace, tal cual se vio, quien la autoriza (`Actions\DecideApproval`).
 *
 * Es una pregunta al equipo más (`TeamQuestion` con `kind = approval`): el mismo plazo, el mismo aviso, los mismos topes y, si nadie
 * responde, el chat pasa a una persona. Aquí solo queda el borrador en `AgentRun::$teamAsks`: sale con la respuesta del turno
 * (`AskTeam`), así una respuesta que no se llega a enviar no deja una petición suelta.
 *
 * La misma acción espera una sola vez por chat: con los mismos datos no se vuelve a pedir y con otros reemplaza a la que esperaba.
 */
final class TeamApproval
{
    /** Retirar lo que se pidió: solo está cuando hay algo esperando. */
    public const WITHDRAW = 'withdraw_request';

    /** Lo que el equipo ya dijo que no no se vuelve a pedir igual antes de estas horas. */
    private const DENIED_HOURS = 24;

    /**
     * @return array<string, mixed> lo que recibe la IA: que no se ha hecho y qué decirle al cliente
     */
    public function ask(AgentRun $run, ActionCall $call, ActionRunner $runner): array
    {
        $proposal = ProposedAction::from($call, $runner);
        $words = ProposedAction::words($proposal);
        $not = 'Esto lo autoriza una persona del equipo y todavía no se ha hecho.';
        if ($run->handoffReason !== null) {
            return ['ok' => false, 'note' => $not.' El chat ya pasa a una persona: ella lo revisa. No digas que quedó hecho.'];
        }
        // En un seguimiento la persona no ha pedido nada.
        if ($run->asksPermission === null) {
            return ['ok' => false, 'note' => $not.' En este mensaje no lo puedes pedir: si la persona lo quiere, que te lo diga.'];
        }
        $run->teamBack ??= TeamQuestions::back($run);
        $asked = ['ok' => false, 'asked' => true, 'approval' => true, 'summary' => $words] + ($run->isTest ? ['simulated' => true] : []);
        $replaces = null;
        foreach ($run->teamQuestions as $q) {
            if (! $q->isApproval() || ($q->proposal['key'] ?? null) !== $call->action->key) {
                continue;
            }
            $same = ($q->proposal['values'] ?? null) == $call->values;
            if ($q->status === 'pending' && $same) {
                return $asked + ['already' => true] + self::next($run, $not.' Ya lo pediste y el equipo no ha respondido: no lo pidas otra vez. Dile a la persona que sigues esperando la respuesta');
            }
            if ($q->outcome === 'doing' && $same) {
                return $asked + ['already' => true, 'note' => 'El equipo ya lo autorizó y se está haciendo en este momento. Dile que en un momento le cuentas cómo quedó; no digas todavía que quedó hecho.'];
            }
            if ($q->decision() === 'denied' && $same && $q->answered_at?->greaterThan(now()->subHours(self::DENIED_HOURS))) {
                $why = trim((string) ($q->proposal['why'] ?? ''));

                return ['ok' => false, 'denied' => true, 'note' => 'El equipo ya dijo que no a esto mismo'.($why !== '' ? ': «'.$why.'»' : '').'. No lo pidas otra vez: díselo a la persona con tacto y, si insiste, pásale el chat a una persona (needs_person).'];
            }
            $replaces = $q->status === 'pending' ? $q->id : $replaces;
        }
        // En la corrección del mismo turno el modelo puede volver a pedirlo: queda lo último.
        $drafts = array_values(array_filter($run->teamAsks, fn (array $a): bool => ($a['proposal']['key'] ?? null) !== $call->action->key));
        $draft = ['question' => $words, 'context' => null, 'options' => [], 'reusable' => false, 'proposal' => $proposal, 'replaces' => $replaces];
        $run->teamAsks = $drafts;
        if ($run->asksPermission === 'live' && ($why = TeamQuestions::blocked($run, $replaces)) !== null) {
            $run->teamAsks[] = $draft; // va en el resumen de quien siga con el chat (`TeamQuestions::forTheTeam`)
            [$run->handoffReason, $run->handoffSummary] = ['needs_person', null];

            return ['ok' => false, 'handoff' => true, 'summary' => $words, 'note' => $not.' '.($why === 'nobody' ? 'No hay a quién pedirle permiso' : 'Ya esperas otras respuestas en este chat')
                .': la conversación pasa a una persona del equipo. Dile en una frase que alguien del equipo sigue con eso, sin prometer un tiempo.'];
        }
        $run->teamAsks[] = $draft;

        return $asked + self::next($run, $not.($replaces !== null ? ' Reemplaza lo que habías pedido antes.' : '').' Dile a la persona en una frase que lo confirmas con el equipo');
    }

    /**
     * Lo mismo sin un turno de la IA: el cliente tocó un horario o «Sí, cancelar», y eso lo autoriza el equipo. Null si no se le puede
     * pedir a nadie (no hay quién responda, el equipo ya dijo que no, ya espera otras cosas o el chat no lo lleva la IA): sigue una persona.
     *
     * @return 'asked'|'already'|'doing'|null
     */
    public static function fromTap(Workspace $workspace, Conversation $c, ActionCall $call, ActionRunner $runner): ?string
    {
        if (TellTeamAnswer::blocked($c) !== null) {
            return null; // nadie volvería al chat a contarle cómo quedó
        }
        $replaces = null;
        $open = TeamQuestions::pending($c->id);
        foreach (TeamQuestion::query()->where('conversation_id', $c->id)->where('kind', 'approval')->where('created_at', '>=', now()->subHours(self::DENIED_HOURS))->orderBy('id')->get() as $q) {
            if (($q->proposal['key'] ?? null) !== $call->action->key) {
                continue;
            }
            $same = ($q->proposal['values'] ?? null) == $call->values;
            if ($same && $q->status === 'pending') {
                return 'already';
            }
            if ($same && $q->outcome === 'doing') {
                return 'doing';
            }
            if ($same && $q->decision() === 'denied') {
                return null;
            }
            $replaces = $q->status === 'pending' ? $q->id : $replaces;
        }
        if (TeamQuestions::full($workspace, $c, $open, $replaces) !== null) {
            return null;
        }
        $proposal = ProposedAction::from($call, $runner);
        AskTeam::open($workspace, $c, OwnThings::settingsOf($workspace->id, $c)->teamQuestionRules()['wait_minutes'],
            [['question' => ProposedAction::words($proposal), 'context' => null, 'options' => [], 'reusable' => false, 'proposal' => $proposal, 'replaces' => $replaces]]);

        return 'asked';
    }

    /**
     * El cliente tocó que ya no lo quiere: lo que esperaba por el equipo se retira y nadie tiene que decidirlo.
     *
     * @param  array<string, mixed>  $about  los datos que dicen cuál es
     */
    public static function calledOff(Conversation $c, string $key, array $about): void
    {
        foreach (TeamQuestions::pending($c->id) as $q) {
            $proposal = $q->isApproval() ? (array) $q->proposal : [];
            if (OwnThings::keyOf((string) ($proposal['key'] ?? '')) !== $key || array_intersect_key((array) ($proposal['values'] ?? []), $about) != $about || ! TeamQuestions::cancel($q)) {
                continue;
            }
            TeamQuestions::record($q, 'team_question_withdrawn', 'contact');
            TeamQuestions::updated($c);
        }
    }

    /**
     * Alguien del equipo lo hizo por su cuenta (0.92.0: mandó la cotización desde el editor, por el chat, por correo o con su enlace): lo que
     * esperaba permiso para lo mismo ya no lo decide nadie. Se busca por la persona, porque pudo salir por otro de sus chats.
     *
     * @param  array<string, mixed>  $about  los datos que dicen cuál es
     */
    public static function handled(string $contactId, string $key, array $about): void
    {
        foreach (TeamQuestion::query()->where('contact_id', $contactId)->where('status', 'pending')->where('kind', 'approval')->get() as $q) {
            $proposal = (array) $q->proposal;
            $same = OwnThings::keyOf((string) ($proposal['key'] ?? '')) === $key && array_intersect_key((array) ($proposal['values'] ?? []), $about) == $about;
            if (! $same || TeamQuestion::query()->whereKey($q->id)->where('status', 'pending')->update(['status' => 'taken']) !== 1) {
                continue;
            }
            $chat = Conversation::query()->find($q->conversation_id);
            if ($chat !== null) {
                TeamQuestions::updated($chat);
            }
        }
    }

    /** Cuándo le cuentan cómo quedó, para el mensaje que recibe al tocar. */
    public static function wait(Workspace $workspace): string
    {
        $back = TeamQuestions::backWords($workspace);

        return $back === null ? (string) __('Te cuento por aquí apenas me confirmen.') : (string) __('Te cuento por aquí :when.', ['when' => $back]);
    }

    /**
     * Mientras algo espera: retirarlo si la persona ya no lo quiere. Si cambia un dato no hace falta: usar otra vez la acción lo reemplaza.
     *
     * @return list<AiTool>
     */
    public function tools(AgentRun $run): array
    {
        $waiting = [];
        foreach ($run->asksPermission === 'live' ? $run->teamQuestions : [] as $q) {
            if ($q->isApproval() && $q->status === 'pending') {
                $waiting[(string) ($q->proposal['key'] ?? '')] = $q;
            }
        }
        if ($waiting === []) {
            return [];
        }

        return [new AiTool(self::WITHDRAW, 'Retira algo que le pediste permiso al equipo para hacer y todavía no responden. Úsala solo si la persona dijo que ya no lo quiere. '
            .'Si lo que cambió es un dato (otro día, otra cantidad), no la uses: vuelve a usar la herramienta con los datos nuevos.',
            ['type' => 'object', 'properties' => (object) [
                'request' => ['type' => 'string', 'enum' => array_map('strval', array_keys($waiting)), 'description' => 'Cuál: '.implode('; ', array_map(fn (string $key, TeamQuestion $q): string => $key.' = '.$q->question, array_map('strval', array_keys($waiting)), $waiting))],
            ], 'required' => ['request'], 'additionalProperties' => false],
            fn (array $in): array => self::withdraw($run, $waiting[(string) ($in['request'] ?? '')] ?? null))];
    }

    /** @return array<string, mixed> */
    private static function withdraw(AgentRun $run, ?TeamQuestion $q): array
    {
        if ($q === null) {
            return ['ok' => false, 'note' => 'Eso no lo habías pedido.'];
        }
        // Condicionado al estado: si alguien lo autorizó en este mismo momento, manda lo que decidió.
        if (! TeamQuestions::cancel($q)) {
            return ['ok' => false, 'note' => 'El equipo ya respondió eso en este momento: no lo retiraste. Dile a la persona que en un momento le cuentas cómo quedó.'];
        }
        TeamQuestions::record($q, 'team_question_withdrawn', 'ai');
        $run->teamQuestions = array_values(array_filter($run->teamQuestions, fn (TeamQuestion $t): bool => $t->id !== $q->id));
        if ($run->conversation !== null) {
            TeamQuestions::updated($run->conversation);
        }

        return ['ok' => true, 'note' => 'Listo: el equipo ya no lo tiene que revisar y no se hizo nada. Díselo a la persona con naturalidad.'];
    }

    /** @return array<string, string> qué le dice al cliente mientras espera; la hora la pone el código */
    private static function next(AgentRun $run, string $say): array
    {
        $rest = ' No digas que ya quedó hecho ni que ya se puede. Contesta también lo demás que sepas.';
        if ($run->teamBack === null) {
            return ['note' => $say.' y que le cuentas por aquí, sin decir en cuánto tiempo.'.$rest];
        }

        return ['when' => $run->teamBack, 'note' => $say.' y que se lo cuentas '.$run->teamBack.', con esa hora tal cual: el negocio está cerrado.'.$rest];
    }
}
