<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunner;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunners;
use App\Domain\Intelligence\Ai\Agent\Runners\ShowsCall;
use App\Domain\Intelligence\Ai\Agent\Runners\ShowsRequest;
use App\Domain\Messaging\Models\Conversation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Lo que el agente quiere hacer y le toca autorizar a una persona (0.90.0, docs/diseno/conexiones-abiertas.md §5): cuál acción, con qué
 * datos y cómo se leen. Se guarda cifrado al pedir permiso (`TeamQuestion::$proposal`): «Hacerlo» usa estos datos tal cual y la IA no
 * los vuelve a escribir.
 *
 * @phpstan-type Field array{key: string, label: string, type: string, options: list<string>, value: mixed, text: string, required: bool, editable: bool, currency?: string}
 * @phpstan-type Proposal array{action: string|null, key: string, name: string, type: string, kind: string, version: string, system: string, values: array<string, mixed>, fields: list<Field>, title?: string}
 */
final class ProposedAction
{
    /** Lo que se lee en la lista, el aviso y la historia. Los datos completos están en la tarjeta. */
    private const WORDS_MAX = 600;

    /** Un dato largo se recorta al mostrarlo en una frase, no en la tarjeta. */
    private const VALUE_MAX = 120;

    /** @return Proposal */
    public static function from(ActionCall $call, ActionRunner $runner): array
    {
        $action = $call->action;

        return [
            'action' => $action->exists ? $action->id : null, 'key' => $action->key, 'name' => $action->name, 'type' => $action->type, 'kind' => $action->kind,
            'version' => (string) $action->version_hash, 'system' => $runner->system($action), 'values' => $call->values, 'fields' => self::fields($call, $runner),
        ] + ($runner instanceof ShowsRequest ? ['title' => $runner->requestTitle($call)] : []);
    }

    /**
     * Lo que la tarjeta muestra con su propia forma (0.92.0, una cotización con sus renglones), como quedó guardado; [] si basta con los datos.
     *
     * @param  array<string, mixed>  $proposal
     * @return array<string, mixed>
     */
    public static function card(array $proposal, ?Conversation $conversation = null): array
    {
        $runner = app(ActionRunners::class)->of((string) ($proposal['type'] ?? ''));
        $action = (new AgentAction)->forceFill(['key' => (string) ($proposal['key'] ?? ''), 'type' => (string) ($proposal['type'] ?? '')]);

        return $runner instanceof ShowsRequest ? $runner->requestCard(ActionCall::for($action, (array) ($proposal['values'] ?? []), null, $conversation)) : [];
    }

    /**
     * Los datos como se leen, en el orden en que los pide la acción. Uno anidado (una lista, un objeto) se ve pero no se cambia.
     *
     * @return list<Field>
     */
    public static function fields(ActionCall $call, ActionRunner $runner): array
    {
        return $runner instanceof ShowsCall ? $runner->fields($call) : self::asked($call->action, $runner->schema($call->action), $call->values);
    }

    /**
     * Los datos sueltos de una acción, con lo que se sabe de cada uno: lo que dijo quien la armó y, si no, su esquema.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $values
     * @return list<Field>
     */
    public static function asked(AgentAction $action, array $schema, array $values): array
    {
        $known = array_column($action->fieldList(), null, 'key');
        $properties = (array) ($schema['properties'] ?? []);
        $required = array_map('strval', (array) ($schema['required'] ?? []));
        $out = [];
        foreach (array_unique([...array_map('strval', array_keys($properties)), ...array_map('strval', array_keys($values))]) as $key) {
            $property = (array) ($properties[$key] ?? []);
            $value = $values[$key] ?? null;
            $f = $known[$key] ?? null;
            $type = $f['type'] ?? self::type($property, $value);
            $title = $property['title'] ?? null;
            $out[] = [
                'key' => $key, 'label' => $f['label'] ?? (is_string($title) && trim($title) !== '' ? trim($title) : self::humanize($key)), 'type' => $type,
                'options' => $f['options'] ?? array_values(array_map('strval', array_filter((array) ($property['enum'] ?? []), fn ($o) => $o !== null))),
                'value' => $value, 'text' => self::text($type, $value),
                // En modo estricto todos van en `required`; los opcionales son los que admiten null.
                'required' => $f['required'] ?? (in_array($key, $required, true) && ! in_array('null', (array) ($property['type'] ?? []), true)),
                'editable' => $type !== 'other',
            ];
        }

        return $out;
    }

    /**
     * «Reservar un cupo. Día: viernes, Personas: 2».
     *
     * @param  array<string, mixed>  $proposal
     */
    public static function words(array $proposal): string
    {
        $data = [];
        foreach ((array) ($proposal['fields'] ?? []) as $f) {
            if (is_array($f) && ($f['text'] ?? '') !== '') {
                $data[] = ($f['label'] ?? '').': '.Str::limit((string) $f['text'], self::VALUE_MAX, '…');
            }
        }

        return Str::limit(($proposal['name'] ?? '').($data === [] ? '' : '. '.implode(', ', $data)), self::WORDS_MAX, '…');
    }

