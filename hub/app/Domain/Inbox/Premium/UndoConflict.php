<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Premium;

use RuntimeException;

/** El chat ya no está como lo dejó la acción que se quiere deshacer: otra persona lo cambió (0.19.0). */
final class UndoConflict extends RuntimeException {}
