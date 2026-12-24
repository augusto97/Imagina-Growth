<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Cases\Chat\CaseAgentTools;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\ContactMemory;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Ids\PrefixedId;

/**
 * «En qué se basó» (0.87.0, inteligencia.md §6.25): lo que usó la IA para escribir una respuesta, como una lista corta de hechos con
 * nombre: leyó «Envíos a otras ciudades», buscó «tenis rojos» en la tienda (3), consultó el pedido 10683, siguió el procedimiento
 * «Cambios», recordaba dos datos, el equipo le pidió algo. Quien ve el chat lo ve; las palabras las pone el panel.
 *
 * **Lo que nunca lleva:** lo que devolvió una herramienta (precios, estados, puntos, datos del sistema), una clave interna, el texto de
 * una fuente ni lo que respondió la persona en un formulario. Solo nombres y cantidades, sin correos ni teléfonos (PiiScrubber). Una
 * herramienta que esta clase no conoce no se muestra: al agregar una, se nombra en `call()` (con su frase en el panel) o en `QUIET`.
 *
 * De lo que recordaba de la persona guarda una huella por dato, no el dato: al mostrarlo se busca en lo que recuerda hoy
 * (`ContactMemory::keyed`), así lo que alguien le hizo olvidar no vuelve a aparecer aquí.
 */
final class ReplyBasis
{
    /** Cuántas cosas se guardan de una respuesta, sin contar lo que recordaba. */
    public const MAX_ITEMS = 12;

    /** Lo que hace por dentro (ordenar el chat, avisar, pasarlo) o lo que ya se muestra por otro lado: no es en lo que se basó. */
    public const QUIET = ['open_procedure', 'transfer_to_agent', 'handoff_to_human', 'request_review', 'notify_team', 'add_label', 'save_contact_field', 'add_note', 'close_conversation',
        'move_lead_stage', 'list_quote_calculators', 'book_appointment'];

    private const NAME_MAX = 120;

    /** Cuántas fichas de producto se nombran en una consulta y cuántas notas del equipo, como mucho. */
    private const EACH_MAX = 3;

    /**
     * Lo que usó un turno que respondió la IA.
     *
     * @param  list<array<string, mixed>>  $calls  las herramientas que llamó, con lo que devolvieron
     * @param  int  $rules  cuántas reglas aprendidas tuvo en cuenta
     * @return array{items: list<array<string, mixed>>, memory: list<string>, base: array{profile: bool, instructions: bool, rules: int}}
     */
    public static function of(AgentRun $run, array $calls, int $rules): array
    {
        $items = [$run->followUpPlan !== null ? self::item('follow_up') : null];
        foreach ($run->knowledgeSources as $id => $title) {
            $items[] = self::named('source', $title, ['id' => $id]);
        }
        array_push($items, ...self::consulted($run->workspace->id, $calls));
        foreach ($run->openedProcedures as $procedure) {
            $items[] = self::named('procedure', $procedure['name'], ['id' => $procedure['id']]);
        }
        foreach (array_slice($run->chatInstructions, -self::EACH_MAX) as $text) {
            $items[] = self::named('team', $text);
        }
        // El aviso que tenía puesto al responder (0.93.0): por qué dijo «hoy cerramos a las 3».
        foreach ($run->moments as $moment) {
            $items[] = self::named('moment', $moment['text']);
        }
        $items[] = $run->formAnswers !== [] ? self::item('forms') : null;
        $items[] = $run->catalogOrder !== null ? self::item('catalog_order') : null;
        $items[] = $run->mediaFacts !== [] || $run->productPhoto !== null ? self::item('media') : null;
        $items[] = $run->ad !== null ? self::item('ad') : null;

        return [
            'items' => self::unique($items),
            'memory' => $run->memory['keys'] ?? [],
            'base' => ['profile' => $run->settings->profileTexts() !== [], 'instructions' => trim($run->settings->instructionsText()) !== '', 'rules' => $rules],
        ];
    }

