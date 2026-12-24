<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

/**
 * Lo que va a pasar con un comentario (0.86.0): lo decide `DecideComment` y lo cumple `AnswerComment`; «Pruébala» solo lo muestra.
 *
 * @phpstan-import-type Source from CommentFacts
 */
final class CommentPlan
{
    /**
     * @param  string  $status  cómo queda si todo sale bien: `answered`, `review` (algo espera aprobación), `team`, `hidden` o `skipped`
     * @param  string|null  $reason  por qué (`social_comments.ai_reason`)
     * @param  string|null  $topic  el tema que el negocio no trata en público
     * @param  string|null  $public  la respuesta pública, ya con la firma
     * @param  bool  $sendPublic  sale sola (si no, queda propuesta)
     * @param  list<Source>  $sources  de dónde salió el dato
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $reason,
        public readonly string $intent,
        public readonly ?string $topic = null,
        public readonly ?string $public = null,
        public readonly ?string $private = null,
        public readonly bool $sendPublic = false,
        public readonly bool $sendPrivate = false,
        public readonly array $sources = [],
    ) {}
}
