<?php

declare(strict_types=1);

namespace App\Domain\Cases\Exceptions;

use RuntimeException;

/** Ya llegaron muchos casos hoy (0.91.0): de esa red, de esa persona o del negocio. La página no pierde lo escrito y dice por dónde más escribir. */
final class CaseFormFull extends RuntimeException {}
