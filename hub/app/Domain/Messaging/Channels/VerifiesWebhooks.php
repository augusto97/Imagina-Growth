<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels;

use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Http\Request;

/**
 * Un proveedor que avisa por un webhook propio de cada cuenta (0.58.0, correo por API): el driver revisa la firma o la
 * autenticación del aviso con los secretos de esa cuenta, sobre el cuerpo crudo y sin repetir una entrega cuando el
 * proveedor da con qué (timestamp y token o ID). Lo llama `EmailWebhookController` antes de `handleWebhook`.
 */
interface VerifiesWebhooks
{
    public function verifyWebhook(Request $request, ChannelAccount $account): bool;
}
