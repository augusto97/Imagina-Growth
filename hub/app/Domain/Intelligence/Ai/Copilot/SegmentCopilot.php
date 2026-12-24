<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Copilot;

use App\Domain\Commerce\Models\ProductCategory;
use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Copilot\Support\CopilotFailed;
use App\Domain\Intelligence\Ai\Copilot\Support\CopilotPrompts;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\AiResult;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Segments\Definition\DefinitionValidator;
use App\Domain\Segments\Definition\InvalidDefinition;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * «Descríbelo con tus palabras» (0.33.0, revisión de módulos K15): la descripción del dueño se vuelve el árbol de un
 * grupo que el constructor muestra para revisarlo antes de guardar; nunca se guarda solo. Misma función de IA que el
 * copiloto (`copilot`), las condiciones de `CopilotPrompts::SEGMENT_GUIDE` y las de los chats, el árbol revisado con
 * `DefinitionValidator` y las categorías solo de este espacio de trabajo (las de la lista que recibe el modelo). Un
 * árbol inválido se corrige una vez; si sigue mal, `CopilotFailed`.
 */
final class SegmentCopilot
{
    /** Categorías que se le pasan al modelo: primero las que se parecen a lo que escribió. */
    public const MAX_CATEGORIES = 80;

    public const NAME_MAX = 80;

    public const LEFT_OUT_MAX = 3;

    public function __construct(
        private readonly AiGateway $ai,
        private readonly DefinitionValidator $definitions,
    ) {}

