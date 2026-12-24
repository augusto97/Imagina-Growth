<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Procedimientos que redacta la IA (0.17.0, función `agent_procedure_draft`, grupo `main`; inteligencia.md §6.14):
 *
 * - «Convertir en procedimiento» (`fromChat`): lo que hizo el equipo en un chat, como procedimiento.
 * - «Sugerir procedimientos desde mis chats» (`suggest`, en cola con `Jobs\SuggestAgentProcedures`): las situaciones que
 *   se repiten en los chats atendidos de los últimos `igr-ai.procedures.suggest_days` días.
 *
 * Sin datos personales: los chats van sin correos ni teléfonos (`PiiScrubber`) y sin el nombre del contacto; lo que la
 * IA no sabe con certeza (días, montos, cuentas) queda entre [corchetes] para que el dueño lo complete. Cada cifra debe
 * estar en los chats o en la ficha (`NumberValidator`); si no, esa propuesta se descarta. Todo llega apagado y sin
 * revisar a «Por revisar»: nada se activa sin que el dueño lo apruebe.
 */
final class DraftAgentProcedure
{
    public const FEATURE = 'agent_procedure_draft';

    /** Hasta cuántos caracteres de cada chat lee al sugerir desde varios. */
    private const CHAT_CHARS = 2500;

    public function __construct(
        private readonly AiGateway $ai,
        private readonly NumberValidator $numbers,
        private readonly SaveAgentProcedure $save,
    ) {}

    public function fromChat(Workspace $workspace, Conversation $conversation, ?string $userId): AgentProcedure
    {
        $transcript = $this->transcript($conversation, (int) config('igr-ai.procedures.chat_messages', 40), 8000);
        if ($transcript === '') {
            throw ValidationException::withMessages(['conversation' => __('Este chat todavía no tiene mensajes para sacar un procedimiento.')]);
        }
        $drafts = $this->ask($workspace, [$transcript], 1);
        if ($drafts === null) {
            throw ValidationException::withMessages(['conversation' => __('La IA no está disponible ahora. Inténtalo en un rato.')]);
        }
        if ($drafts === []) {
            throw ValidationException::withMessages(['conversation' => __('No encontramos en este chat un procedimiento claro para el agente.')]);
        }

        return $this->store($workspace, $drafts[0], $userId);
    }

    /**
     * Las propuestas desde los chats atendidos: cuántas quedaron en «Por revisar», o null si la IA no respondió.
     */
    public function suggest(Workspace $workspace, ?string $userId): ?int
    {
        $since = now()->subDays((int) config('igr-ai.procedures.suggest_days', 30));
        $ids = Message::query()->where('workspace_id', $workspace->id)->where('direction', 'out')->where('source_type', 'inbox')
            ->where('created_at', '>=', $since)->whereNotNull('conversation_id')
            ->selectRaw('conversation_id, count(*) as n')->groupBy('conversation_id')->orderByDesc('n')
            ->limit((int) config('igr-ai.procedures.suggest_chats', 25) * 2)->pluck('conversation_id')->all();
        $transcripts = [];
        foreach (Conversation::query()->whereIn('id', $ids)->get() as $conversation) {
            $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
            if ($contact !== null && ! ContactRelationship::contactIsBusiness($contact)) {
                continue;
            }
            $text = $this->transcript($conversation, 30, self::CHAT_CHARS);
            if ($text !== '' && count($transcripts) < (int) config('igr-ai.procedures.suggest_chats', 25)) {
                $transcripts[] = $text;
            }
        }
        if ($transcripts === []) {
            return 0;
        }
        $drafts = $this->ask($workspace, $transcripts, (int) config('igr-ai.procedures.suggest_max', 5));
        if ($drafts === null) {
            return null;
        }
        $saved = 0;
        foreach ($drafts as $draft) {
            try {
                $this->store($workspace, $draft, $userId);
                $saved++;
            } catch (ValidationException) {
                break; // el tope de procedimientos
            }
        }

        return $saved;
    }

