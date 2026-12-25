<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Cases\Chat\CaseAgentTools;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Intelligence\Ai\Agent\Actions\TrainAgent;
use App\Domain\Intelligence\Ai\Agent\Data\FrictionSignal;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentFrictions;
use App\Domain\Intelligence\Ai\Agent\Tools\TeamQuestionTools;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Knowledge\Actions\RecordKnowledgeGap;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * En qué chats se quedó sin respuesta el agente (0.89.0, docs/diseno/se-mantiene-solo.md §6), para juntarlos por asunto. Cuentan, de clientes y
 * fuera de «Pruébalo»:
 *
 * - los que pasó a una persona por no saber, por no poder confirmar una cifra o por no tener qué decir (`AgentLessons::LEARN_FROM_HANDOFFS`);
 * - los que le preguntó al equipo, si la respuesta le sirve a otros clientes;
 * - lo que buscó en lo que sabe y no encontró, salvo que otra consulta (el catálogo, un pedido, un procedimiento) trajera la respuesta.
 *
 * No es de saber que la tienda o una acción del negocio no respondiera, ni que no hubiera espacio en la agenda (`FrictionSlots`). Tampoco que
 * pidieran una persona, estuvieran molestos o ya compraran: esos traspasos tienen otro motivo.
 *
 * Cada turno se mira una vez: `friction_id` dice qué se quedó sin saber o, con los dos valores de aquí, que ya se miró. Un turno cuenta para un
 * solo asunto. Todo sale sin nombres, correos ni teléfonos.
 */
final class FrictionSignals
{
    /** Ya se miró: no es algo que le falte saber. */
    public const NOTHING = '00000000000000000000000000';

    /** Ya se miró y todavía no se junta con otros. */
    public const WAITING = '00000000000000000000000001';

    /** Turnos por noche, los más nuevos primero; los demás, la noche siguiente. */
    public const MAX = 2000;

    /** «No tengo ese dato», «déjame confirmarlo con el equipo»: la IA dijo que no lo sabe. «Te confirmo que sí» no lo es. */
    private const ADMITS = '/\bno\s+(?:tengo|cuento\s+con|encuentro|encontr[eé]|dispongo|manejo|s[eé]|veo|me\s+aparece|estoy\s+segur\w+|puedo\s+confirmar)\b|\bsin\s+(?:esa\s+)?informaci[oó]n\b'
        .'|\bd[eé]ja?me\s+(?:lo\s+)?(?:confirm|verific|consult|revis|averigu|pregunt)\w*|\b(?:lo|la|te|se)\s+(?:lo\s+|la\s+)?(?:confirm|consult|averigu|verific|pregunt)\w*(?!\s*(?:que|:))'
        .'|\b(?:un\s+asesor|una\s+persona|alguien)\s+(?:del?\s+)?(?:nuestro\s+|mi\s+|el\s+)?equipo\b/iu';