    /**
     * Lo que se guardó de un turno. De los de antes de la 0.87.0 se arma con lo que ya guardaban (las fuentes, los procedimientos y las
     * herramientas), sin lo que recordaba ni lo que le pidió el equipo.
     *
     * @return array{items: list<array<string, mixed>>, memory: list<string>, base: array{profile: bool, instructions: bool, rules: int}|null}
     */
    public static function saved(AgentTurn $turn): array
    {
        if ($turn->basis !== null) {
            return $turn->basis;
        }
        $validation = (array) ($turn->validation ?? []);
        $items = [];
        foreach ((array) ($validation['sources'] ?? []) as $source) {
            $items[] = is_array($source) ? self::named('source', $source['title'] ?? null, ['id' => (string) ($source['id'] ?? '')]) : null;
        }
        $calls = array_map(fn (array $c): array => ['output' => is_string($c['output'] ?? null) ? json_decode($c['output'], true) : null] + $c, $turn->tool_calls ?? []);
        array_push($items, ...self::consulted($turn->workspace_id, $calls));
        foreach ((array) ($validation['procedures'] ?? []) as $procedure) {
            $items[] = is_array($procedure) ? self::named('procedure', $procedure['name'] ?? null, ['id' => (string) ($procedure['id'] ?? '')]) : null;
        }

        return ['items' => self::unique($items), 'memory' => [], 'base' => null];
    }

    /**
     * Lo que ve una persona en el chat. Una fuente o un procedimiento que ya no existe lo dice (`gone`), y solo lleva su `id` (el enlace)
     * para quien administra el agente. De lo que recordaba, lo que todavía recuerda; de lo que ya no guarda, cuántas cosas eran.
     *
     * @return array{items: list<array<string, mixed>>, memory: array{facts: list<string>, forgotten: int}, base: array{profile: bool, instructions: bool, rules: int}|null}
     */
    public static function shown(AgentTurn $turn, bool $links): array
    {
        $saved = self::saved($turn);
        $ids = array_filter(array_column($saved['items'], 'id'), is_string(...));
        $there = [];
        foreach ([KnowledgeSource::class, AgentProcedure::class] as $model) {
            $keys = array_values(array_filter(array_map(fn (string $id): ?string => PrefixedId::decode($model::ID_PREFIX, $id), $ids)));
            foreach ($keys === [] ? [] : $model::query()->where('workspace_id', $turn->workspace_id)->whereIn('id', $keys)->pluck('id') as $id) {
                $there[PrefixedId::encode($model::ID_PREFIX, (string) $id)] = true;
            }
        }
        $items = array_map(function (array $item) use ($there, $links): array {
            $id = $item['id'] ?? null;
            unset($item['id']);

            return $id === null ? $item : $item + (isset($there[$id]) ? ($links ? ['id' => $id] : []) : ['gone' => true]);
        }, $saved['items']);

        return ['items' => $items, 'memory' => self::remembered($turn, $saved['memory']), 'base' => $saved['base']];
    }

    /**
     * @param  list<string>  $keys  las huellas de lo que recordaba al responder
     * @return array{facts: list<string>, forgotten: int}
     */
    private static function remembered(AgentTurn $turn, array $keys): array
    {
        if ($keys === [] || $turn->conversation_id === null) {
            return ['facts' => [], 'forgotten' => 0];
        }
        $contact = Conversation::query()->where('workspace_id', $turn->workspace_id)->whereKey($turn->conversation_id)->value('contact_id');
        $memory = $contact !== null ? ContactMemory::query()->where('workspace_id', $turn->workspace_id)->where('contact_id', AgentMemory::ownerId((string) $contact))->first() : null;
        $facts = array_values(array_intersect_key($memory?->keyed() ?? [], array_flip($keys)));

        return ['facts' => $facts, 'forgotten' => count($keys) - count($facts)];
    }

    /** ¿Es un mensaje fijo (pasó el chat sin llamar a la IA, no pudo leer un audio…)? No se basó en nada. */
    public static function fixed(AgentTurn $turn): bool
    {
        return $turn->basis === null && $turn->tokens_in === 0 && ($turn->tool_calls ?? []) === [];
    }

    /**
     * Lo que consultó o hizo con las herramientas, en orden.
     *
     * @param  list<array<string, mixed>>  $calls
     * @return list<array<string, mixed>|null>
     */
    private static function consulted(string $workspaceId, array $calls): array
    {
        $keys = [];
        foreach ($calls as $call) {
            if (str_starts_with((string) ($call['name'] ?? ''), AgentAction::TOOL_PREFIX)) {
                $keys[] = substr((string) $call['name'], strlen(AgentAction::TOOL_PREFIX));
            }
        }
        /** @var array<string, string> $systems la clave de cada acción propia → cómo la llamó el negocio */
        $systems = $keys === [] ? [] : AgentAction::query()->where('workspace_id', $workspaceId)->whereIn('key', array_unique($keys))->pluck('name', 'key')->all();
        $items = [];
        foreach ($calls as $call) {
            $out = is_array($call['output'] ?? null) ? $call['output'] : null;
            array_push($items, ...self::call((string) ($call['name'] ?? ''), (array) ($call['input'] ?? []), $out, ($call['error'] ?? null) !== null, $systems));
        }

        return $items;
    }

