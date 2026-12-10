<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use RuntimeException;

/** No se pudo bajar o subir a Meta el archivo de ejemplo del encabezado de una plantilla (`MetaHeaderSample`); el mensaje es para la persona. */
final class HeaderSampleFailed extends RuntimeException {}