    /**
     * Lo que cambió una persona antes de autorizar, dato por dato.
     *
     * @param  list<Field>  $before
     * @param  list<Field>  $after
     * @return list<array{key: string, label: string, from: string, to: string}>
     */
    public static function changed(array $before, array $after): array
    {
        $was = array_column($before, 'text', 'key');
        $out = [];
        foreach ($after as $f) {
            if (($was[$f['key']] ?? '') !== $f['text']) {
                $out[] = ['key' => $f['key'], 'label' => $f['label'], 'from' => (string) ($was[$f['key']] ?? ''), 'to' => $f['text']];
            }
        }

        return $out;
    }

    /**
     * «Día: antes «viernes», ahora «sábado»», para la IA y para quien lee la historia; '' si nadie cambió nada.
     *
     * @param  array<string, mixed>  $proposal
     */
    public static function changes(array $proposal): string
    {
        return implode('; ', array_map(fn (array $c): string => __(':label: antes «:from», ahora «:to»', ['label' => $c['label'] ?? '', 'from' => ($c['from'] ?? '') !== '' ? $c['from'] : __('nada'),
            'to' => ($c['to'] ?? '') !== '' ? $c['to'] : __('nada')]), array_values(array_filter((array) ($proposal['changed'] ?? []), 'is_array'))));
    }

    /**
     * La acción como está ahora y quién la hace, o por qué ya no se puede: la borraron, la apagaron o la cambiaron desde que la IA la
     * pidió. No llama a ningún sistema: lo que solo se sabe al hacerla lo dice el resultado. Lo que el agente ya sabía hacer
     * (`OwnThings`) no tiene fila: se mira cómo está para el agente de ese chat.
     *
     * @param  array<string, mixed>  $proposal
     * @return array{0: AgentAction, 1: ActionRunner, 2: null}|array{0: null, 1: null, 2: string}
     */
    public static function now(array $proposal, string $workspaceId, ?Conversation $conversation = null): array
    {
        $name = (string) ($proposal['name'] ?? '');
        $id = $proposal['action'] ?? null;
        $own = is_string($id) ? null : OwnThings::keyOf((string) ($proposal['key'] ?? ''));
        $action = match (true) {
            is_string($id) => AgentAction::query()->where('workspace_id', $workspaceId)->find($id),
            $own !== null => OwnThings::now($own, $workspaceId, $conversation) ?? (new AgentAction)->forceFill(['status' => 'draft']),
            default => null,
        };
        if ($action === null) {
            return [null, null, __('La acción «:name» ya no existe: la borraron después de que la IA la pidió.', ['name' => $name])];
        }
        if ($action->status !== 'active') {
            return [null, null, __('La acción «:name» está apagada: la IA ya no la puede hacer. Enciéndela en Agente → Acciones o toma el chat.', ['name' => $name])];
        }
        $runner = app(ActionRunners::class)->for($action);
        if ($runner === null || $action->version_hash !== ($proposal['version'] ?? null)) {
            return [null, null, __('Cambiaron la acción «:name» después de que la IA la pidió. Dile que no y, si el cliente lo sigue queriendo, la pide otra vez como está ahora.', ['name' => $name])];
        }
        $contact = $conversation?->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        $why = $runner instanceof ShowsCall ? $runner->cannot(ActionCall::for($action, (array) ($proposal['values'] ?? []), $contact, $conversation)) : null;

        return $why !== null ? [null, null, $why] : [$action, $runner, null];
    }

    /** Un valor como lo lee una persona. */
    public static function text(string $type, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (is_bool($value)) {
            return $value ? (string) __('Sí') : (string) __('No');
        }
        if ($type === 'date' && is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return rescue(fn () => CarbonImmutable::parse($value)->isoFormat('D [de] MMMM [de] YYYY'), $value, false);
        }
        if (is_array($value)) {
            return implode(', ', array_filter(array_map(fn (mixed $v): string => self::text('string', $v), $value), fn (string $v) => $v !== ''));
        }

        return trim(ActionTemplate::scalar($value));
    }

    /** @param  array<array-key, mixed>  $property */
    private static function type(array $property, mixed $value): string
    {
        $type = array_values(array_diff((array) ($property['type'] ?? []), ['null']))[0] ?? null;

        return match (true) {
            is_array($value), in_array($type, ['array', 'object'], true) => 'other',
            ($property['enum'] ?? []) !== [] => 'enum',
            $type === 'string' && ($property['format'] ?? null) === 'date' => 'date',
            in_array($type, ['number', 'integer', 'boolean'], true) => (string) $type,
            $type === null && $property === [] => 'other',
            default => 'string',
        };
    }

    /** «numero_de_personas» → «Numero de personas». */
    private static function humanize(string $key): string
    {
        return mb_ucfirst(trim((string) preg_replace('/[\s_\-.]+/u', ' ', Str::snake($key, ' '))));
    }
}
