<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners;

/**
 * Una acción que contesta con una copia y no llama a nadie cada vez que se usa (0.90.0: buscar en una hoja). No le cuesta nada al otro
 * sistema, así que no gasta los topes de las que sí llaman (`igr-ai.actions.per_conversation_hour` y `daily_limit`): tiene el suyo por chat y
 * hora (`lookups_per_conversation_hour`), para que alguien pueda preguntar por veinte productos sin quedarse sin respuesta.
 */
interface AnswersFromCopy extends ActionRunner {}
