<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;

/**
 * La herramienta de otra app tal como la prendió una persona (0.90.0, docs/diseno/conexiones-abiertas.md §4): lo que vio y aprobó (`seen`,
 * `ToolCatalog`), cómo se llama cada dato para su cliente (`labels`) y **quién lo pone** (`fill`). Es lo que hay en `AgentAction::$request` de una
 * acción `mcp`; siempre se lee con esto.
 *
 * Quién pone cada dato: el agente, con lo que se hable en el chat; la ficha de quien escribe (`phone`, `email`, `name`), que el agente no conoce ni
 * puede cambiar: así nadie consulta con el correo de otro; o siempre lo mismo (`fixed`), que la IA ni ve.
 */
final class AppTool
{
    public const FILLS = ['phone', 'email', 'name', 'fixed'];

    private const CONTACT = ['phone' => 'contacto.telefono', 'email' => 'contacto.correo', 'name' => 'contacto.nombre'];

    /**
     * @param  array<string, mixed>  $seen
     * @param  list<array<string, mixed>>  $fields  con el nombre que les puso el negocio
     * @param  array<string, string>  $labels
     * @param  array<string, array{from: string, value?: mixed}>  $fill
     * @param  array{at: string, rows: list<array<string, mixed>>, name: string|null}|null  $change
     */
    private function __construct(
        public readonly string $name,
        public readonly string $appName,
        public readonly string $service,
        public readonly string $auth,
        public readonly array $seen,
        public readonly array $fields,
        public readonly array $labels,
        public readonly array $fill,
        public readonly ?array $change,
    ) {}

    public static function of(AgentAction $action): self
    {
        $r = (array) $action->request;
        $app = (array) ($r['app'] ?? []);
        $seen = (array) ($r['seen'] ?? []);
        $labels = array_filter((array) ($r['labels'] ?? []), 'is_string');
        $fields = array_map(fn (array $f): array => isset($labels[$f['key']]) ? ['label' => $labels[$f['key']]] + $f : $f, array_values((array) ($seen['fields'] ?? [])));

        return new self((string) ($r['tool'] ?? ''), (string) ($app['name'] ?? __('Otra app')), (string) ($app['service'] ?? 'other'), (string) ($app['auth'] ?? 'none'), $seen, $fields, $labels,
            array_filter((array) ($r['fill'] ?? []), fn (mixed $f): bool => is_array($f) && in_array($f['from'] ?? null, self::FILLS, true)), is_array($r['change'] ?? null) ? $r['change'] : null);
    }

    /**
     * Los datos que se le piden a la IA. El que sale de la ficha queda a la mano por si la ficha no lo tiene.
     *
     * @return list<array<string, mixed>>
     */
    public function asked(): array
    {
        $out = [];
        foreach ($this->fields as $f) {
            $from = $this->fill[$f['key']]['from'] ?? null;
            if ($from !== 'fixed') {
                $out[] = $from === null ? $f : ['required' => false, 'note' => 'Lo pone la app con la ficha de este cliente: déjalo vacío y no se lo pidas. Escríbelo solo si te dicen que falta y el cliente te lo da'] + $f;
            }
        }

        return $out;
    }

    /**
     * Todo lo que se le va a mandar a la app: lo que dijo la IA, lo de la ficha (que manda sobre lo que diga la IA) y lo que siempre es igual.
     *
     * @return array<string, mixed>
     */
    public function complete(ActionCall $call): array
    {
        $out = [];
        foreach ($this->fields as $f) {
            $key = $f['key'];
            $fill = $this->fill[$key] ?? null;
            $value = $call->values[$key] ?? null;
            if ($fill !== null && $fill['from'] === 'fixed') {
                $value = $fill['value'] ?? null;
            } elseif ($fill !== null) {
                [$own] = ToolFields::values([['required' => false] + $f], [$key => $call->vars[self::CONTACT[$fill['from']]] ?? null]);
                $value = $own[$key] ?? $value;
            }
            if ($value !== null) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** El dato que la app pide y la ficha no tiene, por su nombre. El agente se lo pide a la persona. */
    public function lacks(ActionCall $call): ?string
    {
        $values = $this->complete($call);
        foreach ($this->fields as $f) {
            if ($f['required'] && $f['type'] !== 'const' && ! ($f['nullable'] ?? false) && ! array_key_exists($f['key'], $values)) {
                return $f['label'];
            }
        }

        return null;
    }

    /**
     * Los datos que ve quien confirma: sin los que siempre son iguales, que solo le dicen algo al negocio.
     *
     * @return list<array<string, mixed>>
     */
    public function shown(): array
    {
        return array_values(array_filter($this->fields, fn (array $f): bool => ($this->fill[$f['key']]['from'] ?? null) !== 'fixed'));
    }

    /**
     * Quién conviene que ponga cada dato, según cómo se llama. Es una propuesta: la persona la ve y la cambia.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, array{from: string}>
     */
    public static function proposedFill(array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            $key = trim((string) preg_replace('/[^a-z]+/', '_', strtolower((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', '_', $f['key']))), '_');
            $from = $f['type'] !== 'string' ? null : match (true) {
                preg_match('/^(?:(?:customer|client|contact|user|lead|cliente|contacto|numero_de|numero)_)?(?:phone|phone_number|mobile|mobile_phone|cell|cellphone|cell_phone|telefono|celular|whatsapp|whatsapp_number)(?:_(?:cliente|contacto|del_cliente|del_contacto))?$/', $key) === 1 => 'phone',
                preg_match('/^(?:(?:customer|client|contact|user|lead|cliente|contacto)_)?(?:email|e_mail|email_address|mail|correo|correo_electronico)(?:_(?:cliente|contacto|del_cliente|del_contacto))?$/', $key) === 1 => 'email',
                preg_match('/^(?:(?:customer|client|contact|lead)_(?:full_)?name|full_name|nombre_(?:completo|cliente|contacto|del_cliente|del_contacto)|nombre_y_apellido)$/', $key) === 1 => 'name',
                default => null,
            };
            if ($from !== null) {
                $out[$f['key']] = ['from' => $from];
            }
        }

        return $out;
    }
}
