<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use RuntimeException;

/** Otra pestaña u otra persona cambió lo mismo en el borrador (0.77.0, `AgentDraftPatch::conflicts`): no se guardó nada. */
final class DraftConflict extends RuntimeException
{
    public const CODE = 'draft_conflict';

    /** @param  list<string>  $fields  qué partes chocan (`handoff_rules.on_sale`, `profile.returns`, `routing`) */
    public function __construct(public readonly array $fields)
    {
        parent::__construct((string) __('Alguien más cambió lo mismo mientras lo editabas.'));
    }

    /** @return array{message: string, code: string, conflicts: list<string>} */
    public function body(): array
    {
        return ['message' => $this->getMessage(), 'code' => self::CODE, 'conflicts' => $this->fields];
    }
}
