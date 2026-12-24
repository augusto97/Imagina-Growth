<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

/**
 * Lo que la IA puede usar para responder un comentario (0.86.0; lo reúne `CommentKnowledge`). Cada cosa lleva un código corto
 * (`F1` la ficha, `A1` un aviso del momento, `B1` la biblioteca, `P1` un producto, `PUB` la publicación, `IND` las indicaciones): la
 * IA dice de cuál sacó el dato y así se muestra. El comentario nunca está aquí: lo escribe cualquiera.
 *
 * @phpstan-type Source array{kind: string, name: string|null}
 */
final class CommentFacts
{
    public const POST = 'PUB';

    public const INSTRUCTIONS = 'IND';

    /**
     * @param  list<string>  $base  lo que se puede decir en público aunque el negocio prefiera invitar: la publicación, las
     *                              indicaciones de la cuenta y su nombre
     * @param  list<string>  $known  todo lo que sabe: lo de `$base`, la ficha, la biblioteca y los productos
     * @param  string  $profile  la ficha con sus códigos (va en las instrucciones: es la misma en todos los comentarios)
     * @param  string  $found  los avisos del momento, los trozos de la biblioteca y los productos de este comentario, con sus códigos
     * @param  string|null  $chatVoice  cómo habla el agente en el chat (así escribe por privado); null si no se ha configurado
     * @param  array<string, Source>  $sources  código → de dónde es
     * @param  list<string>  $ownHosts  los dominios del negocio
     */
    public function __construct(
        public readonly string $business,
        public readonly string $post,
        public readonly string $instructions,
        public readonly array $base,
        public readonly array $known,
        public readonly string $profile,
        public readonly string $found,
        public readonly ?string $chatVoice,
        public readonly array $sources,
        public readonly array $ownHosts,
    ) {}

    /**
     * De dónde salió el dato, según los códigos que dio la IA («F2, P1»); los que no existen no cuentan.
     *
     * @return list<Source>
     */
    public function cited(mixed $codes): array
    {
        preg_match_all('/[A-Z]+\d*/', is_string($codes) ? strtoupper($codes) : '', $m);

        return array_values(array_intersect_key($this->sources, array_flip($m[0])));
    }
}
