<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Support;

use RuntimeException;

/** Meta no dejó contestar, ocultar o leer un comentario (0.53.0); el mensaje ya va en palabras para la pantalla. */
final class CommentActionFailed extends RuntimeException {}
