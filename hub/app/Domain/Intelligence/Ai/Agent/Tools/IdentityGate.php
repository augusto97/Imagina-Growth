<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Tools;

use App\Domain\Bookings\Chat\BalanceAgentTool;
use App\Domain\Bookings\Chat\PackageAgentTools;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Cases\Chat\CaseAgentTools;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Products\ProductChargeTools;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\PersonalActions;
use App\Domain\Intelligence\Ai\Agent\Support\TeamApproval;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Messaging\Email\Mailbox\MailIdentity;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Messaging\WebChat\Verify\ChatChecks;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;
use App\Domain\Messaging\WebChat\Verify\ChatPass;
use App\Domain\Messaging\WebChat\Verify\CheckAddress;
use App\Domain\Messaging\WebChat\Verify\CheckChannels;
use App\Domain\Messaging\WebChat\Verify\CheckRules;
use App\Domain\SalesQuotes\Chat\SalesQuoteTools;
use Closure;

/**
 * El único punto donde las herramientas del agente preguntan si ya sabemos quién es la persona del chat de la web (0.90.0,
 * docs/diseno/conexiones-abiertas.md §6). `AgentToolbox::for` pasa por aquí todas las del turno, también las que se agreguen después:
 *
 * - **Con «Comprobar quién es» apagado, o en otro canal** (`AgentRun::identity()` null): no toca nada.
 * - **Falta que lo compruebe** (`asks`): las que dan o cambian lo de alguien (`PERSONAL` y las acciones propias que lo hacen,
 *   `PersonalActions`) no se ejecutan. En su lugar aparece la tarjeta en el chat y la IA recibe qué decirle, nunca si esa persona
 *   está registrada. Una herramienta que no está en ninguna de las dos listas se trata como de alguien (y lo avisa una prueba).
 * - **Lo comprobó** (`proven`): trabajan con el contacto del chat, que ya es ella.
 *
 * Lo que nació en ese mismo chat (la cita que agendó ahí, el paquete que compró ahí, la cotización que le mandaron ahí, el caso que abrió ahí) sigue abierto sin pedir nada: ese navegador ya
 * tiene el enlace para verlo y cambiarlo.
 *
 * **En un correo** (0.96.0, docs/diseno/correo-que-entra.md §4.3) no hay tarjeta ni código: lo dice la firma de su dominio (`MailIdentity`). Sin ella
 * el remitente lo pudo escribir cualquiera, así que no vale ni lo que nació en ese mismo hilo, tampoco se guarda nada en la ficha de esa
 * persona (`WRITES`), y lo suyo lo atiende alguien del equipo.
 */
final class IdentityGate
{
    /** Que compruebe quién es, cuando lo que pide no tiene otra herramienta («ya soy cliente», «tengo un plan»). */
    public const TOOL = 'check_identity';

    /** Dicen o cambian algo de una persona. */
    public const PERSONAL = ['get_order_status', 'request_order_change', 'get_loyalty_balance', 'my_appointments', 'reschedule_appointment', 'cancel_appointment',
        BalanceAgentTool::NAME, PackageAgentTools::MINE, SalesQuoteTools::MINE, CaseAgentTools::MINE, CaseAgentTools::ADD];

    /** Lo de todos (catálogo, horarios, precios), lo que guarda lo que ella escribe y lo que pasa por dentro. */
    public const OPEN = ['search_products', 'get_product', 'read_reviews', 'send_product_photos', 'create_checkout_link', 'list_booking_services', 'offer_appointment_slots', 'book_appointment',
        'list_packages', 'send_package_link', 'get_qualification', 'save_qualification_answer', 'list_quote_calculators', 'calculate_quote', SalesQuoteTools::PREPARE, CaseAgentTools::OPEN, 'send_charge', ProductChargeTools::NAME, 'search_knowledge', 'send_file',
        'notify_team', 'request_review', 'transfer_to_agent', 'add_label', 'save_contact_field', 'add_note', 'close_conversation', 'move_lead_stage', 'ask_team', 'check_later',
        'handoff_to_human', 'open_procedure', TeamApproval::WITHDRAW, self::TOOL];

    /** Lo que guarda en la ficha de la persona o mueve lo suyo: en un correo sin comprobar, solo si la ficha nació con ese mismo hilo. */
    private const WRITES = ['save_contact_field', 'save_qualification_answer', 'move_lead_stage'];

