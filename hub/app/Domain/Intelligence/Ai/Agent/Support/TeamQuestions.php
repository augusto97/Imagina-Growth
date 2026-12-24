<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Cases\Chat\OpenedCase;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Inbox\Support\TeamStepsIn;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellTeamAnswer;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Notices\Models\Notice;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Las preguntas del agente al equipo (0.87.0, docs/diseno/agente-pregunta-equipo.md §2): qué hay pendiente en un chat, lo que el
 * agente lee de eso en cada turno, hasta cuándo espera y en qué queda cada una.
 *
 * Tres reglas que no se pueden romper: el cliente no recibe un dato que nadie confirmó, no recibe dos veces la misma respuesta
 * (`claim` antes de enviar, `told` después y `settle` si el proceso se cayó en medio) y no se queda sin respuesta (lo que la IA no
 * pudo decir pasa a una persona, con la respuesta lista).
 *
 * Pedir permiso para hacer algo (0.90.0, `TeamQuestion::isApproval`) es otra forma de preguntar: espera, vence y se cuenta igual. Lo
 * único distinto es que alguien decide en vez de contestar (`Actions\DecideApproval`) y que, mientras se hace (`outcome = doing`), nada
 * de aquí la toca.
 */
final class TeamQuestions
{
    /** Sin contestar en el mismo chat: con dos esperando, lo que sigue lo atiende una persona. */
    public const MAX_PENDING = 2;

    /** En un día, en el mismo chat. */
    public const MAX_DAILY = 5;

    /** Cuánto recuerda el agente lo que ya le contestaron en ese chat. */
    private const REMEMBER_HOURS = 24;

    /** Lo que solo vale por hoy («¿queda talla 38?») se vuelve a preguntar pasado este tiempo, si el cliente lo pide otra vez. */
    private const FRESH_HOURS = 2;

    /** Una persona contesta «quedan 2» y el agente escribe «quedan dos». Sin «uno» ni «una», que casi nunca cuentan algo. */
    private const WORDS = ['dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10, 'once' => 11,
        'doce' => 12, 'quince' => 15, 'veinte' => 20, 'veinticinco' => 25, 'treinta' => 30, 'cuarenta' => 40, 'cincuenta' => 50, 'sesenta' => 60, 'ochenta' => 80, 'cien' => 100];

    /** Dice que no se puede, sin repetir de qué habla. */
    private const CANNOT = '/\bno (?:se puede|es posible|(?:lo |la )?(?:podemos|puedo|pudimos|podremos|autorizaron|aprobaron|aceptaron))\b|\bpor ahora no\b/';

    /** Promete contestar ya: fuera del horario no es cierto (`withWhen`). */
    private const SOON = '/\b(?:en un (?:momento|momentico|momentito|rato|ratico|ratito|instante|minuto)|en unos (?:minutos|momentos)|en breve|enseguida|en seguida|hoy mismo)\b[ ,]*/iu';

    /** Una hora que puso el modelo: «a las 10 a. m.», «antes de las 3 de la tarde». */
    private const HOUR = '(?:a|desde|sobre|hacia|después de|antes de) las? \d{1,2}(?::\d{2})?(?: ?[ap]\.? ?m\b\.?| de la (?:mañana|tarde|noche))?';

    /** Un día que puso el modelo, con su hora si la trae: «hoy en la tarde», «el lunes a primera hora», «mañana a las 10». */
    private const DAY = '(?:hoy|(?:pasado )?mañana|esta (?:misma )?(?:mañana|tarde|noche)|(?:el|este)(?: próximo)? (?:lunes|martes|miércoles|jueves|viernes|sábado|domingo)(?: \d{1,2}(?: de \pL+)?)?)'
        .'(?: mismo| temprano| a primera hora| (?:en|por) la (?:mañana|tarde|noche))?(?: '.self::HOUR.')?';

    /** Dice que vuelve: «te cuento», «se lo confirmamos». */
    private const BACK = '(?:te|le|les|se)(?: l[oa]s?)? (?:confirm(?:o|amos)|cuento|contamos|aviso|avisamos|digo|decimos|escribo|escribimos|respondo|respondemos)';

    /** Cuándo dice que vuelve. Solo junto al verbo: en «si el lunes hay cupo, te cuento», el lunes es lo que va a preguntar. */
    private const OTHER_TIME = '/\b'.self::BACK.'(?: por (?:aquí|este (?:chat|medio)))? \K(?:'.self::DAY.'|'.self::HOUR.'|a primera hora)(?![\pL\pN])[ ,]*'
        .'|\b(?:'.self::DAY.'|'.self::HOUR.'|a primera hora)(?= (?:ya )?'.self::BACK.'\b)[ ,]*/iu';

    /** Lo del equipo en el turno: si puede preguntar y lo que ya preguntó en el chat. Lo llama `SalesAgent` antes de armar las herramientas. */
    public static function prepare(AgentRun $run, string $mode, bool $followUp): void
    {
        $run->asksTeam = match (true) {
            $followUp || ! $run->settings->teamQuestionRules()['asks'] => null,
            $run->isTest || $mode === 'assist' => 'preview',
            default => $run->conversation !== null ? 'live' : null,
        };
        $run->asksPermission = match (true) {
            $followUp => null,
            $run->isTest || $mode === 'assist' => 'preview',
            default => $run->conversation !== null ? 'live' : null,
        };
        if ($run->conversation !== null) {
            $run->teamQuestions = array_values(self::inChat($run->conversation->id)
                ->where(fn (Builder $q) => $q->where('status', 'pending')
                    ->orWhere(fn (Builder $w) => $w->where('status', 'answered')->where('answered_at', '>=', now()->subHours(self::REMEMBER_HOURS))))
                ->orderBy('id')->get()->all());
        }
        $run->teamBack = $run->asksTeam !== null || $run->teamQuestions !== [] ? self::back($run) : null;
    }

