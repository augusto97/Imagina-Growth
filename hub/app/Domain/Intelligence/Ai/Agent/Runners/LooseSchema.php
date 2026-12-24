<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners;

/**
 * Lo que pide esta acción sale de un esquema ajeno (0.90.0: la herramienta de otra app). Va sin el modo estricto, que exige que todos los datos sean
 * obligatorios y tiene topes para todo el pedido: quien la hace revisa los datos igual (`ActionRunner::values`).
 */
interface LooseSchema {}
