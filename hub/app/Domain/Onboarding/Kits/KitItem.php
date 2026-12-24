<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits;

/**
 * Una cosa de las que trae un oficio, comparada con lo que el negocio ya tiene (0.89.0): lo que muestra «Esto queda listo para
 * que lo revises» y lo que hace `ApplyKit`, que parte de la misma lista. Los textos de `detail` conservan sus espacios
 * (`[clave]`): el panel los llena mientras la persona escribe los datos.
 */
final readonly class KitItem
{
    /** Se agrega. */
    public const NEW = 'new';

    /** La dejó este oficio, nadie la cambió y ahora un dato suyo es otro: se pone al día. */
    public const UPDATE = 'update';

    /** Ya la tiene (suya o del oficio): no se toca. */
    public const HAVE = 'have';

    /** Le falta un dato (`needs`): se agrega cuando lo escriba. */
    public const WAITING = 'waiting';

    /** Solo la puede responder el dueño: queda como pregunta del agente en «Por revisar». */
    public const ASK = 'ask';

    /** Esa pregunta ya lo está esperando en «Por revisar». */
    public const ASKED = 'asked';

    /** La dejó este oficio y alguien la quitó: no se vuelve a agregar. */
    public const GONE = 'gone';

    /** No aplica a este negocio (`reason` dice por qué). */
    public const SKIP = 'skip';

    /** No cabe en el tope (`reason` dice cuál). */
    public const FULL = 'full';

    /**
     * @param  list<array{label: string|null, text: string}>  $detail  lo que trae, para leerlo antes de aplicarlo
     * @param  list<string>  $needs  los datos que usa (tenga o no valor)
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $state,
        public array $detail = [],
        public array $needs = [],
        public ?string $reason = null,
    ) {}

    /** ¿Aplicar el oficio cambia algo de esto? */
    public function pending(): bool
    {
        return in_array($this->state, [self::NEW, self::UPDATE, self::ASK], true);
    }

    /** @return array{key: string, title: string, state: string, detail: list<array{label: string|null, text: string}>, needs: list<string>, reason: string|null} */
    public function toArray(): array
    {
        return ['key' => $this->key, 'title' => $this->title, 'state' => $this->state, 'detail' => $this->detail, 'needs' => $this->needs, 'reason' => $this->reason];
    }
}
