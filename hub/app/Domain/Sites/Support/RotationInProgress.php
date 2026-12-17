<?php

declare(strict_types=1);

namespace App\Domain\Sites\Support;

use RuntimeException;

/**
 * No se puede rotar el secreto ahora: hay una rotación en curso (0.67.0, auditoría de seguridad G3). Sigue siendo un
 * `RuntimeException` para quien ya lo atrapa así; el panel responde 409 con el mensaje.
 */
final class RotationInProgress extends RuntimeException {}
