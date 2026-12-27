<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Models;

use App\Domain\Contacts\Models\Contact;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un pago que avisó el banco (0.96.0, docs/diseno/correo-que-entra.md §5). Nunca es una venta por sí mismo: la venta cuenta donde siempre
 * (el pedido, el enlace, el lead) cuando alguien lo confirma, y aquí queda cuál fue.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $sender_id
 * @property string|null $inbound_email_id
 * @property string $mail_key
 * @property string $state
 * @property string|null $reason
 * @property string $domain
 * @property string $covers
 * @property bool $to_proven
 * @property string|null $amount
 * @property string|null $currency
 * @property string|null $payer
 * @property string|null $reference
 * @property string|null $reference_bidx
 * @property CarbonInterface|null $paid_at
 * @property CarbonInterface $sent_at
 * @property string|null $maybe_same_as
 * @property string|null $target_kind
 * @property string|null $target_id
 * @property string|null $target_label
 * @property string|null $record_id
 * @property string|null $outcome
 * @property string|null $contact_id
 * @property string|null $conversation_id
 * @property bool $was_clear
 * @property bool $auto
 * @property string|null $resolved_by
 * @property CarbonInterface|null $resolved_at
 * @property string|null $undone_by
 * @property CarbonInterface|null $undone_at
 * @property CarbonInterface|null $created_at
 */
class BankPayment extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'bpa';

    /** Es de un banco comprobado, pero no se sabe leer: alguien tiene que enseñarlo. */
    public const UNREAD = 'unread';

    /** Dice ser del banco y no se puede comprobar: no se usa para nada. */
    public const UNPROVEN = 'unproven';

    /** Falta decir de quién es. */
    public const OPEN = 'open';

    public const CONFIRMED = 'confirmed';

    /** No es de una venta, o es el mismo de otro aviso. */
    public const DISMISSED = 'dismissed';

    /** Por qué falta leerlo: es el primero de ese banco, el banco cambió el correo, o iba dirigido a otra dirección. */
    public const NEW = 'new';

    public const CHANGED = 'changed';

    public const RECIPIENT = 'recipient';

    public const NOT_SALE = 'not_sale';

    public const REPEATED = 'repeated';

    /** Qué hizo confirmarlo: la venta quedó pagada (o con este pago anotado). */
    public const PAID = 'paid';

    /** Es una parte de un pedido o de un enlace, que siguen esperando el resto. */
    public const PART = 'part';

    /** Ya estaba pagado por otro lado: solo se anotó de dónde es, sin contar nada otra vez. */
    public const ALREADY = 'already';

    /** Quedó a nombre de una persona, sin una venta. */
    public const NOTED = 'noted';

    /** La línea en la historia del chat. */
    public const EVENT = 'bank_payment';

    /** Un aviso sin dueño se borra al año; el correo, a los 30 días de resuelto. */
    public const KEEP_DAYS = 365;

    public const KEEP_MAIL_DAYS = 30;

    protected $guarded = [];

    protected $hidden = ['payer', 'reference', 'reference_bidx', 'mail_key'];

    protected $attributes = ['covers' => '', 'to_proven' => false, 'was_clear' => false, 'auto' => false];

    protected function casts(): array
    {
        return ['to_proven' => 'boolean', 'amount' => 'decimal:2', 'payer' => 'encrypted', 'reference' => 'encrypted', 'paid_at' => 'datetime', 'sent_at' => 'datetime',
            'was_clear' => 'boolean', 'auto' => 'boolean', 'resolved_at' => 'datetime', 'undone_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return $this->state === self::OPEN;
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** ¿Lo firmó el banco también en esa cabecera? */
    public function covers(string $header): bool
    {
        return in_array($header, explode(',', $this->covers), true);
    }
}
