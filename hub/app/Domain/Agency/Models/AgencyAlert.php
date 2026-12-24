<?php

declare(strict_types=1);

namespace App\Domain\Agency\Models;

use App\Domain\Messaging\Enums\Channel;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Algo que se le cayó a un cliente de una agencia (0.87.0, `Agency\Alerts\AgencyAlerts`): desde cuándo, si ya se contó y cuándo volvió.
 * El nombre y el detalle van cifrados (pueden llevar el número del negocio).
 *
 * @property string $id
 * @property string $account_id la agencia
 * @property string $workspace_id el cliente
 * @property string $topic channel | assistant | connection | leads | ai | site
 * @property string $subject el ID público de lo que se cayó
 * @property string $state el del aviso del negocio
 * @property string $label
 * @property string|null $detail
 * @property string $path
 * @property string|null $open_key
 * @property CarbonImmutable $opened_at
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable|null $tell_at falta contarlo desde esa hora
 * @property CarbonImmutable|null $told_at
 */
class AgencyAlert extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'aal';

    /** Un canal: WhatsApp, Messenger, Instagram, correo o SMS. */
    public const CHANNEL = 'channel';

    /** Otro asistente contesta en el número: el canal funciona, así que va aparte. */
    public const ASSISTANT = 'assistant';

    /** El acceso a Google, Meta, TikTok o LinkedIn. */
    public const CONNECTION = 'connection';

    public const LEADS = 'leads';

    public const AI = 'ai';

    public const SITE = 'site';

    protected $table = 'agency_alerts';

    protected $fillable = ['account_id', 'workspace_id', 'topic', 'subject', 'state', 'label', 'detail', 'path', 'open_key', 'opened_at', 'closed_at', 'tell_at', 'told_at'];

    protected function casts(): array
    {
        return ['label' => 'encrypted', 'detail' => 'encrypted', 'opened_at' => 'immutable_datetime', 'closed_at' => 'immutable_datetime',
            'tell_at' => 'immutable_datetime', 'told_at' => 'immutable_datetime'];
    }

    /** ¿Es un número de WhatsApp? El nombre empieza siempre por el del canal (`AlertWords::label`). */
    public function isWhatsApp(): bool
    {
        return in_array($this->topic, [self::CHANNEL, self::ASSISTANT], true) && str_starts_with($this->label, Channel::WhatsApp->label());
    }

    public static function openKey(string $workspaceId, string $topic, string $subject): string
    {
        return $workspaceId.':'.$topic.':'.$subject;
    }
}
