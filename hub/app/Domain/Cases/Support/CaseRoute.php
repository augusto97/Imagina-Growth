<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Templates\Models\Template;

/**
 * Por dónde se le escribe hoy al cliente de un caso (0.91.0, `CaseMessenger::route`): la pantalla lo dice antes de mandarlo.
 */
final class CaseRoute
{
    /**
     * @param  'chat'|'whatsapp'|'template'|'email'|'page'  $via  `page`: no hay cómo escribirle, solo lo ve en su página
     * @param  list<string>  $missing  qué haría falta para escribirle por algo mejor: `known` (escribió ese teléfono en el formulario y no sabemos si es
     *                                 suyo), `template` (no hay plantilla aprobada), `email_account` (el negocio no tiene correo), `address` (no
     *                                 dejó por dónde) o `blocked` (está bloqueado o su dirección no recibe)
     * @param  string|null  $to  el correo que escribió al abrirlo en el formulario, si no es el de su ficha (`CaseMessenger::typedEmail`)
     */
    public function __construct(
        public readonly string $via,
        public readonly ?Conversation $chat = null,
        public readonly ?ChannelAccount $account = null,
        public readonly ?Template $template = null,
        public readonly array $missing = [],
        public readonly ?string $to = null,
    ) {}
}