    /**
     * @return array{signals: list<FrictionSignal>, nothing: list<string>, all: bool} las que cuentan, los turnos que no y si se alcanzó a mirar todo
     */
    public static function collect(string $workspaceId, CarbonInterface $since): array
    {
        $turns = AgentTurn::query()->where('workspace_id', $workspaceId)
            ->where(fn (Builder $q) => $q->where(fn (Builder $new) => $new->whereNull('friction_id')->where('created_at', '>=', $since))
                ->orWhere(fn (Builder $seen) => $seen->where('friction_id', self::WAITING)->where('created_at', '>=', now()->subDays(AgentFrictions::DAYS))))
            ->where('is_test', false)->whereNotNull('conversation_id')->whereNotNull('inbound_message_id')
            ->where(fn (Builder $q) => $q->where(fn (Builder $h) => $h->where('status', 'handoff')->whereIn('handoff_reason', AgentLessons::LEARN_FROM_HANDOFFS))
                ->orWhere(fn (Builder $r) => $r->whereIn('status', ['replied', 'suggested', 'awaiting_approval'])
                    ->where(fn (Builder $why) => $why->whereRaw('LOCATE(?, tool_calls) > 0', ['found\":false'])->orWhereRaw('LOCATE(?, validation) > 0', ['"team_questions"']))))
            ->whereNotIn('conversation_id', Conversation::query()->whereIn('contact_id', ContactRelationship::nonBusinessIds())->select('id'))
            ->orderByDesc('id')->limit(self::MAX)
            ->get(['id', 'workspace_id', 'conversation_id', 'inbound_message_id', 'status', 'handoff_reason', 'friction_id', 'tool_calls', 'reply_message_id', 'suggestion', 'created_at']);
        if ($turns->isEmpty()) {
            return ['signals' => [], 'nothing' => [], 'all' => true];
        }

        $inbound = self::texts($turns->pluck('inbound_message_id'));
        $replies = self::texts($turns->where('status', 'replied')->pluck('reply_message_id')->filter());
        $names = self::names($turns->pluck('conversation_id'));
        $asked = self::asked($workspaceId, $turns);
        $signals = [];
        $nothing = [];
        foreach ($turns as $turn) {
            $signal = self::read($turn, $inbound[(string) $turn->inbound_message_id] ?? '', $replies[(string) $turn->reply_message_id] ?? '', $asked[$turn->id] ?? [], $names[(string) $turn->conversation_id] ?? []);
            if ($signal === null) {
                $nothing[] = $turn->id;
            } else {
                $signals[] = $signal;
            }
        }

        return ['signals' => $signals, 'nothing' => $nothing, 'all' => $turns->count() < self::MAX];
    }

    /**
     * Deja dicho por qué se quedó sin respuesta cada turno (o que ya se miró).
     *
     * @param  list<string>  $turnIds
     */
    public static function link(array $turnIds, string $frictionId): void
    {
        foreach (array_chunk($turnIds, 500) as $chunk) {
            AgentTurn::query()->whereIn('id', $chunk)->toBase()->update(['friction_id' => $frictionId]);
        }
    }

    /**
     * @param  list<TeamQuestion>  $asked  lo que le preguntó al equipo en ese turno
     * @param  list<string>  $names
     */
    private static function read(AgentTurn $turn, string $inbound, string $reply, array $asked, array $names): ?FrictionSignal
    {
        $passed = $turn->status === 'handoff';
        $said = $passed ? '' : ($turn->status === 'replied' ? $reply : (string) $turn->suggestion);
        // Lo que le sirve a todos; «¿ya salió su pedido?» es de una persona.
        $useful = array_values(array_filter($asked, fn (TeamQuestion $q): bool => $q->reusable));
        $calls = self::calls($turn);
        [$queries, $found, $brought, $other, $summary] = [[], false, false, false, ''];
        foreach ($calls as [$tool, $in, $out, $cut]) {
            if ($tool === 'search_knowledge') {
                if (! $cut && ($out['found'] ?? true) === false) {
                    $queries[] = (string) ($in['query'] ?? '');
                } else {
                    $found = true;
                }
            } elseif ($tool === 'handoff_to_human') {
                $summary = (string) ($in['summary'] ?? '');
            } else {
                $brought = $brought || self::brought($tool, $out, $cut);
                $other = $other || self::notItsFault($tool, $out);
            }
        }
        $admits = $said !== '' && preg_match(self::ADMITS, $said) === 1;
        $counts = match (true) {
            $useful !== [] => true,
            // No había espacio, o no respondió la tienda o una acción: no es algo que le falte saber.
            $other || $asked !== [] => false,
            $passed => true,
            default => $queries !== [] && ! $found && (! $brought || $admits),
        };
        if (! $counts) {
            return null;
        }
        $clean = fn (string $text): string => trim((string) preg_replace('/\s+/u', ' ', TrainAgent::withoutNames((string) PiiScrubber::scrub($text), $names)));
        $asks = $clean($inbound);
        // «¿Y a Cali?» no dice de qué habla: con lo que escribió justo antes, sí.
        if (count(FrictionWords::stems($asks)) < 2) {
            $asks = $clean(AgentQuestionSignals::customerText($turn)) ?: $asks;
        }

        return new FrictionSignal(
            turn: $turn->id, chat: (string) $turn->conversation_id, fresh: $turn->friction_id === null, sure: $passed || $useful !== [] || $admits,
            asks: mb_substr($asks, 0, 400),
            queries: array_values(array_unique(array_filter([...array_map(fn (TeamQuestion $q): string => $clean($q->question), $useful), ...array_map($clean, $queries)], fn (string $t): bool => $t !== ''))),
            summary: mb_substr($clean($summary), 0, 400), said: mb_substr($clean($said), 0, 400),
            team: self::team($turn, $useful, $names), gap: $inbound !== '' ? RecordKnowledgeGap::hash($inbound) : null,
        );
    }

