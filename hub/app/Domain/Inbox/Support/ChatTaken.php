<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use RuntimeException;

/**
 * Otra persona del equipo ya atiende el chat: al abrir uno que quien lo pide no puede ver (0.27.0, sin decir quién) o al
 * tomar uno que alguien tomó un momento antes (0.81.0, el mensaje es su nombre).
 */
final class ChatTaken extends RuntimeException {}
