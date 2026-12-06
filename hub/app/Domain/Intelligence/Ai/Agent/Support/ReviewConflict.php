<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use RuntimeException;

/** La respuesta que se quiere aprobar, descartar o rehacer ya no espera revisión: otra persona o el vencimiento la resolvió (0.22.0). */
final class ReviewConflict extends RuntimeException {}
