<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout\Pieces;

use App\Domain\Agency\Models\AgencyRolloutClient;

/** Cómo quedó una mejora al publicarla: andando, esperando a Meta o sin publicar, con el motivo en palabras. */
final readonly class Outcome
{
    /** @param array<string, mixed> $done lo que se puso recién al publicar, para poder deshacerlo */
    private function __construct(public string $status, public ?string $why = null, public array $done = []) {}

    /** @param array<string, mixed> $done */
    public static function live(array $done = []): self
    {
        return new self(AgencyRolloutClient::LIVE, null, $done);
    }

    public static function waiting(?string $why = null): self
    {
        return new self(AgencyRolloutClient::WAITING, $why);
    }

    public static function draft(string $why): self
    {
        return new self(AgencyRolloutClient::DRAFT, mb_substr($why, 0, 500));
    }
}
