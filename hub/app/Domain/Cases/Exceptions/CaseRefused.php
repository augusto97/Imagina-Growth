<?php

declare(strict_types=1);

namespace App\Domain\Cases\Exceptions;

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Support\CaseFiles;
use RuntimeException;

/**
 * No se puede hacer eso con el caso (0.91.0). El mensaje es para el equipo; la página del cliente y el agente ponen el suyo según `reason`.
 *
 * @phpstan-type Reason 'empty'|'kind'|'received'|'owner'|'closed'|'open'|'late'|'date'|'check'|'reason'|'answer'|'cancelled'|'erased'|'theirs'|'files'|'full'|'file_type'|'file_size'|'rating'|'step'|'chat'|'changed'
 */
final class CaseRefused extends RuntimeException
{
    /** @param Reason $reason */
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    /** @param Reason $reason */
    public static function because(string $reason): self
    {
        return new self($reason, match ($reason) {
            'empty' => __('Escribe qué pasó.'),
            'kind' => __('Tu negocio no usa ese tipo de caso. Actívalo en Casos → Ajustes.'),
            'received' => __('La fecha en que lo dijo no puede ser después de hoy ni de hace más de un año.'),
            'owner' => __('Esa persona o ese equipo ya no atiende en tu negocio. Elige otro responsable.'),
            'closed' => __('Este caso ya se cerró. Vuelve a abrirlo para seguir.'),
            'open' => __('Este caso sigue abierto.'),
            'late' => __('Pasaron más de :days días desde la respuesta. Abre un caso nuevo: queda unido a este.', ['days' => CaseDesk::REOPEN_DAYS]),
            'date' => __('Elige una fecha después de la que ya tiene, y dentro de los próximos seis meses.'),
            'check' => __('Elige un día de mañana en adelante para volver a mirarlo.'),
            'reason' => __('Escribe el motivo: es lo que lee la persona.'),
            'answer' => __('Escribe la respuesta: qué se decidió y por qué.'),
            'cancelled' => __('Este caso se anuló.'),
            'erased' => __('La persona pidió borrar sus datos: este caso ya no se puede cambiar.'),
            'theirs' => __('Esto lo escribió la persona y no se cambia. Si falta algo, déjalo en una nota.'),
            'files' => __('Puedes subir hasta :max archivos a la vez.', ['max' => CaseFiles::MAX]),
            'full' => __('Este caso ya tiene :max archivos y no caben más.', ['max' => CaseFiles::MAX_IN_CASE]),
            'file_type' => __('Ese tipo de archivo no se puede subir. Usa una foto (JPG, PNG o WebP) o un PDF.'),
            'file_size' => __('Un archivo pesa más de :mb MB.', ['mb' => intdiv(CaseFiles::MAX_BYTES, 1024 * 1024)]),
            'rating' => __('Elige de 1 a 5.'),
            'step' => __('Ese paso ya no está en la lista.'),
            'chat' => __('Ese chat es de otra persona.'),
            'changed' => __('Alguien más cambió este caso mientras escribías. Mira lo nuevo y, si todavía aplica, mándalo otra vez.'),
        });
    }
}
