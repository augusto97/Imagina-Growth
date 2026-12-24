<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Models\InboxStatus;
use RuntimeException;

/** El estado ya no era el que veía quien lo quiso cambiar (0.88.0, `Actions\SetInboxStatus`): no se pisa sin saberlo (409). */
final class StatusMoved extends RuntimeException
{
    public function __construct(public readonly ?InboxStatus $row)
    {
        parent::__construct('inbox_status_moved');
    }
}
