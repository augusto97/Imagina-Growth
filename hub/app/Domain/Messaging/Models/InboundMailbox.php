<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Una dirección a la que el negocio reenvía sus correos (0.96.0, docs/diseno/correo-que-entra.md §2). Es también una cuenta de la bandeja
 * (`channelAccountId`): su nombre, a quién le llega y si está activa se guardan allá. Las crea y las busca `Email\Mailbox\Mailboxes`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $channel_account_id
 * @property string $local_part lo de antes de la «@» de la dirección que recibe; no se repite en la plataforma
 * @property string|null $public_address la dirección del negocio (ventas@…) desde la que se reenvía: la que ve el cliente al responderle
 * @property string|null $provider dónde está ese buzón (`Email\Mailbox\MailHost`)
 * @property bool $bank_notices aquí llegan avisos del banco (§5)
 * @property array{url: string|null, code: string|null, from: string|null}|null $confirmation con lo que Gmail pide confirmar el reenvío (cifrado); se lee con `GmailConfirmation::of`
 * @property CarbonInterface|null $confirmation_at
 * @property CarbonInterface|null $verified_at cuándo llegó el primero
 * @property CarbonInterface|null $last_received_at
 */
class InboundMailbox extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'imb';

    protected $fillable = ['workspace_id', 'channel_account_id', 'local_part', 'public_address', 'provider', 'bank_notices'];

    protected $hidden = ['confirmation'];

    protected function casts(): array
    {
        return ['bank_notices' => 'boolean', 'verified_at' => 'datetime', 'last_received_at' => 'datetime', 'confirmation' => 'encrypted:array', 'confirmation_at' => 'datetime'];
    }
}