    /**
     * Debe correr dentro del espacio de trabajo (`CurrentWorkspace::run` o la petición).
     *
     * @return array{name: string, definition: array<string, mixed>, left_out: list<string>}
     *
     * @throws AiUnavailable si la IA no está disponible (el constructor sigue funcionando a mano)
     * @throws CopilotFailed si no hubo un grupo válido tras la corrección
     */
    public function describe(Workspace $workspace, string $text): array
    {
        $categories = $this->categories($text);
        $request = new AiRequest($workspace->id, 'copilot',
            CopilotPrompts::SEGMENT_FROM_TEXT."\n\n".CopilotPrompts::SEGMENT_GUIDE."\n".CopilotPrompts::SEGMENT_CHAT_GUIDE,
            [['role' => 'user', 'content' => $this->context($workspace, $text, $categories)]], self::schema());
        $result = $this->call($request);
        [$group, $problems] = $this->check((array) $result->json, $text, $categories);
        if ($problems !== []) {
            $result = $this->call($request->followUp((string) json_encode($result->json, JSON_UNESCAPED_UNICODE),
                "El grupo no es válido:\n- ".implode("\n- ", $problems)."\nCorrígelo y devuélvelo completo otra vez."));
            [$group, $problems] = $this->check((array) $result->json, $text, $categories);
            if ($problems !== []) {
                throw new CopilotFailed(__('No logramos armar el grupo con esa descripción. Prueba con algo más concreto o ármalo con las condiciones.'), ['definition' => $problems]);
            }
        }
        if ($group['definition']['conditions'] === []) {
            throw new CopilotFailed(__('Eso no se puede armar con las condiciones que hay. Ármalo con las condiciones o descríbelo de otra forma.'),
                ['left_out' => $group['left_out']]);
        }

        return $group;
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['name', 'definition_json', 'left_out'], 'properties' => [
            'name' => ['type' => 'string'],
            'definition_json' => ['type' => 'string'],
            'left_out' => ['type' => 'array', 'items' => ['type' => 'string']],
        ]];
    }

    private function call(AiRequest $request): AiResult
    {
        $result = $this->ai->generate($request);
        if ($result->refused()) {
            throw new AiUnavailable('refusal', __('El modelo no quiso armar este grupo.'));
        }
        if (! is_array($result->json) || $result->json === []) {
            throw new CopilotFailed(__('La IA no devolvió un grupo. Intenta de nuevo con una descripción más concreta.'));
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, string>  $categories  ID externo → nombre
     * @return array{0: array{name: string, definition: array<string, mixed>, left_out: list<string>}, 1: list<string>}
     */
    private function check(array $raw, string $text, array $categories): array
    {
        $problems = [];
        $definition = ['op' => 'and', 'conditions' => []];
        $decoded = is_string($raw['definition_json'] ?? null) ? json_decode($raw['definition_json'], true) : null;
        if (! is_array($decoded)) {
            $problems[] = 'definition_json no es un JSON válido.';
        } elseif (($decoded['conditions'] ?? null) === []) {
            // Nada se pudo armar: lo dice left_out y `describe` responde con eso.
        } else {
            try {
                $definition = $this->definitions->validate($decoded);
            } catch (InvalidDefinition $e) {
                foreach ($e->errors as $path => $message) {
                    $problems[] = ($path !== '' ? "{$path}: " : '').$message;
                }
            }
        }
        foreach (self::purchaseIds($definition) as [$scope, $ids]) {
            if ($scope === 'category') {
                $unknown = array_values(array_diff($ids, array_map('strval', array_keys($categories))));
                if ($unknown !== []) {
                    $problems[] = 'Estas categorías no están en la lista: '.implode(', ', $unknown).'. Usa solo IDs de `categorias`.';
                }
            } elseif ($scope !== 'any') {
                $problems[] = "No uses compras por {$scope}: no tienes esa lista. Usa una categoría de `categorias` o dilo en left_out.";
            }
        }
        $name = trim((string) ($raw['name'] ?? ''));
        $leftOut = array_values(array_slice(array_filter(array_map(
            fn ($line) => is_string($line) ? mb_substr(trim($line), 0, 160) : '',
            is_array($raw['left_out'] ?? null) ? $raw['left_out'] : [],
        ), fn (string $line) => $line !== ''), 0, self::LEFT_OUT_MAX));

        return [[
            'name' => mb_substr($name !== '' ? $name : trim($text), 0, self::NAME_MAX),
            'definition' => $definition,
            'left_out' => $leftOut,
        ], $problems];
    }

    /**
     * Los alcances y los IDs de las condiciones de compra del árbol, también dentro de los grupos.
     *
     * @param  array<string, mixed>  $node
     * @return list<array{0: string, 1: list<string>}>
     */
    private static function purchaseIds(array $node): array
    {
        $out = [];
        foreach ((array) ($node['conditions'] ?? []) as $child) {
            if (! is_array($child)) {
                continue;
            }
            if (isset($child['conditions'])) {
                array_push($out, ...self::purchaseIds($child));
            } elseif (($child['type'] ?? null) === 'purchase' && isset($child['scope'])) {
                $out[] = [(string) $child['scope'], array_values(array_map('strval', (array) ($child['ids'] ?? [])))];
            }
        }

        return $out;
    }

    /**
     * Categorías del catálogo para el modelo: las que se parecen a una palabra de la descripción y después las demás.
     *
     * @return array<string, string>
     */
    private function categories(string $text): array
    {
        $words = array_slice(array_values(array_unique(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [],
            fn (string $w) => mb_strlen($w) >= 4,
        ))), 0, 8);
        $base = fn () => ProductCategory::query()->whereNull('deleted_at');
        $matched = $words === [] ? collect() : $base()
            ->where(function ($q) use ($words) {
                foreach ($words as $word) {
                    $q->orWhere('name', 'like', '%'.addcslashes(mb_substr($word, 0, 6), '%_\\').'%');
                }
            })
            ->orderBy('name')->limit(self::MAX_CATEGORIES)->get(['external_id', 'name']);
        $rest = $base()->whereNotIn('external_id', $matched->pluck('external_id')->all())
            ->orderBy('name')->limit(max(0, self::MAX_CATEGORIES - $matched->count()))->get(['external_id', 'name']);
        $out = [];
        foreach ($matched->concat($rest) as $category) {
            $out[(string) $category->getAttribute('external_id')] = (string) $category->getAttribute('name');
        }

        return $out;
    }

    /** @param array<string, string> $categories */
    private function context(Workspace $workspace, string $text, array $categories): string
    {
        $tz = $workspace->timezone ?: 'America/Bogota';

        return (string) json_encode([
            'pedido' => $text,
            'hoy' => CarbonImmutable::now($tz)->toDateString(),
            'negocio' => ['pais' => $workspace->country ?: 'CO', 'moneda' => $workspace->currency ?: 'COP'],
            'categorias' => array_map(fn ($id, $name) => ['id' => (string) $id, 'nombre' => $name], array_keys($categories), $categories),
            // Cómo termina un chat en este negocio (0.88.0): «los que dijeron que estaba muy caro».
            'resultados' => array_map(fn (array $o) => ['id' => $o['key'], 'nombre' => $o['name']], CloseOutcomes::active($workspace)),
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
