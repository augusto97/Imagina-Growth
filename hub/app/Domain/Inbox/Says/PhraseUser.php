<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

/**
 * Quien usa frases de «Si el cliente dice…» (0.93.0): las automatizaciones y el reparto de chats. La frase vive en cada uno; cuando algo cambia,
 * llaman a `PhraseList::sync`.
 */
interface PhraseUser
{
    public const TAG = 'igr.says.users';

    /** @return list<PhraseUse> las que tiene en uso ahora mismo */
    public function phrases(string $workspaceId): array;
}
