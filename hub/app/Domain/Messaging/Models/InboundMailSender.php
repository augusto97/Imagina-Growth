<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Qué son los correos de una dirección, según alguien del equipo (0.96.0, docs/diseno/correo-que-entra.md §3): siempre un chat o nunca. Se dice en
 * «Otros correos» o en el chat, y se quita en los ajustes de la bandeja. Las maneja `Email\Mailbox\MailSenders`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $address_bidx
 * @property string $address (cifrada)
 * @property string $goes_to chat | other
 * @property string|null $said_by
 * @property CarbonInterface $updated_at
 */
class InboundMailSender extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'ims';

    /** «Este sí es un chat»: entran aunque los mande un programa o parezcan spam. */
    public const CHAT = 'chat';

    /** «No es un chat»: van a «Otros correos». */
    public const OTHER = 'other';

    protected $fillable = ['workspace_id', 'address_bidx', 'address', 'goes_to', 'said_by'];

    protected $hidden = ['address', 'address_bidx'];

    protected function casts(): array
    {
        return ['address' => 'encrypted'];
    }
}
