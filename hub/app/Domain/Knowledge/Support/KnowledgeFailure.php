<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use RuntimeException;

/**
 * Una fuente que no se pudo leer, con el motivo como clave (`knowledge.errors.<clave>` en `lang/es/knowledge.php`):
 * la fuente queda `failed` con esa clave y la pantalla la dice en palabras. No se reintenta.
 */
final class KnowledgeFailure extends RuntimeException
{
    public const REASONS = [
        'empty', 'unsupported_type', 'too_large', 'file_missing', 'pdf_no_text', 'pdf_protected', 'unreadable',
        'invalid_url', 'unsafe_url', 'http_error', 'not_html', 'timeout', 'word_limit', 'shrunk',
    ];

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