    /** Cuándo contesta el equipo, también con el horario que eligió una prueba del panel. */
    public static function back(AgentRun $run): ?string
    {
        $hours = $run->isTest ? ($run->situation['hours'] ?? null) : null;
        if ($hours === 'open') {
            return null;
        }
        $night = CarbonImmutable::now(BusinessHours::timezone($run->workspace))->setTime(23, 30);

        return self::backWords($run->workspace) ?? ($hours === 'closed' ? self::backWords($run->workspace, $night) : null);
    }

    /**
     * Por qué no se le puede preguntar a nadie en este turno (`pending`, `daily` o `nobody`), o null si se puede.
     *
     * @param  string|null  $replaces  la que se va a reemplazar: no ocupa lugar
     */
    public static function blocked(AgentRun $run, ?string $replaces = null): ?string
    {
        return $run->conversation === null ? null
            : self::full($run->workspace, $run->conversation, array_filter($run->teamQuestions, fn (TeamQuestion $q) => $q->status === 'pending'), $replaces, count($run->teamAsks));
    }

    /**
     * Lo mismo para un chat, también sin un turno de la IA (0.90.0, `TeamApproval::fromTap`).
     *
     * @param  array<array-key, TeamQuestion>  $pending  las que esperan que alguien conteste
     * @param  int  $now  las que se van a preguntar además de esta
     */
    public static function full(Workspace $workspace, Conversation $c, array $pending, ?string $replaces = null, int $now = 0): ?string
    {
        return match (true) {
            $now + count(array_filter($pending, fn (TeamQuestion $q) => $q->id !== $replaces)) >= self::MAX_PENDING => 'pending',
            $now + self::inChat($c->id)->where('created_at', '>=', now()->subDay())->when($replaces !== null, fn (Builder $q) => $q->whereKeyNot($replaces))->count() >= self::MAX_DAILY => 'daily',
            InboxAlerts::targets($workspace, $c->assignee_id, $c->team_id) === [] => 'nobody',
            default => null,
        };
    }

    /** @return Builder<TeamQuestion> */
    private static function inChat(string $conversationId): Builder
    {
        return TeamQuestion::query()->where('conversation_id', $conversationId);
    }

    /** @return list<TeamQuestion> las que esperan que alguien conteste */
    public static function pending(string $conversationId): array
    {
        return array_values(self::inChat($conversationId)->where('status', 'pending')->orderBy('id')->get()->all());
    }

    /** @return list<TeamQuestion> las que ya contestaron y el cliente todavía no sabe */
    public static function unsaid(string $conversationId): array
    {
        return array_values(self::inChat($conversationId)->where('status', 'answered')->whereNull('outcome')->orderBy('id')->get()->all());
    }

    /** ¿El cliente espera algo de eso? El seguimiento automático y el cierre por inactividad esperan. */
    public static function waiting(string $conversationId): bool
    {
        return self::inChat($conversationId)->where(self::open(...))->exists();
    }

    /**
     * Sin contestar, haciéndose (0.90.0) o contestada sin que el cliente lo sepa. Sirve para una consulta de Eloquent y para una de la
     * base (los chats que el seguimiento y el cierre dejan quietos).
     *
     * @param  Builder<TeamQuestion>|\Illuminate\Database\Query\Builder  $query
     */
    public static function open(Builder|\Illuminate\Database\Query\Builder $query): void
    {
        $query->where('status', 'pending')->orWhere(fn ($q) => $q->where('status', 'answered')->where(fn ($w) => $w->whereNull('outcome')->orWhereIn('outcome', ['team', 'doing'])));
    }

