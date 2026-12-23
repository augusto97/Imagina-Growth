<?php

declare(strict_types=1);

namespace App\Domain\Flows\Http;

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Support\InvalidFlow;

/** Lo que comparten los controladores de automatizaciones: encontrarla en el espacio de trabajo y decir sus errores por campo. */
trait FindsFlow
{
    private function find(string $publicId): Flow
    {
        return Flow::findByPublicId($publicId) ?? abort(404);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    private function run(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (InvalidFlow $e) {
            throw $e->toValidationException();
        }
    }
}
