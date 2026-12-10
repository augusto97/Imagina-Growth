<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use RuntimeException;

/** La persona ya tiene un chat que atiende otra persona del equipo y quien lo pide no lo puede ver (0.27.0). */
final class ChatTaken extends RuntimeException {}