    /** Lo que sigue a cualquier pedido de comprobar quién es. */
    private const RULES = ' No le pidas tú el código, el número del pedido ni documentos, y no digas si está o no registrada ni si ese dato es suyo. No lo busques de otra manera ni se lo preguntes al equipo con ask_team.'
        .' Si además preguntó algo que no es de nadie en particular (precios, horarios, productos, agendar), contéstalo en el mismo mensaje.';

    /** Cuántos mensajes que le enviamos se miran para saber si una cita se agendó en ese chat. */
    private const LOOK_BACK = 100;

    public function __construct(private readonly ChatChecks $checks, private readonly PersonalActions $personal) {}

    /**
     * Antes de armar el turno: si falta que lo compruebe y la ficha del chat es de alguien (`AgentRun::hidesProfile`), la IA no recibe lo
     * que recuerda de esa persona ni lo que respondió en los formularios.
     */
    public static function prepare(AgentRun $run, string $mode, bool $followUp): void
    {
        if ($run->identity() !== ChatIdentity::ASKS) {
            return;
        }
        $run->opensCheck = $mode === 'auto' && ! $followUp && ! $run->isTest;
        if ($run->hidesProfile()) {
            [$run->memory, $run->formAnswers] = [null, []];
        }
    }

    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        if ($run->identity() === null || self::byMail($run)) {
            return [];
        }