    /**
     * Lo que respondió el equipo por ese turno: lo que le contestó a la IA o, si pasó el chat, lo que le escribió al cliente ese día.
     *
     * @param  list<TeamQuestion>  $asked
     * @param  list<string>  $names
     */
    public static function team(AgentTurn $turn, array $asked, array $names): string
    {
        $answers = array_values(array_filter(array_map(fn (TeamQuestion $q): string => $q->isApproval() ? '' : trim((string) $q->answer), $asked), fn (string $a): bool => $a !== ''));
        if ($answers === [] && $turn->status !== 'handoff') {
            return '';
        }
        $texts = $answers !== [] ? $answers : AgentQuestionSignals::teamMessages($turn, 6, $turn->created_at?->addDay());

        return FrictionReplies::answerIn(array_map(fn (string $text): string => TrainAgent::withoutNames((string) PiiScrubber::scrub($text), $names), $texts));
    }

    /**
     * Lo que le preguntó al equipo en esos turnos y le sirve a otros clientes.
     *
     * @param  Collection<int, AgentTurn>  $turns
     * @return array<string, list<TeamQuestion>> por turno
     */
    public static function asked(string $workspaceId, Collection $turns): array
    {
        $ids = array_flip($turns->pluck('id')->all());
        $out = [];
        foreach ($turns->pluck('conversation_id')->unique()->chunk(500) as $chats) {
            foreach (TeamQuestion::query()->where('workspace_id', $workspaceId)->whereIn('conversation_id', $chats->values())->whereNotNull('turn_id')->get() as $q) {
                if (isset($ids[(string) $q->turn_id])) {
                    $out[(string) $q->turn_id][] = $q;
                }
            }
        }

        return $out;
    }

    /**
     * Las palabras del nombre de cada persona, por chat, para quitarlas de los textos.
     *
     * @param  Collection<int, mixed>  $chats
     * @return array<string, list<string>>
     */
    public static function names(Collection $chats): array
    {
        $out = [];
        foreach ($chats->filter()->unique()->chunk(500) as $chunk) {
            $contacts = DB::table('conversations')->whereIn('id', $chunk->values())->pluck('contact_id', 'id');
            $people = Contact::query()->whereIn('id', $contacts->unique()->values())->get(['id', 'first_name', 'last_name'])->keyBy('id');
            foreach ($contacts as $chat => $contact) {
                $person = $people->get((string) $contact);
                $words = preg_split('/[\s,.]+/u', trim(((string) $person?->first_name).' '.((string) $person?->last_name))) ?: [];
                $out[(string) $chat] = array_values(array_unique(array_filter($words, fn (string $w): bool => mb_strlen($w) >= 3)));
            }
        }

        return $out;
    }

