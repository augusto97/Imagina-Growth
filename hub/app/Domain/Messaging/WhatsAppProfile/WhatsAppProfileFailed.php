<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WhatsAppProfile;

use RuntimeException;

/** Meta no leyó o no guardó el perfil de WhatsApp Business (`WhatsAppProfile`); el mensaje es para la persona. */
final class WhatsAppProfileFailed extends RuntimeException {}