    /**
     * Lo que alguien autorizó y se está haciendo en este momento (0.90.0) no lo cierra ni lo cambia nadie más: lo termina
     * `Actions\DecideApproval` o, si el proceso se cayó, `igr:agent:actions-expire`.
     *
     * @param  Builder<TeamQuestion>  $query
     * @return Builder<TeamQuestion>
     */
    private static function settled(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('outcome')->orWhere('outcome', '!=', 'doing'));
    }

    /** ¿Lo que contestaron sigue valiendo si el cliente lo vuelve a preguntar? */
    public static function fresh(TeamQuestion $q): bool
    {
        return $q->reusable || $q->answered_at === null || $q->answered_at->greaterThan(now()->subHours(self::FRESH_HOURS));
    }

    /**
     * Lo que lee el agente en el contexto del turno.
     *
     * @return list<string>
     */
    public static function lines(AgentRun $run): array
    {
        $out = [];
        $telling = array_map(fn (TeamQuestion $q) => $q->id, $run->news->questions ?? []);
        $back = $run->teamBack;
        foreach ($run->teamQuestions as $q) {
            $question = self::quote($q->question);
            if ($q->isApproval()) {
                array_push($out, ...self::approvalLines($run, $q, in_array($q->id, $telling, true)));
            } elseif ($q->status === 'pending') {
                $out[] = "Ya le preguntaste al equipo: {$question}. Todavía no contestan".($back !== null ? " porque el negocio está cerrado: contestan {$back}" : '').'. '
                    .'No des ese dato, no lo supongas ni lo vuelvas a preguntar. Si la persona insiste, dile con naturalidad que sigues esperando la respuesta'
                    .($back !== null ? " y que se lo confirmas {$back}" : '').'. Contéstale lo demás.'
                    .($run->asksTeam === 'live' ? ' Si pregunta otra cosa que no sepas, esa sí pregúntala con ask_team.' : '');
            } elseif (in_array($q->id, $telling, true)) {
                continue; // va en la nota con la que vuelve al chat
            } elseif (self::owed($q)) {
                $out[] = "El equipo ya contestó lo que le preguntaste para esta persona. Pregunta: {$question}. Respuesta: ".self::quote((string) $q->answer).'. '
                    .'La persona todavía no lo sabe: díselo en este mensaje con tus palabras, sin agregarle nada, además de contestar lo que acaba de escribir. Ya está confirmado: no digas que lo vas a confirmar.';
            } elseif ($q->outcome === 'told') {
                $out[] = "Ya le diste a la persona lo que el equipo contestó a {$question}: ".self::quote((string) $q->answer).'. No se lo repitas si no lo vuelve a preguntar.'
                    .(self::fresh($q) ? '' : ' Lo contestaron hace unas horas: si la persona lo pregunta otra vez, vuelve a consultarlo con el equipo antes de asegurarlo.');
            }
        }

        return $out;
    }

    /**
     * Lo mismo de lo que pidió permiso para hacer (0.90.0).
     *
     * @param  bool  $telling  vuelve al chat justo para contarlo: va en la nota
     * @return list<string>
     */
    private static function approvalLines(AgentRun $run, TeamQuestion $q, bool $telling): array
    {
        $what = self::quote($q->subject());
        $back = $run->teamBack ?? ($q->status === 'pending' ? self::back($run) : null);
        $changed = ProposedAction::changes((array) $q->proposal);
        $answer = self::quote((string) $q->answer).($changed !== '' ? " (cambiaron: {$changed})" : '');

        return match (true) {
            $telling => [],
            $q->status === 'pending' => ["Le pediste permiso al equipo para hacer esto: {$what}. Todavía no responden".($back !== null ? " porque el negocio está cerrado: responden {$back}" : '').' y no se ha hecho. '
                .'No digas que ya quedó ni que ya se puede. Si la persona insiste, dile con naturalidad que sigues esperando la confirmación del equipo'.($back !== null ? " y que se lo cuentas {$back}" : '')
                .'. Si cambia algún dato, usa otra vez la misma herramienta con los datos nuevos: reemplaza lo que habías pedido. Si ya no lo quiere, retíralo con withdraw_request. Contéstale lo demás.'],
            $q->outcome === 'doing' => ["El equipo ya autorizó esto y se está haciendo en este momento: {$what}. No digas todavía que quedó hecho ni lo pidas otra vez."],
            self::owed($q) => [($q->decision() === 'denied' ? "El equipo dijo que no a lo que pediste para esta persona: {$what}. Respondió: {$answer}. " : "El equipo autorizó lo que pediste para esta persona y ya se hizo: {$what}. Cómo quedó: {$answer}. ")
                .'La persona todavía no lo sabe: díselo en este mensaje con tus palabras, sin agregarle nada, además de contestar lo que acaba de escribir. No digas que lo vas a confirmar.'],
            $q->outcome === 'told' => ["Ya le contaste a la persona lo que decidió el equipo sobre {$what}: {$answer}. No se lo repitas si no lo vuelve a preguntar."],
            default => [],
        };
    }

    /** ¿Ya contestaron y el cliente todavía no lo sabe? */
    private static function owed(TeamQuestion $q): bool
    {
        return $q->status === 'answered' && ($q->outcome === null || $q->outcome === 'team');
    }

    /**
     * Lo que contestó el equipo como hechos del turno, y si está preguntando o esperando: «te confirmo si quedan» no dice que queden.
     *
     * @return list<array{name: string, input: array<string, mixed>, output: array<string, mixed>|null, error: string|null}>
     */
    public static function facts(AgentRun $run): array
    {
        $out = $run->news->facts ?? [];
        $told = array_map(fn (TeamQuestion $q) => $q->id, $run->news->questions ?? []);
        foreach ($run->teamQuestions as $q) {
            if ($q->status === 'answered' && $q->outcome !== 'doing' && ! in_array($q->id, $told, true)) {
                $out[] = self::fact($q);
            } elseif ($q->status === 'pending' || $q->outcome === 'doing') {
                // Lo que pidió permiso para hacer (0.90.0) lo puede repetir: son los datos con los que lo pidió.
                $out[] = ['name' => 'ask_team', 'input' => [], 'output' => ['asked' => true, 'when' => $run->teamBack] + ($q->isApproval() ? ['summary' => $q->question] : []), 'error' => null];
            }
        }

        return $out;
    }

    /**
     * Las cifras de lo que contestó una persona son ciertas. Las de la pregunta las escribió el agente: solo valen si le dijeron que sí.
     * De lo que autorizó (0.90.0), lo que se hizo, con lo que haya cambiado, y lo que contestó el sistema.
     *
     * @return array{name: string, input: array<string, mixed>, output: array<string, mixed>, error: null}
     */
    public static function fact(TeamQuestion $q): array
    {
        if ($q->isApproval()) {
            $allowed = $q->decision() === 'allowed';

            return ['name' => 'team_answer', 'input' => ['question' => $q->subject(), 'approval' => true], 'output' => ['answer' => (string) $q->answer, 'decision' => $q->decision()]
                + ($allowed ? array_filter(['confirmed' => $q->subject(), 'values' => $q->proposal['result']['values'] ?? null, 'link' => $q->link()], fn ($v) => $v !== null) : []), 'error' => null];
        }
        $yes = preg_match('/^\W*(?:si|asi es|correcto|exacto|claro|confirmado|afirmativo|de acuerdo|listo|ok)\b/', Str::lower(Str::ascii((string) $q->answer))) === 1;

        return ['name' => 'team_answer', 'input' => ['question' => $q->question], 'output' => ['answer' => (string) $q->answer] + ($yes ? ['confirmed' => $q->question] : []), 'error' => null];
    }

    /** ¿Alguien del negocio va a contestar lo que el agente promete en este turno? */
    public static function someoneAnswers(AgentRun $run): bool
    {
        return $run->teamAsks !== [] || collect($run->teamQuestions)->contains(fn (TeamQuestion $q) => $q->status === 'pending');
    }

    /**
     * Ya espera una respuesta del equipo y ahora promete confirmar otra cosa sin haberla preguntado: «lo de la garantía también lo
     * confirmo». Cuando contesten la primera, de esta nadie le va a decir nada.
     *
     * @param  string  $current  lo que acaba de escribir la persona
     */
    public static function loosePromise(AgentRun $run, string $reply, string $current): bool
    {
        if ($run->teamAsks !== [] || ! TeamPromises::later($reply)) {
            return false;
        }
        $promise = TeamPromises::said($reply);
        $known = [];
        foreach ($run->teamQuestions as $q) {
            $known = [...$known, ...($q->status === 'pending' ? self::stems($q->question.' '.$q->context) : [])];
        }

        return $known !== [] && (preg_match('/\btambi[eé]n\b/iu', $promise) === 1 || array_diff(array_intersect(self::stems($promise), self::stems($current)), $known) !== []);
    }

    /**
     * Las respuestas del equipo que este mensaje tenía que darle a la persona y no le da.
     *
     * @return list<TeamQuestion>
     */
    public static function untold(AgentRun $run, string $reply): array
    {
        $owed = $run->news->questions ?? array_filter($run->teamQuestions, fn (TeamQuestion $q) => self::owed($q));

        // El enlace lo pone el código (`withLinks`): por él no se le pide escribir el mensaje otra vez.
        return array_values(array_filter($owed, fn (TeamQuestion $q) => ! self::says($q->isApproval() ? trim($reply."\n".$q->link()) : $reply, $q)));
    }

    /** Volvió para darle lo que contestó el equipo y lo que escribió no habla de nada de eso. */
    public static function missesNews(AgentRun $run, string $reply): bool
    {
        $questions = $run->news->questions ?? [];

        return $questions !== [] && ! collect($questions)->contains(fn (TeamQuestion $q) => self::says($reply, $q) || self::touched($q, $reply));
    }

    /**
     * Lo que se le pide corregir si se le pasó dar una respuesta que la persona está esperando.
     *
     * @param  non-empty-list<TeamQuestion>  $questions
     */
    public static function untoldCorrection(array $questions): string
    {
        return 'Falta decirle a la persona lo que el equipo ya contestó: '
            .implode(' ', array_map(fn (TeamQuestion $q) => 'a '.self::quote($q->question).', '.self::quote((string) $q->answer).'.', $questions))
            .' Escribe el mensaje otra vez y díselo con tus palabras, de forma que se entienda de qué le hablas, sin agregarle nada y sin decir que lo vas a confirmar.';
    }

    /**
     * El mensaje del turno que pregunta: el cliente se entera de que se lo van a confirmar aunque el modelo no lo haya escrito y,
     * con el negocio cerrado, de cuándo.
     */
    public static function promised(AgentRun $run, string $reply): string
    {
        if ($run->teamAsks !== [] && ! TeamPromises::later($reply) && preg_match('/\bequipo\b[^?]*(?:[.!\n]|$)/iu', $reply) !== 1) {
            // Lo que pide permiso para hacer (0.90.0) no es «lo demás»: es de lo que habla el mensaje.
            $onlyApprovals = array_filter($run->teamAsks, fn (array $a): bool => ! isset($a['proposal'])) === [];
            $reply = trim($reply) === '' ? (string) __('Déjame confirmarlo con el equipo y te cuento por aquí.')
                : rtrim($reply).' '.($onlyApprovals ? __('Lo confirmo con el equipo y te cuento por aquí.') : __('Lo demás lo confirmo con el equipo y te cuento por aquí.'));
        }

        return $run->teamAsks !== [] || (self::someoneAnswers($run) && TeamPromises::later($reply)) ? self::withWhen($reply, $run->teamBack) : $reply;
    }

    /** Lo que el agente quería preguntar cuando el chat pasa a una persona: ella lo contesta. */
    public static function forTheTeam(AgentRun $run, ?string $summary): ?string
    {
        $asks = array_map(fn (array $a) => self::quote($a['question']), array_filter($run->teamAsks, fn (array $a): bool => ! isset($a['proposal'])));
        $pending = array_filter($run->teamQuestions, fn (TeamQuestion $q) => $q->status === 'pending');
        $waiting = array_map(fn (TeamQuestion $q) => self::quote($q->question), array_filter($pending, fn (TeamQuestion $q) => ! $q->isApproval()));
        $all = array_values(array_unique([...$asks, ...$waiting]));
        // Lo que quería hacer y nadie autorizó todavía (0.90.0): lo decide quien sigue con el chat. Lo que reemplazó ya no cuenta.
        $wants = array_filter($run->teamAsks, fn (array $a): bool => isset($a['proposal']));
        $replaced = array_column($wants, 'replaces');
        $undecided = array_values(array_unique([...array_map(fn (array $a) => self::quote($a['question']), $wants),
            ...array_map(fn (TeamQuestion $q) => self::quote($q->question), array_filter($pending, fn (TeamQuestion $q) => $q->isApproval() && ! in_array($q->id, $replaced, true)))]));

        $lines = [(string) $summary, $all !== [] ? (string) __('Falta contestarle: :questions', ['questions' => implode(', ', $all)]) : '',
            $undecided !== [] ? (string) __('No se hizo y falta decidirlo: :actions', ['actions' => implode(', ', $undecided)]) : ''];

        return $all === [] && $undecided === [] ? $summary : implode("\n", array_filter($lines, fn (string $l) => $l !== ''));
    }

    /**
     * El enlace de lo que se autorizó (un cobro, un pedido con descuento) va siempre en el mensaje que lo cuenta (0.90.0), aunque el
     * modelo no lo escriba, y ese mensaje queda marcado como los demás enlaces de cobro y de compra.
     */
    public static function withLinks(AgentRun $run, string $reply): string
    {
        if (trim($reply) === '') {
            return $reply;
        }
        $telling = array_map(fn (TeamQuestion $q) => $q->id, $run->news->questions ?? []);
        foreach ([...($run->news->questions ?? []), ...$run->teamQuestions] as $q) {
            $link = self::owed($q) ? $q->link() : null;
            // El caso que autorizó (0.93.0): su número, su fecha y su enlace los pone `OpenedCase::told`.
            $case = self::owed($q) ? ($q->proposal['result']['case'] ?? null) : null;
            if (is_string($case) && (in_array($q->id, $telling, true) || self::touched($q, $reply))) {
                $run->openedCase ??= OpenedCase::find($run->workspace, $case);
            }
            if ($link === null || ! (str_contains($reply, $link) || in_array($q->id, $telling, true) || self::touched($q, $reply))) {
                continue;
            }
            $reply = str_contains($reply, $link) ? $reply : rtrim($reply)."\n".$link;
            [$cart, $charge] = [$q->proposal['result']['cart'] ?? null, $q->proposal['result']['charge'] ?? null];
            $run->cartId ??= is_string($cart) ? $cart : null;
            $run->charge ??= is_string($charge) ? PaymentLink::query()->where('workspace_id', $q->workspace_id)->find($charge) : null;
        }

        return $reply;
    }

    /**
     * ¿Una persona del equipo confirmó un pago en lo que contestó? El agente nunca da un pago por bueno (`PaymentClaims`), salvo que
     * alguien del negocio se lo haya dicho a él.
     */
    public static function confirmsPayment(AgentRun $run): bool
    {
        foreach ($run->teamQuestions as $q) {
            $answer = Str::lower(Str::ascii((string) $q->answer));
            // Autorizar un cobro (0.90.0) habla de un pago que todavía no llega.
            if (! $q->isApproval() && $q->status === 'answered' && preg_match('/\b(?:pago|pagos|transferencia|consignacion|abono|deposito|plata|dinero)\b/', Str::lower(Str::ascii($q->question)).' '.$answer) === 1
                && preg_match('/^\W*(?:no|nada|negativo|aun|todavia)\b|\b(?:no|todavia|aun) (?:ha|se|me|nos|lo|la|le|entro|llego|aparece|hay|veo|esta)\b|\b(?:pendiente|rechazad|en proceso|sin confirmar)/', $answer) !== 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * «Ya te pagué», sin comprobante: el agente no lo puede dar por bueno y dice que el equipo lo verifica. Se le pregunta de verdad
     * (con comprobante, el equipo ya recibió ese aviso).
     *
     * @param  string  $said  lo que acaba de escribir la persona
     */
    public static function askPayment(AgentRun $run, string $said): void
    {
        if ($run->asksTeam === null || $run->hasReceipt || $run->news !== null || $run->handoffReason !== null || self::someoneAnswers($run) || self::blocked($run) !== null) {
            return;
        }
        $said = mb_strimwidth(trim((string) preg_replace('/\s+/u', ' ', (string) PiiScrubber::scrub($said))), 0, 200, '…');
        $run->teamAsks[] = ['question' => (string) __('¿Ya llegó el pago que dice que hizo?'), 'context' => $said !== '' ? (string) __('Escribió: «:text»', ['text' => $said]) : null,
            'options' => [(string) __('Sí, ya llegó'), (string) __('Todavía no ha llegado')], 'reusable' => false];
    }

    /** Las mismas palabras y las mismas cifras: «¿hay talla 38?» no es «¿hay talla 40?». */
    public static function same(string $a, string $b): bool
    {
        [$x, $y] = [LeadBrief::normalize($a), LeadBrief::normalize($b)];
        preg_match_all('/\d+/', $x, $m);
        preg_match_all('/\d+/', $y, $n);
        sort($m[0]);
        sort($n[0]);

        return $x === $y || ($m[0] === $n[0] && AgentLessons::similar($a, $b));
    }

    /** ¿Esta respuesta le da lo que contestó el equipo? La cifra de la respuesta, si trae una; si no, palabras de la pregunta o la respuesta. */
    public static function says(string $reply, TeamQuestion $q): bool
    {
        // Lo que promete confirmar no es una respuesta; lo demás del mensaje sí puede serlo.
        $said = trim(str_replace(TeamPromises::said($reply), '', $reply));
        if ($said === '') {
            return false;
        }
        // Lo que se autorizó dejó un enlace (0.90.0): decirlo es dárselo.
        if ($q->link() !== null) {
            return str_contains($said, $q->link());
        }
        $new = array_diff(self::figures((string) $q->answer), self::figures($q->subject()));
        $about = self::about($q);
        // Lo que se decidió (0.90.0) se dice de muchas formas: basta con que hable de eso o, si dijeron que no, con que diga que no se
        // puede. «Listo» solo no alcanza: lo escribe la plataforma en lo que quedó hecho y puede ser de otra cosa.
        if ($q->isApproval()) {
            $about = array_diff($about, self::stems(self::done()));

            return $about === [] || array_intersect($new, self::figures($said)) !== [] || array_intersect($about, self::stems($said)) !== []
                || ($q->decision() === 'denied' && preg_match(self::CANNOT, Str::lower(Str::ascii($said))) === 1);
        }
        if ($new !== []) {
            return array_intersect($new, self::figures($said)) !== [];
        }

        return $about === [] || count(array_intersect($about, self::stems($said))) >= min(2, count($about));
    }

    /** Cómo quedó algo que se autorizó cuando la acción no trae su propio texto (0.90.0). */
    public static function done(): string
    {
        return (string) __('Listo, quedó hecho.');
    }

    /**
     * Las palabras de lo que se preguntó y de lo que contestaron, sin el enlace.
     *
     * @return list<string>
     */
    private static function about(TeamQuestion $q): array
    {
        return array_values(array_unique([...self::stems($q->subject()), ...self::stems(str_replace((string) $q->link(), '', (string) $q->answer))]));
    }

    /** ¿Alguno de estos mensajes nuestros habla de lo que contestó el equipo? Con eso basta para dejar que el modelo diga que ya lo dio. */
    public static function touched(TeamQuestion $q, string $texts): bool
    {
        return ($q->isApproval() && $q->status === 'answered' && self::says($texts, $q))
            || array_intersect(self::about($q), self::stems(str_replace(TeamPromises::said($texts), '', $texts))) !== [];
    }

    /**
     * Las cifras de un texto: «12 mil», «$12.000», «12000» y «doce mil» son la misma.
     *
     * @return list<string>
     */
    private static function figures(string $text): array
    {
        $digits = (string) preg_replace_callback('/\b(?:'.implode('|', array_keys(self::WORDS)).')\b/iu', fn (array $m): string => (string) self::WORDS[mb_strtolower($m[0])], $text);
        $plain = (string) preg_replace(['/(?<=\d)[.,](?=\d{3}\b)/', '/(?<=\d) ?(?:mil|k)\b/iu'], ['', '000'], $digits);

        return preg_match_all('/\d+/', $plain, $m) > 0 ? array_values(array_unique($m[0])) : [];
    }

    /**
     * El comienzo de cada palabra con contenido, para comparar sin importar cómo termina («envío», «envíos», «enviamos»).
     *
     * @return list<string>
     */
    private static function stems(string $text): array
    {
        $out = [];
        // De a frases: `KnowledgeText::terms` se queda con las primeras doce palabras.
        foreach (preg_split('/[.,;:!?\n]+/u', $text) ?: [] as $part) {
            foreach (KnowledgeText::terms($part) as $term) {
                $out[mb_substr((string) $term, 0, 5)] = true;
            }
        }

        return array_map('strval', array_keys($out));
    }

    /** Hasta cuándo espera, contado en el horario del negocio. */
    public static function dueAt(Workspace $workspace, int $minutes, ?CarbonInterface $now = null): CarbonImmutable
    {
        return BusinessHours::openMinutesLater($workspace, BusinessHours::of($workspace), $now ?? now(), $minutes)->utc();
    }

    /**
     * Con el negocio cerrado, cuándo contesta el equipo: «mañana desde las 8:00 a. m.», «el lunes desde las 9:00 a. m.». Abierto, o sin
     * horario guardado, null: contestan en minutos y no se promete una hora.
     */
    public static function backWords(Workspace $workspace, ?CarbonInterface $now = null): ?string
    {
        $hours = BusinessHours::of($workspace);
        $local = CarbonImmutable::instance($now ?? now())->setTimezone(BusinessHours::timezone($workspace));
        $open = $hours === null || BusinessHours::isOpen($workspace, $hours, $local) ? null : BusinessHours::nextOpening($workspace, $hours, $local);
        if ($open === null) {
            return null;
        }
        $time = self::clock($open);
        $days = (int) $local->startOfDay()->diffInDays($open->startOfDay());

        return match (true) {
            $days === 0 => __('hoy desde las :time', ['time' => $time]),
            $days === 1 => __('mañana desde las :time', ['time' => $time]),
            $days < 7 => __('el :day desde las :time', ['day' => BusinessHours::dayName($open->dayOfWeekIso), 'time' => $time]),
            default => __('el :date desde las :time', ['date' => $open->format('j/n'), 'time' => $time]),
        };
    }

    /** «8:00 a. m.» */
    private static function clock(CarbonImmutable $at): string
    {
        return $at->format('g:i').' '.($at->hour < 12 ? __('a. m.') : __('p. m.'));
    }

    /**
     * Fuera del horario, la respuesta dice cuándo lo confirma y la hora la pone el código: si el modelo no la escribió, se agrega; si
     * prometió «en un momento», «hoy» o a otra hora, se cambia por la real.
     */
    public static function withWhen(string $reply, ?string $when): string
    {
        if ($when === null || trim($reply) === '') {
            return $reply;
        }
        $said = self::saysWhen($reply, $when);
        $parts = [];
        foreach (TeamPromises::split($reply) as $sentence) {
            if (TeamPromises::later($sentence) && ((! $said && preg_match(self::OTHER_TIME, $sentence, $m, PREG_OFFSET_CAPTURE) === 1) || preg_match(self::SOON, $sentence, $m, PREG_OFFSET_CAPTURE) === 1)) {
                [$before, $after] = [substr($sentence, 0, $m[0][1]), substr($sentence, $m[0][1] + strlen($m[0][0]))];
                $middle = $said ? '' : $when.' ';
                $sentence = preg_match('/[\pL\pN]/u', $before) === 1 ? $before.$middle.$after : $before.mb_ucfirst($middle.$after);
                $said = true;
            }
            $parts[] = $sentence;
        }
        $reply = rtrim((string) preg_replace('/ +([.,;:!?])/u', '$1', implode('', $parts)));
        $reply = $said ? $reply : $reply.' '.__('Te lo confirmo :when.', ['when' => $when]);

        // «… desde las 8:00 a. m..»: el punto de la hora ya cierra la frase.
        return (string) preg_replace('/\b([ap])\. m\.\./u', '$1. m.', $reply);
    }

    /** ¿Ya dice esa hora? También con otras palabras: «mañana a las 8». */
    private static function saysWhen(string $reply, string $when): bool
    {
        $plain = fn (string $t): string => (string) preg_replace('/\s+/u', ' ', Str::lower(Str::ascii($t)));
        [$reply, $when] = [$plain($reply), $plain($when)];
        if (str_contains($reply, $when) || preg_match('/^(\S+(?: \S+)?) desde las (\d{1,2}):(\d{2}) /', $when, $m) !== 1) {
            return str_contains($reply, $when);
        }

        return str_contains($reply, $m[1]) && preg_match('/\b'.$m[2].($m[3] === '00' ? '(?::00)?' : ':'.$m[3]).'\b/', $reply) === 1;
    }

    /**
     * Antes de enviar: las respuestas del equipo que este mensaje le da al cliente quedan con el turno que las dice. Si el proceso se
     * cae después de enviar, `settle` sabe que ya las recibió.
     *
     * @return list<string> sus ids
     */
    public static function claim(AgentRun $run, AgentTurn $turn, string $reply): array
    {
        $news = array_map(fn (TeamQuestion $q) => $q->id, $run->news->questions ?? []);
        // Si volvió para darlas, basta con que hable de ellas: ya se le pidió decirlas y se revisó (`untold`).
        $telling = array_filter([...$run->teamQuestions, ...($run->news->questions ?? [])],
            fn (TeamQuestion $q) => self::owed($q) && (self::says($reply, $q) || (in_array($q->id, $news, true) && self::touched($q, $reply))));
        $ids = array_values(array_unique(array_map(fn (TeamQuestion $q) => $q->id, $telling)));
        if ($ids !== []) {
            self::owedRows($ids)->update(['reply_turn_id' => $turn->id]);
        }

        return $ids;
    }

    /** @param list<string> $ids  lo que devolvió `claim`: salió, o no salió y queda por decir */
    public static function told(array $ids, AgentTurn $turn, bool $sent): void
    {
        if ($ids !== []) {
            self::owedRows($ids)->where('reply_turn_id', $turn->id)->update($sent ? ['outcome' => 'told', 'outcome_reason' => null] : ['reply_turn_id' => null]);
        }
    }

    /**
     * @param  list<string>  $ids
     * @return Builder<TeamQuestion>
     */
    private static function owedRows(array $ids): Builder
    {
        return TeamQuestion::query()->whereKey($ids)->where('status', 'answered')->where(fn (Builder $q) => $q->whereNull('outcome')->orWhere('outcome', 'team'));
    }

    /**
     * El agente volvió con la respuesta y vio que ya se la había dado (`OMITIR`): queda dicha.
     *
     * @param  list<TeamQuestion>  $questions
     */
    public static function already(array $questions): void
    {
        self::owedRows(array_map(fn (TeamQuestion $q) => $q->id, $questions))->update(['outcome' => 'told', 'outcome_reason' => null, 'reply_turn_id' => null]);
    }

    /** Un turno que se cayó después de enviar la respuesta y antes de anotarla: ya la recibió. Si no alcanzó a salir, sigue por decir. */
    public static function settle(string $conversationId): void
    {
        foreach (self::inChat($conversationId)->where('status', 'answered')->whereNull('outcome')->whereNotNull('reply_turn_id')->get() as $q) {
            $sent = Undelivered::said(Message::query()->whereIn('idempotency_key', ['agent:'.$q->reply_turn_id, 'agent:'.$q->reply_turn_id.':handoff']))->exists();
            $q->forceFill($sent ? ['outcome' => 'told'] : ['reply_turn_id' => null])->save();
        }
    }

    /**
     * Lo que contestaron le toca darlo a una persona: queda listo para ella en el chat hasta que escriba, y el chat vuelve a esperar.
     * Lo que está saliendo en este momento (`reply_turn_id`) no: lo decide quien lo envía.
     *
     * @param  string  $reason  window | ai | channel | taken
     */
    public static function leaveToTeam(Conversation $c, string $reason, bool $waits = true): int
    {
        $rows = self::inChat($c->id)->where('status', 'answered')->whereNull('outcome')->whereNull('reply_turn_id')->update(['outcome' => 'team', 'outcome_reason' => $reason]);
        if ($rows > 0 && $waits) {
            self::waits($c);
        }
        self::changed($c, $rows);

        return $rows;
    }

    /**
     * La IA deja de atender el chat (una persona lo tomó, la IA se apagó o el chat pasó a una persona): lo que esperaba se cierra, su
     * texto queda en la historia, lo que ya contestaron le queda a quien atiende y el chat vuelve a esperar.
     *
     * @param  string  $status  taken | canceled
     * @param  bool  $waits  el cliente queda esperando a una persona (no, si una acción del chat ya le está escribiendo)
     */
    public static function stop(Conversation $c, string $status, ?CarbonInterface $before = null, bool $waits = true): void
    {
        $asking = self::inChat($c->id)->where('status', 'pending')->when($before !== null, fn (Builder $q) => $q->where('created_at', '<=', $before));
        $asked = $waits ? (clone $asking)->orderBy('id')->first(['id', 'created_at'])?->created_at : null;
        $pending = $asking->update(['status' => $status]);
        if ($pending > 0 && $waits) {
            self::waits($c, $asked);
        }
        $left = self::leaveToTeam($c, 'taken', $waits);
        self::changed($c, $left > 0 ? 0 : $pending);
    }

    /**
     * Una persona del equipo escribió en el chat: ya no se le pregunta nada a nadie y la respuesta que tenía lista queda dada. Una
     * que la IA estaba por dar y su mensaje no trae le queda a ella: pudo escribir sin haberla visto.
     *
     * @param  bool  $aiStays  «Que siga la IA»: solo cambia lo que su mensaje ya contesta
     */
    public static function personWrote(Conversation $c, bool $aiStays = false, ?CarbonInterface $before = null): void
    {
        $rows = self::settled(self::inChat($c->id)->where(self::open(...)))->when($before !== null, fn (Builder $q) => $q->where('created_at', '<=', $before))->get();
        if ($rows->isEmpty()) {
            return;
        }
        $text = self::saidByUs($c->id, null, true);
        $changed = 0;
        foreach ($rows as $q) {
            $about = self::touched($q, $text);
            $set = match (true) {
                // Con «Que siga la IA», hablar del tema no autoriza ni niega nada (0.90.0): la petición sigue esperando a que alguien decida.
                $aiStays && $q->isApproval() && $q->status === 'pending' => null,
                $aiStays && ! $about, $q->outcome === null && $q->reply_turn_id !== null => null,
                $q->status === 'pending' => ['status' => 'taken'],
                $q->outcome === 'team', self::says($text, $q) => ['outcome' => 'closed'],
                $aiStays => null,
                default => ['outcome' => 'team', 'outcome_reason' => 'taken'],
            };
            $changed += $set === null ? 0 : self::inChat($c->id)->whereKey($q->id)->where('status', $q->status)->where('outcome', $q->outcome)->update($set);
        }
        self::changed($c, $changed);
    }

    /**
     * El chat se cerró: ya no hay nada que preguntar ni que decir.
     *
     * @return list<string> las que cambió, para «Deshacer»
     */
    public static function chatClosed(Conversation $c): array
    {
        $ids = array_values(array_map('strval', self::settled(self::inChat($c->id)->where(self::open(...)))->pluck('id')->all()));
        if ($ids !== []) {
            TeamQuestion::query()->whereKey($ids)->where('status', 'pending')->update(['status' => 'canceled']);
            TeamQuestion::query()->whereKey($ids)->where('status', 'answered')->update(['outcome' => 'closed']);
            self::changed($c, count($ids));
        }

        return array_map(fn (string $id) => PrefixedId::encode(TeamQuestion::ID_PREFIX, $id), $ids);
    }

    /** «Deshacer» el cierre: lo que esperaba respuesta la sigue esperando y lo que faltaba decir le queda a una persona. */
    public static function reopen(Conversation $c, mixed $ids): void
    {
        $ids = array_values(array_filter(array_map(fn ($id) => is_string($id) ? self::decode($id) : null, is_array($ids) ? $ids : [])));
        if ($ids === []) {
            return;
        }
        $rows = self::inChat($c->id)->whereKey($ids)->where('status', 'canceled')->update(['status' => 'pending'])
            + self::inChat($c->id)->whereKey($ids)->where('status', 'answered')->where('outcome', 'closed')->update(['outcome' => 'team', 'outcome_reason' => 'taken']);
        self::changed($c, $rows);
    }

    /** Le devolvieron el chat a la IA: lo que quedó por decir lo dice ella (`TellTeamAnswer`). */
    public static function giveBack(Conversation $c): void
    {
        $rows = self::inChat($c->id)->where('status', 'answered')->where('outcome', 'team')->where('answered_at', '>=', now()->subHours(self::REMEMBER_HOURS))
            ->update(['outcome' => null, 'outcome_reason' => null, 'reply_turn_id' => null]);
        if ($rows > 0) {
            TellTeamAnswer::dispatch($c->workspace_id, self::unsaid($c->id)[0]->id)->afterCommit(); // varios chats a la vez van en una transacción (0.88.0)
            self::changed($c, $rows);
        }
    }

    /**
     * Un mensaje de la IA que no le llegó al cliente (`Undelivered`): la respuesta del equipo que llevaba le queda a una persona. Si
     * no salió porque alguien del equipo escribió primero, solo si esa persona no se la dio.
     */
    public static function undelivered(Conversation $c, Message $message): void
    {
        if (preg_match('/^agent:([0-9A-Z]{26})(?::handoff)?$/', (string) $message->idempotency_key, $m) !== 1) {
            return;
        }
        $first = $message->policy_reason === PolicyDecision::TEAM_FIRST;
        $changed = 0;
        foreach (self::inChat($c->id)->where('status', 'answered')->where('reply_turn_id', $m[1])->where(fn (Builder $q) => $q->whereNull('outcome')->orWhere('outcome', 'told'))->get() as $q) {
            $closed = $c->status === 'closed' || ($first && self::says(self::saidByUs($c->id, $q->answered_at, true), $q));
            $q->forceFill($closed ? ['outcome' => 'closed'] : ['outcome' => 'team', 'outcome_reason' => $first ? 'taken' : 'channel', 'reply_turn_id' => null])->save();
            $changed++;
        }
        if ($changed > 0 && ! $first) {
            self::waits($c);
        }
        self::changed($c, $changed);
    }

    /**
     * Lo que le escribimos en el chat y le pudo llegar: lo último, o todo desde una hora. Lo que contestó otro asistente no lo dijimos nosotros.
     *
     * @param  bool  $people  solo lo que escribió una persona del equipo
     */
    public static function saidByUs(string $conversationId, ?CarbonInterface $since, bool $people = false): string
    {
        $rows = Undelivered::said(Message::query()->where('conversation_id', $conversationId)->where('direction', 'out')->where('source_type', '!=', OtherAssistant::SOURCE))
            ->when($since !== null, fn (Builder $q) => $q->where('created_at', '>=', $since))
            ->when($people, fn (Builder $q) => TeamStepsIn::byPeople($q))
            ->orderByDesc('id')->limit($since !== null ? 10 : 1)->get();

        return $rows->map(fn (Message $m): string => SharedContent::describe((array) $m->payload))->implode("\n");
    }

    /**
     * El cliente quedó esperando a una persona: el chat vuelve a «Por atender» y cuenta el tiempo de respuesta. `$since` (0.88.0): espera
     * desde que la IA preguntó, no desde ahora; a quien lo recibe se le da el tiempo completo antes de avisarle.
     */
    public static function waits(Conversation $c, ?CarbonInterface $since = null): void
    {
        $now = now()->startOfSecond();
        $since = $since !== null && $since->lessThan($now) ? $since : $now;
        if (Conversation::query()->whereKey($c->id)->where('status', '!=', 'closed')->whereNull('blocked_at')->whereNull('awaiting_since')->update(['awaiting_since' => $since]) === 1) {
            $c->forceFill(['awaiting_since' => $since])->syncOriginalAttribute('awaiting_since');
            WatchResponseTime::schedule(Workspace::query()->findOrFail($c->workspace_id), $c, AgentSettings::current($c->workspace_id), $now);
        }
    }

    private static function changed(Conversation $c, int $rows): void
    {
        if ($rows > 0) {
            self::updated($c);
        }
    }

    /**
     * Cambió algo de lo que se había preguntado (la contestaron, venció, alguien tomó el chat): las pantallas abiertas se ponen al día
     * sin avisar otra vez. Si en ese chat ya no hay nada que contestar, la campana deja de contar el aviso de la pregunta.
     */
    public static function updated(Conversation $c): void
    {
        event(new InboxUpdated($c->workspace_id, $c->publicId(), 'question_done', $c->assignee_id));
        if (! self::inChat($c->id)->where('status', 'pending')->exists()) {
            $people = Workspace::query()->findOrFail($c->workspace_id)->users()->pluck('users.id')->all();
            Notice::query()->whereIn('user_id', $people)->whereNull('read_at')->where('created_at', '>=', now()->subHours(self::REMEMBER_HOURS * 2))
                ->where('kind', 'agent.question')->where('subject_type', 'conversation')->where('subject_id', $c->id)->update(['read_at' => now()]);
        }
    }

    /** El agente retira lo que había pedido o lo cambia por otro (0.90.0). Devuelve si todavía esperaba. */
    public static function cancel(TeamQuestion $q): bool
    {
        return self::inChat($q->conversation_id)->whereKey($q->id)->where('status', 'pending')->update(['status' => 'canceled']) === 1;
    }

    /** Un evento de la historia del chat: lleva la pregunta por su id, nunca su texto. */
    public static function record(TeamQuestion $q, string $kind, string $actor): void
    {
        ConversationEvent::record($q->workspace_id, $q->conversation_id, $kind, $actor, ['question' => $q->publicId()]);
    }

    /** El id de la base de un `atq_…`, o null. */
    public static function decode(?string $publicId): ?string
    {
        return PrefixedId::decode(TeamQuestion::ID_PREFIX, (string) $publicId);
    }

    /** Un texto como dato: en una línea, entre comillas y sin las suyas. */
    private static function quote(string $text): string
    {
        return '«'.trim((string) preg_replace('/[\x00-\x1F\s«»]+/u', ' ', $text)).'»';
    }
}