    /**
     * El chat en texto, sin datos personales: «Cliente:» y «Negocio:» (el equipo o la IA), del más viejo al más nuevo.
     */
    public function transcript(Conversation $conversation, int $messages, int $chars): string
    {
        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        $names = array_values(array_filter(array_map(fn ($n) => trim((string) $n), [$contact?->first_name, $contact?->last_name]), fn (string $n) => mb_strlen($n) >= 3));
        $rows = Message::query()->where('conversation_id', $conversation->id)->whereIn('source_type', ['inbox', 'business_app'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit($messages)->get()->reverse();
        $lines = [];
        foreach ($rows as $m) {
            $text = trim(SharedContent::forAi((array) $m->payload));
            if ($text === '') {
                continue;
            }
            $text = (string) PiiScrubber::scrub($text);
            foreach ($names as $name) {
                $text = (string) preg_replace('/\b'.preg_quote($name, '/').'\b/iu', '[cliente]', $text);
            }
            $lines[] = ($m->direction === 'in' ? 'Cliente: ' : 'Negocio: ').mb_substr($text, 0, 600);
        }
        $out = implode("\n", $lines);

        return mb_strlen($out) > $chars ? mb_substr($out, -$chars) : $out;
    }

    /**
     * @param  list<string>  $transcripts
     * @return list<array{name: string, key: string, trigger: string, steps: string, cautions: string, handoff: string, example: string, tools: list<string>}>|null
     */
    private function ask(Workspace $workspace, array $transcripts, int $max): ?array
    {
        $settings = AgentSettings::current($workspace->id);
        $profile = $settings->profileTexts();
        $existing = array_map(fn (AgentProcedure $p) => $p->name.': '.$p->trigger,
            AgentProcedure::query()->where('workspace_id', $workspace->id)->where('pending_delete', false)->orderBy('position')->limit(60)->get()->all());
        $prompt = 'Negocio: '.PiiScrubber::scrub($workspace->name)."\n\n"
            .($profile !== [] ? "# Ficha del negocio\n".implode("\n", array_map(fn (string $k, string $t) => $k.': '.mb_substr((string) PiiScrubber::scrub($t), 0, 800), array_keys($profile), $profile))."\n\n" : '')
            .($existing !== [] ? "# Procedimientos que ya tiene (no los repitas)\n- ".implode("\n- ", $existing)."\n\n" : '')
            .'# Chats atendidos por el equipo ('.count($transcripts).")\n"
            .implode("\n\n---\n\n", $transcripts)
            ."\n\nEscribe hasta {$max} ".($max === 1 ? 'procedimiento' : 'procedimientos').'.';
        try {
            $result = $this->ai->generate(AiRequest::ask($workspace->id, self::FEATURE, self::system(), $prompt, self::schema()));
        } catch (AiUnavailable) {
            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $json = $result->json;
        if ($result->refused() || ! is_array($json) || ! is_array($json['procedimientos'] ?? null)) {
            return null;
        }
        $facts = [...$transcripts, ...array_values($profile)];
        $tools = SaveAgentProcedure::toolChoices();
        $out = [];
        foreach ($json['procedimientos'] as $p) {
            if (! is_array($p) || count($out) >= $max) {
                continue;
            }
            $draft = [
                'name' => self::clean($p['nombre'] ?? '', AgentProcedure::NAME_MAX),
                'key' => Str::limit(trim((string) preg_replace('/[^a-z0-9]+/', '_', Str::lower(Str::ascii((string) ($p['clave'] ?? '')))), '_'), 40, ''),
                'trigger' => self::clean($p['cuando'] ?? '', AgentProcedure::TRIGGER_MAX),
                'steps' => self::clean($p['haz'] ?? '', AgentProcedure::STEPS_MAX),
                'cautions' => self::clean($p['cuidado_con'] ?? '', AgentProcedure::CAUTIONS_MAX),
                'handoff' => self::clean($p['pasar_a_persona'] ?? '', AgentProcedure::HANDOFF_MAX),
                'example' => self::clean($p['ejemplo'] ?? '', AgentProcedure::EXAMPLE_MAX),
                'tools' => array_values(array_intersect($tools, array_map('strval', (array) ($p['herramientas'] ?? [])))),
            ];
            if ($draft['name'] === '' || $draft['trigger'] === '' || $draft['steps'] === '') {
                continue;
            }
            // Las cifras deben estar en los chats o en la ficha; lo que no, queda por fuera.
            $text = implode("\n", [$draft['trigger'], $draft['steps'], $draft['cautions'], $draft['handoff']]);
            if (! $this->numbers->exact($text, $facts)->ok()) {
                continue;
            }
            $out[] = $draft;
        }

        return $out;
    }

    /** @param  array{name: string, key: string, trigger: string, steps: string, cautions: string, handoff: string, example: string, tools: list<string>}  $draft */
    private function store(Workspace $workspace, array $draft, ?string $userId): AgentProcedure
    {
        $key = $draft['key'];
        if ($key === '' || preg_match(AgentProcedure::KEY, $key) !== 1
            || AgentProcedure::query()->where('workspace_id', $workspace->id)->where('key', $key)->exists()) {
            $key = '';
        }

        return $this->save->create($workspace, ['key' => $key] + $draft + ['status' => 'off'], 'ai', $userId, null, false);
    }

    private static function clean(mixed $value, int $max): string
    {
        return mb_substr(trim((string) PiiScrubber::scrub((string) $value)), 0, $max);
    }

    public static function system(): string
    {
        return <<<'TXT'
Escribes procedimientos para el agente con IA que atiende los chats de un negocio en LATAM. Un procedimiento dice qué hacer en una situación que se repite (devoluciones, contraentrega, agendar, cotizar, un pago por transferencia…), con lo que hizo el equipo en sus chats.

Cada procedimiento tiene:
- nombre: corto, en palabras del negocio (hasta 80 caracteres).
- clave: nombre corto en minúsculas y con guion bajo (devoluciones, cambio_talla).
- cuando: «Cuando…» en una frase: la situación en la que aplica.
- haz: los pasos numerados (1., 2., 3.…), uno por línea, como lo haría el equipo.
- cuidado_con: lo que el agente no debe hacer ni prometer en esa situación.
- pasar_a_persona: cuándo pasar el chat a una persona del equipo (o vacío).
- ejemplo: un mensaje típico de un cliente para probarlo, sin datos de nadie.
- herramientas: las que usa, de esta lista: search_products, get_product, create_checkout_link, get_order_status, request_order_change, get_loyalty_balance, list_booking_services, offer_appointment_slots, my_appointments, reschedule_appointment, cancel_appointment, book_appointment, get_qualification, save_qualification_answer, list_quote_calculators, calculate_quote, prepare_quote, open_case, my_cases, add_to_case, search_knowledge, send_file, read_reviews.

Reglas:
- Nunca escribas nombres, teléfonos, correos, direcciones, números de pedido ni otros datos de un cliente.
- Lo que no sepas con certeza (días, montos, números de cuenta, zonas, tiempos) escríbelo entre corchetes para que el dueño lo complete: [días], [número de cuenta].
- Solo usa cifras que aparezcan en los chats o en la ficha.
- Solo procedimientos que se repiten o que el equipo resolvió de una forma clara. No repitas los que ya tiene el negocio.
- Español neutro, en segunda persona dirigida al agente («Pregunta…», «Confirma…»).
TXT;
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'procedimientos' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'nombre' => ['type' => 'string'], 'clave' => ['type' => 'string'], 'cuando' => ['type' => 'string'], 'haz' => ['type' => 'string'],
                            'cuidado_con' => ['type' => 'string'], 'pasar_a_persona' => ['type' => 'string'], 'ejemplo' => ['type' => 'string'],
                            'herramientas' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                        'required' => ['nombre', 'clave', 'cuando', 'haz', 'cuidado_con', 'pasar_a_persona', 'ejemplo', 'herramientas'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['procedimientos'],
            'additionalProperties' => false,
        ];
    }
}