    /**
     * Una herramienta en sus palabras. `$out` es null si no se sabe qué devolvió (falló, o es un turno de antes con el resultado cortado).
     *
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>|null  $out
     * @param  array<string, string>  $systems
     * @return list<array<string, mixed>|null>
     */
    private static function call(string $tool, array $in, ?array $out, bool $failed, array $systems): array
    {
        $down = $failed ? ['state' => 'failed'] : [];
        $done = ($out['ok'] ?? false) === true;
        // En el chat de la web todavía no sabía quién era (0.90.0, `IdentityGate`): no consultó nada, le pidió comprobarlo.
        if (($out['needs_identity'] ?? false) === true) {
            return [self::item('identity', ['state' => 'missing'])];
        }
        $names = fn (string $list): array => array_values(array_filter(array_map(fn (mixed $row): string => is_array($row) ? (string) ($row['name'] ?? '') : '', (array) ($out[$list] ?? []))));
        if (str_starts_with($tool, AgentAction::TOOL_PREFIX)) {
            $state = match (true) {
                $done && ($out['found'] ?? true) === false => 'missing',   // una búsqueda que contestó y no encontró nada (0.90.0)
                $done => 'ok', isset($out['needs_confirmation']) => 'confirm', ($out['approval'] ?? false) === true => 'team', $failed || isset($out['error']) => 'failed', default => null,
            };

            // Si le faltaba un dato no llegó a consultarla.
            return $state === null ? [] : [self::named('system', $systems[substr($tool, strlen(AgentAction::TOOL_PREFIX))] ?? null, ['state' => $state])];
        }
        // Lo que ya sabía hacer, con su permiso (0.90.0): lo pidió en vez de hacerlo, o movió o canceló la cita sin preguntar.
        $own = OwnThings::TOOLS[$tool] ?? null;
        if ($own !== null) {
            $state = match (true) {
                ($out['approval'] ?? false) === true => 'team', isset($out['needs_confirmation']) => 'confirm',
                $done && in_array($own, [OwnThings::CANCEL, OwnThings::MOVE], true) && isset($out['values']) => 'ok', default => null,
            };
            if ($state !== null) {
                return [self::named('own', OwnThings::name($own), ['state' => $state])];
            }
        }

        return match ($tool) {
            'search_knowledge' => ($out['found'] ?? true) === false ? [self::named('not_found', $in['query'] ?? null)] : [],
            'search_products' => [self::maybeNamed('search', $in['query'] ?? null, $down + ($out !== null ? ['count' => count((array) ($out['products'] ?? []))] : []))],
            'get_product' => $names('products') !== []
                ? array_map(fn (string $name): ?array => self::named('product', $name), array_slice($names('products'), 0, self::EACH_MAX))
                : [self::named('product', $in['search'] ?? null, $down + ($out !== null ? ['state' => 'missing'] : []))],
            'send_product_photos' => [self::named('photos', implode(', ', $names('queued')), ['count' => count($names('queued'))])],
            'get_order_status' => [self::order('order', $out['order_number'] ?? $in['order_number'] ?? null, match (true) {
                $failed || ($out['checked'] ?? true) === false => ['state' => 'failed'],
                ($out['found'] ?? true) === false => ['state' => 'missing'],
                default => [],
            })],
            'request_order_change' => [($out['asked'] ?? false) === true ? self::order('order_change', $out['order_number'] ?? null) : null],
            'create_checkout_link' => [$done ? self::named('cart', implode(', ', $names('items'))) : null],
            'get_loyalty_balance' => [($out['available'] ?? false) === true ? self::item('points') : null],
            'list_booking_services' => [self::item('services')],
            'offer_appointment_slots', 'reschedule_appointment' => [self::named('slots', $out['service'] ?? null, ($out['available'] ?? true) === false ? ['state' => 'missing'] : [])],
            'my_appointments' => [self::item('appointments')],
            'cancel_appointment' => [self::named('appointment_cancelled', $out['service'] ?? null)],
            'pay_appointment_balance' => [$done ? self::maybeNamed('balance', $out['service'] ?? null) : null],
            'my_packages' => [self::item('packages')],
            'list_packages' => [self::item('packages_for_sale')],
            'send_package_link' => [$done ? self::named('package_link', $out['name'] ?? null) : null],
            'calculate_quote' => [$done ? self::named('quote', $out['calculator'] ?? null) : null],
            // Cotizar (0.92.0): la que armó, y las que ya tiene la persona.
            'prepare_quote' => [$done ? self::item(($out['already_sent'] ?? false) === true ? 'sales_quotes' : 'sales_quote') : null],
            'my_quotes' => [self::item('sales_quotes')],
            // Los casos (0.93.0): el que abrió, los que ya tiene la persona y lo que le sumó a uno.
            'open_case' => [CaseAgentTools::gaveOne($tool, (array) $out) ? self::maybeNamed($done ? 'case' : 'cases', $out['number'] ?? null) : null],
            'my_cases' => [self::item('cases')],
            'add_to_case' => [$done ? self::maybeNamed('case_added', $out['number'] ?? null) : null],
            // El cobro de un producto que el equipo ya le había mandado (0.95.0) también es un cobro; lo que se pide cada vez, arriba.
            'send_charge', 'prepare_product_charge' => [$done ? self::named('charge', $out['concept'] ?? null) : null],
            'get_qualification', 'save_qualification_answer' => [self::item('qualification')],
            // Las de la misma versión: qué opinan los compradores, el archivo que mandó, lo que le preguntó al equipo y de qué quedó de avisar.
            'read_reviews' => [self::maybeNamed('reviews', $out['product'] ?? null, $down + (($out['found'] ?? true) === false ? ['state' => 'missing'] : []))],
            'send_file' => [$done ? self::named('file', $out['file'] ?? null) : null],
            'ask_team' => [match (true) {
                ($out['asked'] ?? false) === true => self::named('asked_team', $in['question'] ?? null),
                ($out['answered'] ?? false) === true => self::named('team_answer', $in['question'] ?? null),
                default => null,
            }],
            'check_identity' => [($out['verified'] ?? false) === true ? self::item('identity') : null],
            'check_later' => [($out['scheduled'] ?? false) === true ? self::order('later', $in['order_number'] ?? null) : null],
            // Con lo que vuelve al chat sin que lo consulte: lo que contestó el equipo y la novedad de un pedido.
            'team_answer' => [self::named(($in['approval'] ?? false) === true ? 'team_decision' : 'team_answer', $in['question'] ?? null)],
            'order_update' => [self::order('order', $in['order_number'] ?? null)],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function item(string $kind, array $extra = []): array
    {
        return ['kind' => $kind] + $extra;
    }

    /**
     * Algo con nombre; sin nombre no se sabe qué fue y no se muestra.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>|null
     */
    private static function named(string $kind, mixed $name, array $extra = []): ?array
    {
        $item = self::maybeNamed($kind, $name, $extra);

        return isset($item['name']) ? $item : null;
    }

    /**
     * Algo que también se entiende sin nombre («Miró los productos de tu tienda»).
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function maybeNamed(string $kind, mixed $name, array $extra = []): array
    {
        $text = is_scalar($name) ? (string) PiiScrubber::scrub(UntrustedText::said((string) $name, self::NAME_MAX + 1)) : '';
        if ($text === '') {
            return self::item($kind, $extra);
        }

        return self::item($kind, ['name' => mb_strlen($text) > self::NAME_MAX ? rtrim(mb_substr($text, 0, self::NAME_MAX - 1)).'…' : $text] + $extra);
    }

    /**
     * Un pedido por su número: letras, números y guiones.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>|null
     */
    private static function order(string $kind, mixed $number, array $extra = []): ?array
    {
        $number = is_scalar($number) ? mb_substr((string) preg_replace('/[^\p{L}\p{N}\-]+/u', '', (string) $number), 0, 24) : '';

        return $number !== '' ? self::item($kind, ['name' => $number] + $extra) : null;
    }

    /**
     * Sin repetir lo mismo (vale lo último que supo) y con un tope.
     *
     * @param  list<array<string, mixed>|null>  $items
     * @return list<array<string, mixed>>
     */
    private static function unique(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if ($item !== null) {
                $out[$item['kind'].'|'.mb_strtolower((string) ($item['name'] ?? ''))] = $item;
            }
        }

        return array_slice(array_values($out), 0, self::MAX_ITEMS);
    }
}