    /**
     * @param  Collection<int, mixed>  $ids
     * @return array<string, string> el texto de cada mensaje
     */
    private static function texts(Collection $ids): array
    {
        $out = [];
        foreach ($ids->filter()->unique()->chunk(500) as $chunk) {
            foreach (Message::query()->whereIn('id', $chunk->values())->get(['id', 'payload', 'direction']) as $message) {
                $out[$message->id] = trim(SharedContent::forAi((array) $message->payload));
            }
        }

        return $out;
    }

    /**
     * Qué consultó en ese turno: la herramienta, lo que mandó, lo que volvió y si quedó recortado (`SalesAgent::summarize`).
     *
     * @return list<array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: bool}>
     */
    public static function calls(AgentTurn $turn): array
    {
        $out = [];
        foreach ((array) ($turn->tool_calls ?? []) as $call) {
            if (! is_array($call) || ! is_string($call['name'] ?? null)) {
                continue;
            }
            $text = $call['output'] ?? null;
            $data = is_string($text) ? json_decode($text, true) : $text;
            $out[] = [$call['name'], (array) ($call['input'] ?? []), is_array($data) ? $data : [], is_string($text) && $text !== '' && ! is_array($data)];
        }

        return $out;
    }

    /**
     * ¿Esa consulta trajo con qué responder? Una salida recortada traía datos.
     *
     * @param  array<string, mixed>  $out
     */
    private static function brought(string $tool, array $out, bool $cut): bool
    {
        if ($cut) {
            return true;
        }
        if (str_starts_with($tool, AgentAction::TOOL_PREFIX)) {
            return ($out['ok'] ?? false) === true;
        }

        return match ($tool) {
            'search_products', 'get_product' => ($out['products'] ?? []) !== [],
            'get_order_status' => $out !== [] && ($out['checked'] ?? true) === true && ($out['found'] ?? true) === true,
            'read_reviews', 'open_procedure' => $out !== [] && ($out['found'] ?? true) === true,
            'offer_appointment_slots', 'reschedule_appointment', 'get_loyalty_balance' => ($out['available'] ?? false) === true,
            'my_appointments', 'list_booking_services', 'my_packages', 'list_packages' => array_filter($out, is_array(...)) !== [],
            'calculate_quote', 'send_file', 'send_charge', 'prepare_product_charge', 'create_checkout_link', 'send_package_link', 'pay_appointment_balance', 'book_appointment' => ($out['ok'] ?? false) === true,
            TeamQuestionTools::NAME => ($out['answered'] ?? false) === true,
            // Un caso (0.93.0): lo abrió, lo dejó listo para que la persona lo confirme, le sumó algo o le contó en qué va.
            CaseAgentTools::OPEN, CaseAgentTools::MINE, CaseAgentTools::ADD => ($out['needs_confirmation'] ?? false) === true || CaseAgentTools::gaveOne($tool, $out),
            default => false,
        };
    }

    /**
     * No respondió la tienda o una acción del negocio, no había espacio en la agenda, o falta que la persona compruebe quién es en el
     * chat de la web (0.90.0): eso no se arregla contestando una pregunta.
     *
     * @param  array<string, mixed>  $out
     */
    private static function notItsFault(string $tool, array $out): bool
    {
        return match (true) {
            ($out['needs_identity'] ?? false) === true => true,
            // Espera el permiso del equipo, o el equipo ya dijo que no, o pasó el chat (0.90.0): no es algo que no supo hacer.
            ($out['approval'] ?? $out['denied'] ?? $out['handoff'] ?? false) === true => true,
            str_starts_with($tool, AgentAction::TOOL_PREFIX) => ($out['ok'] ?? null) === false && isset($out['error']),
            $tool === 'get_order_status' => ($out['checked'] ?? true) === false,
            $tool === 'offer_appointment_slots' => FrictionSlots::full($out),
            $tool === 'reschedule_appointment' => ($out['available'] ?? true) === false,
            default => false,
        };
    }
}
