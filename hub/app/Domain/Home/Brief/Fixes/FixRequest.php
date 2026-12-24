<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes;

use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Models\HomeBriefFix;
use App\Domain\Workspaces\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/** Lo que una persona pide sobre un arreglo (0.89.0): quién es, qué eligió o escribió en la hoja y lo que ya estaba preparado. */
final readonly class FixRequest
{
    /** @param array<string, mixed> $input lo que eligió en la hoja (canal, descuento, respuesta); ya validado por el controlador */
    public function __construct(public User $user, public BriefContext $context, public HomeBriefFix $stored, public array $input = []) {}

    public function can(string ...$abilities): bool
    {
        foreach ($abilities as $ability) {
            if (! $this->context->role->can($ability)) {
                return false;
            }
        }

        return true;
    }

    /** @throws AuthorizationException */
    public function authorize(string ...$abilities): void
    {
        if (! $this->can(...$abilities)) {
            throw new AuthorizationException(__('Tu rol no permite hacer esto. Pídeselo a quien administra el negocio.'));
        }
    }

    public function text(string $name): ?string
    {
        $value = $this->input[$name] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function number(string $name): ?int
    {
        return is_numeric($this->input[$name] ?? null) ? (int) $this->input[$name] : null;
    }

    /** @return list<string> */
    public function list(string $name): array
    {
        return array_values(array_filter((array) ($this->input[$name] ?? []), is_string(...)));
    }
}
