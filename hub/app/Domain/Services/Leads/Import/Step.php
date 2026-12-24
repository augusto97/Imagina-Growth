<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Services\Leads\Models\Lead;
use Carbon\CarbonImmutable;

/** Lo que se hace con una fila del archivo. Lo decide `Planner` y es lo mismo al revisar que al traer. */
final class Step
{
    /** Entra como una venta nueva. */
    public const CREATED = 'created';

    /** La persona ya tenía una abierta aquí: se completa esa. */
    public const COMPLETED = 'completed';

    /** La persona trae otra abierta más reciente en el archivo: esta se anota en ella. */
    public const JOINED = 'joined';

    /** La persona ya tenía una abierta aquí y se eligió no tocarla. */
    public const KEPT = 'kept';

    /** Es la misma venta de otra fila. */
    public const REPEATED = 'repeated';

    /** Ya se había traído. */
    public const KNOWN = 'known';

    /** Se eligió no traer esa etapa o ese estado. */
    public const SKIPPED = 'skipped';

    /** No trae con qué contactar a la persona. */
    public const REJECTED = 'rejected';

    public string $outcome = self::CREATED;

    /** `open`, `won` o `lost`. */
    public string $state = 'open';

    /** El embudo de aquí, como lo llama `StagePlan`, y su etapa. */
    public string $pipeline = '';

    public string $stage = '';

    public ?string $owner = null;

    /** Por qué se perdió: el motivo de la lista del negocio, si la usa, y lo que queda escrito. */
    public ?string $reasonKey = null;

    public ?string $reason = null;

    public CarbonImmutable $createdAt;

    /** El archivo dice cuándo se creó; si no, `createdAt` es lo más viejo que se le sabe. */
    public bool $born = false;

    /** Cuándo se ganó o se perdió. */
    public ?CarbonImmutable $closedAt = null;

    /** El archivo dice cuándo se cerró; si no, `closedAt` se tomó de otra fecha. */
    public bool $dated = false;

    /** Lo último que pasó con ella allá. */
    public CarbonImmutable $activeAt;

    public ?string $next = null;

    public ?CarbonImmutable $nextAt = null;

    /** La fila que repite. */
    public ?int $of = null;

    /** Quién es aquí; null si es alguien nuevo. */
    public ?Contact $contact = null;

    /** Su venta abierta aquí. */
    public ?Lead $lead = null;

    /** @var list<string> lo que quedó distinto a como venía, en palabras */
    public array $problems = [];

    /** El motivo en una línea, como se lee en su historia. */
    public ?string $why = null;

    public function __construct(public readonly DealRow $row, public readonly int $who, CarbonImmutable $at)
    {
        $this->createdAt = $this->activeAt = $at;
    }

    /** La base de datos no la aceptó: queda en la lista para revisar. */
    public function unsaved(): void
    {
        if ($this->enters()) {
            $this->outcome = self::REJECTED;
            $this->problems = [(string) __('No pudimos guardar esta fila: revisa que sus datos estén en la columna correcta.')];
        }
    }

    /** ¿Deja algo en la app? */
    public function enters(): bool
    {
        return in_array($this->outcome, [self::CREATED, self::COMPLETED, self::JOINED], true);
    }
}
