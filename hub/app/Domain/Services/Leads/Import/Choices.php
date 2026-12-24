<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/**
 * Lo que decidió la persona sobre un embudo que va a traer (0.92.0). Nace con lo que la app propone y cambia con lo que ella elige.
 *
 * @phpstan-type Pipe array{name: string, to: string}
 * @phpstan-type Stage array{pipeline: string, name: string, to: string}
 * @phpstan-type Pair array{name: string, to: string|null}
 */
final class Choices
{
    /** El embudo no está aquí: se crea con las etapas del archivo. */
    public const NEW = 'new';

    /** Esa etapa se crea aquí. */
    public const CREATE = 'create';

    /** Eso no se trae. */
    public const SKIP = 'skip';

    /** Quien ya tiene una venta abierta aquí: se completa la que está. */
    public const COMPLETE = 'complete';

    /** O no se toca, y la del archivo no entra. */
    public const KEEP = 'keep';

    /**
     * @param  list<string>  $columns  qué es cada columna de los negocios
     * @param  list<string>  $people  y de los contactos
     * @param  string|null  $order  `dmy` o `mdy`; null si falta decirlo
     * @param  string  $currency  en qué moneda están los valores que no la dicen
     * @param  string  $country  de dónde son los teléfonos sin indicativo
     * @param  list<Pipe>  $pipelines  a qué embudo de aquí (`lpl_…`) o `new`
     * @param  list<Stage>  $stages  a qué etapa (su clave), `create` o `skip`
     * @param  list<Pair>  $statuses  `open`, `won`, `lost` o `skip`
     * @param  list<Pair>  $owners  a quién del equipo (su ID interno), o null: sin responsable
     * @param  list<Pair>  $reasons  a cuál de los motivos de aquí, o null: como venía
     * @param  string  $existing  `complete` o `keep`
     */
    public function __construct(
        public array $columns,
        public array $people,
        public ?string $order,
        public string $currency,
        public string $country,
        public array $pipelines = [],
        public array $stages = [],
        public array $statuses = [],
        public array $owners = [],
        public array $reasons = [],
        public string $existing = self::COMPLETE,
    ) {}

    public static function from(mixed $data): ?self
    {
        return is_array($data) && isset($data['columns']) ? new self($data['columns'], $data['people'], $data['order'], $data['currency'], $data['country'], $data['pipelines'], $data['stages'], $data['statuses'], $data['owners'], $data['reasons'], $data['existing']) : null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** A dónde va una etapa del archivo; null si nadie la emparejó. */
    public function stage(string $pipeline, string $name): ?string
    {
        foreach ($this->stages as $stage) {
            if (Words::group($stage['pipeline']) === Words::group($pipeline) && Words::group($stage['name']) === Words::group($name)) {
                return $stage['to'];
            }
        }

        return null;
    }

    public function pipeline(string $name): ?string
    {
        foreach ($this->pipelines as $pipeline) {
            if (Words::group($pipeline['name']) === Words::group($name)) {
                return $pipeline['to'];
            }
        }

        return null;
    }

    /**
     * Lo decidido en una de las listas de nombre y destino, por el nombre sin mayúsculas ni tildes.
     *
     * @param  list<Pair>  $pairs
     * @return array<string, string|null>
     */
    public static function index(array $pairs): array
    {
        $index = [];
        foreach ($pairs as $pair) {
            $index[Words::group($pair['name'])] = $pair['to'];
        }

        return $index;
    }
}