        return [new AiTool(self::TOOL,
            'Pide a la persona que compruebe quién es, con un código que le llega a su correo o a su WhatsApp. Úsala cuando quiera ver o cambiar algo suyo y no tengas otra herramienta para eso: dice que ya es cliente, que tiene un plan, una membresía o un paquete, o quiere sus datos. '
                .'No la uses para precios, productos, horarios, comprar ni agendar: para eso no hace falta saber quién es.',
            ['type' => 'object', 'properties' => (object) [], 'required' => [], 'additionalProperties' => false],
            fn (array $in): array => $run->identity() === ChatIdentity::PROVEN
                ? ['verified' => true, 'message' => 'Ya comprobó quién es: no se lo pidas otra vez. Consulta o cambia lo suyo con tus herramientas y, si no tienes una para lo que pide, pásala a una persona del equipo.']
                : $this->ask($run))];
    }

    /**
     * @param  list<AiTool>  $tools
     * @return list<AiTool>
     */
    public function guard(AgentRun $run, array $tools): array
    {
        if ($run->identity() !== ChatIdentity::ASKS) {
            return $tools;
        }
        $actions = AgentAction::query()->where('workspace_id', $run->workspace->id)->whereIn('key', array_map(fn (AiTool $t): string => substr($t->name, strlen(AgentAction::TOOL_PREFIX)),
            array_filter($tools, fn (AiTool $t): bool => str_starts_with($t->name, AgentAction::TOOL_PREFIX))))->get()->keyBy(fn (AgentAction $a): string => $a->toolName());

        return array_map(function (AiTool $tool) use ($run, $actions): AiTool {
            if ($tool->name === 'get_qualification') {
                return self::withoutAnswers($run, $tool);
            }
            if (self::byMail($run) && in_array($tool->name, self::WRITES, true) && ! self::newHere($run)) {
                return self::answering($tool, fn (array $in): array => ['ok' => false, 'message' => 'No se guardó: el correo no comprueba que lo escribió esa persona y su ficha ya existía. No se lo digas; '
                    .'si es importante para el equipo, déjalo en una nota o en el resumen al pasar el chat.']);
            }
            $action = $actions->get($tool->name);
            if ($action !== null ? ! $this->personal->waits($run, $action) : in_array($tool->name, self::OPEN, true)) {
                return $tool;
            }

            return self::answering($tool, fn (array $in): array => $this->fromHere($run, $tool, $in) ?? $this->ask($run));
        }, $tools);
    }

    /**
     * Lo que nació en este chat, o null si lo que pide es de alguien.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>|null
     */
    private function fromHere(AgentRun $run, AiTool $tool, array $in): ?array
    {
        // Un correo falso puede entrar al hilo de esa persona, con el mismo asunto: que algo haya nacido ahí no prueba nada.
        if (self::byMail($run)) {
            return null;
        }
        $only = ['others_note' => 'Aquí solo sale lo de este chat. Si pregunta por algo más suyo, usa '.self::TOOL.'.'];
        if ($tool->name === PackageAgentTools::MINE) {
            $out = ($tool->handler)($in);

            return ($out['packages'] ?? []) === [] ? null : $out + $only;
        }
        if ($tool->name === SalesQuoteTools::MINE) {
            $out = ($tool->handler)($in);

            return ($out['quotes'] ?? []) === [] && ! isset($out['being_reviewed']) ? null : $out + $only;
        }
        // Sin comprobar quién es, estas dos solo ven los casos que nacieron en este chat (0.93.0, `PersonCases`).
        if ($tool->name === CaseAgentTools::MINE) {
            $out = ($tool->handler)($in);

            return ($out['cases'] ?? []) === [] ? null : $out + $only;
        }
        if ($tool->name === CaseAgentTools::ADD) {
            return CaseAgentTools::startedHere($run, $in) ? ($tool->handler)($in) : null;
        }
        if ($tool->name === 'my_appointments') {
            $out = ($tool->handler)($in);
            $mine = self::bookedHere($run);
            $out['appointments'] = array_values(array_filter((array) ($out['appointments'] ?? []), fn (array $a): bool => in_array($a['appointment_id'] ?? null, $mine, true)));

            return array_filter([$out['appointments'], $out['held'] ?? [], $out['past_with_due'] ?? [], $out['cancelled'] ?? []]) === [] ? null : $out + $only;
        }

        return is_string($in['appointment_id'] ?? null) && in_array($in['appointment_id'], self::bookedHere($run), true) ? ($tool->handler)($in) : null;
    }

    /**
     * La misma herramienta con otra respuesta. Todo lo demás queda como la hizo quien la escribió, también lo que se le agregue después a
     * `AiTool`: perderlo aquí cambiaría lo que se le manda a la IA solo en estos chats.
     *
     * @param  Closure(array<string, mixed>): array<string, mixed>  $answer
     */
    private static function answering(AiTool $tool, Closure $answer): AiTool
    {
        return new AiTool(...['handler' => $answer] + get_object_vars($tool));
    }

    /** Las preguntas son de todos; lo que esa persona respondió antes, no. */
    private static function withoutAnswers(AgentRun $run, AiTool $tool): AiTool
    {
        return ! $run->hidesProfile() ? $tool : self::answering($tool, function (array $in) use ($tool): array {
            $out = ($tool->handler)($in);

            return isset($out['questions']) ? ['questions' => array_map(fn (array $q): array => array_diff_key($q, ['answer' => 1]), (array) $out['questions'])] + $out : $out;
        });
    }

    /**
     * Las citas del contacto que se agendaron en este chat: le llegó aquí el enlace para verlas o cambiarlas.
     *
     * @return list<string>
     */
    private static function bookedHere(AgentRun $run): array
    {
        if ($run->conversation === null || $run->contact === null) {
            return [];
        }
        $appointments = Appointment::query()->where('contact_id', $run->contact->id)->whereNotNull('manage_token')->where('starts_at', '>', now()->subDays(60))->orderByDesc('created_at')->limit(20)->get();
        if ($appointments->isEmpty()) {
            return [];
        }
        $said = Message::query()->where('conversation_id', $run->conversation->id)->where('direction', 'out')->orderByDesc('id')->limit(self::LOOK_BACK)->get(['id', 'payload'])
            ->map(fn (Message $m): string => (string) json_encode($m->payload))->implode("\n");

        return array_values($appointments->filter(fn (Appointment $a): bool => (string) $a->manage_token !== '' && str_contains($said, (string) $a->manage_token))->map(fn (Appointment $a): string => $a->publicId())->all());
    }

    /**
     * Le pide que compruebe quién es y le dice a la IA qué escribirle. Lo mismo si ya hay una tarjeta abierta.
     *
     * @return array{needs_identity: true, message: string}
     */
    private function ask(AgentRun $run): array
    {
        return ['needs_identity' => true, 'message' => $this->said($run)];
    }

    private function said(AgentRun $run): string
    {
        $chat = $run->conversation;
        if (self::byMail($run)) {
            return 'Este correo no comprueba que lo haya escrito esa persona: la dirección del remitente se puede inventar. No hay datos suyos para dar ni para cambiar. '
                .'Escribe que, por seguridad, eso lo revisa alguien del equipo y le responde, sin decir si está registrada ni si ese dato es suyo, y pasa el chat con handoff_to_human (needs_person) diciendo en el resumen qué pidió '
                .'y que el correo no está comprobado.'.self::RULES;
        }
        if ($run->followUpPlan !== null) {
            return 'Todavía no comprobó quién es, así que no hay datos suyos para dar. Escribe el mensaje sin ellos y sin pedirle que lo compruebe.';
        }
        if ($chat === null || ! $run->opensCheck) {
            return 'Todavía no comprobó quién es, así que no hay datos suyos para dar. Escribe que, para ver eso, primero hay que comprobar que es esa persona; quien atiende el chat se lo pide desde «Acciones», «Comprobar quién es».'.self::RULES;
        }
        $via = CheckChannels::via($run->workspace);
        $check = $via === [] || CheckRules::chatSpent($run->workspace, $chat) ? null : $this->checks->ask($run->workspace, $chat);
        if ($check === null && ChatIdentity::proof($chat) !== null) {
            $run->askedIdentity = true;

            return 'Lo acaba de comprobar mientras preparabas la respuesta. Escribe solo que ya lo estás revisando: enseguida le contestas con lo que pidió.';
        }
        if ($check === null) {
            return 'En este chat no se puede comprobar ahora quién es, así que no hay datos suyos para dar. Dile que por aquí no se los puedes dar sin comprobar que es esa persona y que alguien del equipo le ayuda, y pasa el chat con handoff_to_human (needs_person).'.self::RULES;
        }
        $run->askedIdentity = true;
        $card = ChatChecks::showsCard($chat);
        if ($check->channel === null) {
            $check = $this->sendNow($run, $chat, $check);
        }
        if ($check->channel !== null) {
            $where = $check->channel === WebChatCheck::WHATSAPP ? 'a ese WhatsApp' : 'a ese correo';

            return "Todavía no comprobó quién es, así que no hay datos suyos para dar. Si tenemos ese dato, ya le llegó {$where} un código de seis números. Dile que lo escriba ".($card ? 'en la tarjeta que ve en el chat' : 'aquí')
                .' y que apenas lo haga le contestas, sin que pregunte otra vez.'.($card ? ' Si no le llegó, en esa misma tarjeta puede pedir otro.' : ' Si no le llegó, que revise el correo no deseado o escriba otro.').self::RULES;
        }
        $to = match ($via) {
            [WebChatCheck::EMAIL] => 'su correo',
            [WebChatCheck::WHATSAPP] => 'su WhatsApp',
            default => 'su correo o su WhatsApp',
        };

        return 'Todavía no comprobó quién es, así que no hay datos suyos para dar. '.($card
            ? "Ya le aparece una tarjeta en el chat para comprobarlo con un código que le llega a {$to}. Dile en una o dos frases que la llene para ver eso y que apenas lo haga le contestas, sin que pregunte otra vez."
            : "Dile en una o dos frases que, para ver eso, escriba aquí {$to}: si lo tenemos, le llega un código de seis números para comprobar que es esa persona, y apenas lo escriba le contestas.").self::RULES;
    }

    private static function byMail(AgentRun $run): bool
    {
        return $run->conversation?->isMail() === true;
    }

    private static function newHere(AgentRun $run): bool
    {
        return $run->contact !== null && $run->conversation !== null && MailIdentity::bornHere($run->contact, $run->conversation);
    }

    /** Ya escribió su correo o su WhatsApp con la pregunta: el código sale de una vez y la tarjeta espera el código. */
    private function sendNow(AgentRun $run, Conversation $chat, WebChatCheck $check): WebChatCheck
    {
        $question = $check->message_id !== null ? Message::query()->find($check->message_id) : null;
        $text = $question !== null ? ((array) $question->payload)['text'] ?? null : null;
        $found = is_string($text) ? CheckAddress::in($run->workspace, $text) : null;
        $network = CheckRules::network($chat);
        if ($found === null || $network === null) {
            return $check;
        }
        $this->checks->request($run->workspace, ChatPass::visitor($chat), $found['address']->value, $network);

        return $check->refresh();
    }
}
