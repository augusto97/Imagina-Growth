<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lo que se le pide a una persona con un enlace (0.94.0, docs/diseno/para-la-agencia.md §3): una o varias campañas (`items`). Su nombre y su
 * contacto van cifrados y se borran con la última campaña.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $requested_by quien la pidió: le llega la respuesta
 * @property string $channel app | email | whatsapp | panel
 * @property string|null $approver_id si es del equipo
 * @property string|null $approver_name
 * @property string|null $approver_contact su correo o su WhatsApp (E.164), si no es del equipo
 * @property string $on_approve send | notify
 * @property string|null $link_hash la huella de la clave del enlace (`Support\ApprovalLink`)
 * @property CarbonInterface|null $sent_at
 * @property CarbonInterface|null $expires_at cuándo deja de servir el enlace: con la última de sus campañas
 * @property CarbonInterface|null $created_at
 */
class ApprovalRequest extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'apq';

    /** A alguien del equipo: la campana, el celular y el correo, según «Mis avisos». */
    public const APP = 'app';

    public const EMAIL = 'email';

    /** Un mensaje listo que manda quien la pide, desde su propio WhatsApp. */
    public const WHATSAPP = 'whatsapp';

    /** La aprobó en la app quien puede hacerlo, sin que nadie se la pidiera. */
    public const PANEL = 'panel';

    public const SEND = 'send';

    public const NOTIFY = 'notify';

    protected $fillable = ['workspace_id', 'requested_by', 'channel', 'approver_id', 'approver_name', 'approver_contact', 'on_approve', 'link_hash', 'sent_at', 'expires_at'];

    protected $hidden = ['approver_name', 'approver_contact', 'link_hash'];

    protected $attributes = ['on_approve' => self::SEND];

    protected function casts(): array
    {
        return [
            'approver_name' => 'encrypted',
            'approver_contact' => 'encrypted',
            'sent_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return HasMany<ApprovalItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ApprovalItem::class, 'request_id')->orderBy('position');
    }

    /** ¿Es la misma persona? Para comparar con lo que ya había visto y para llevarla de un enlace viejo al nuevo. */
    public function samePerson(self $other): bool
    {
        return $this->approver_id !== null ? $this->approver_id === $other->approver_id
            : $this->approver_contact !== null && $this->approver_contact === $other->approver_contact;
    }
}
