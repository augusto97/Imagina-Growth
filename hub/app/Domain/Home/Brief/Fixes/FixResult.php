<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes;

/** Qué pasó al tocar un botón de la hoja (0.89.0). */
final readonly class FixResult
{
    /** Quedó hecho: el punto se va de la lista y, con `undo`, se puede deshacer. */
    public const DONE = 'done';

    /** Todavía falta algo (un paso, que Meta lo apruebe): el punto sigue. */
    public const PENDING = 'pending';

    /**
     * @param  string  $message  qué quedó, en una frase
     * @param  string|null  $to  dónde verlo, dentro del negocio
     * @param  string|null  $toLabel  lo que dice ese enlace
     * @param  bool  $go  abrirlo de una vez («Cambiar» lleva al editor)
     * @param  bool  $undo  se puede deshacer
     * @param  array<string, mixed>  $refs  lo que hace falta para deshacerlo; no sale del servidor
     * @param  string|null  $more  el punto sigue con otra cosa igual y se puede seguir ahí mismo: lo que dice ese botón («Contestar la siguiente»)
     * @param  int  $hideDays  si la fuente del punto no se entera de que quedó hecho, cuántos días no sale en la lista de nadie
     */
    public function __construct(
        public string $status,
        public string $message,
        public ?string $to = null,
        public ?string $toLabel = null,
        public bool $go = false,
        public bool $undo = false,
        public array $refs = [],
        public ?string $more = null,
        public int $hideDays = 0,
    ) {}

    /** @return array<string, mixed> */
    public function present(): array
    {
        return ['status' => $this->status, 'message' => $this->message, 'to' => $this->to, 'to_label' => $this->toLabel, 'go' => $this->go, 'undo' => $this->undo, 'more' => $this->more];
    }
}
