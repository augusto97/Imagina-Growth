<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Actions;

use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Forms\Models\WaForm;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Onsite\Support\WidgetsCache;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Alta de un número de WhatsApp oficial (M07): lee el número, el nombre verificado, la calidad y el límite con la
 * Cloud API, evita el mismo número en dos espacios de trabajo, lo deja como cuenta por defecto si no hay otra y
 * sincroniza las plantillas. La usan la conexión manual (token pegado) y Embedded Signup (token en la conexión).
 *
 * Un número que ya estuvo en este espacio de trabajo vuelve a **su misma cuenta** (0.77.0, `ChannelAccount::previous`), con
 * sus chats, sus reglas y sus ajustes: solo cambian los identificadores y el token.
 */
final class ConnectWhatsAppNumber
{
    public function __construct(private readonly MetaCloudDriver $meta, private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $config  waba_id, phone_number_id, connected_via y, a mano, access_token
     *
     * @throws ValidationException
     */
    public function handle(array $config, ?string $name, ?string $connectionId = null, string $status = 'active', ?string $lastError = null): ChannelAccount
    {
        $phoneId = (string) $config['phone_number_id'];
        if (ChannelAccount::withoutWorkspaceScope()->where('provider', 'meta_cloud')->where('external_id', $phoneId)->where('status', '!=', 'disconnected')->where('workspace_id', '!=', $this->current->id())->exists()) {
            throw ValidationException::withMessages(['phone_number_id' => self::elsewhere()]);
        }
        $attributes = ['workspace_id' => $this->current->id(), 'channel' => Channel::WhatsApp, 'provider' => 'meta_cloud', 'is_default' => false];
        $credentials = ['oauth_connection_id' => $connectionId, 'external_id' => $phoneId];
        try {
            // Con una cuenta sin guardar: si Meta no acepta el token, la que ya estaba queda como estaba.
            $info = $this->meta->phoneInfo((new ChannelAccount($attributes))->forceFill($credentials + ['config' => $config]));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['access_token' => __('Meta no reconoció el número con ese token: :msg', ['msg' => $e->getMessage()])]);
        }
        $account = ChannelAccount::previous('meta_cloud', $phoneId, $info['display_phone_number']) ?? new ChannelAccount($attributes);
        // Volvió por otra cuenta de WhatsApp de Meta: las plantillas y los formularios de la anterior ya no le sirven.
        $moved = $account->exists && ($account->external_id !== $phoneId || ($account->credential('waba_id') ?? $config['waba_id'] ?? null) !== ($config['waba_id'] ?? null));
        $account->forceFill($credentials + ['config' => $account->exists ? $account->reconnectedWith($config) : $config, 'alert_state' => null, 'alert_sent_at' => null]);
        if ($moved) {
            $account->restriction = null; // era de la otra cuenta de WhatsApp de Meta
        }
        $account->forgetLinkedConnection();
        $since = now()->startOfSecond();
        $account->forceFill([
            'display_name' => mb_substr($name ?? ($account->exists ? $account->display_name : ($info['verified_name'] ?? 'WhatsApp')), 0, 120),
            'identity' => $info['display_phone_number'],
            'quality_rating' => $info['quality_rating'],
            'messaging_limit_tier' => $info['messaging_limit_tier'],
            'status' => $status,
            'last_error' => $lastError !== null ? mb_substr($lastError, 0, 500) : null,
            // Volvieron a conectarlo: lo que fallaba antes ya no cuenta (0.77.0).
            'send_failures' => 0, 'problem' => null, 'problem_since' => null,
        ])->save();
        if ($account->restriction !== null) {
            app(RestrictWhatsAppAccount::class)->recheck($account, $this->meta, reconnected: true); // lo que Meta levantó mientras no estaba
        }
        if ($status === 'active' && ! ChannelAccount::query()->where('channel', Channel::WhatsApp->value)->where('is_default', true)->whereIn('status', ChannelAccount::CONNECTED)->whereKeyNot($account->id)->exists()) {
            $account->forceFill(['is_default' => true])->save();
        }
        $this->audit->handle('channel.created', $account, ['provider' => 'meta_cloud', 'via' => (string) ($config['connected_via'] ?? 'manual')], $account->workspace_id);
        if (CallingAccount::receives($account)) {
            WidgetsCache::bump($account->workspace_id); // vuelve «Llamar por WhatsApp» en el sitio
        }
        if ($moved) {
            WaForm::query()->where('channel_account_id', $account->id)->where('status', WaForm::PUBLISHED)->update(['status' => WaForm::RETIRED]);
        }
        try {
            $this->meta->syncTemplates($account);
            if ($moved) {
                WaTemplate::query()->where('channel_account_id', $account->id)->where(fn ($q) => $q->whereNull('synced_at')->orWhere('synced_at', '<', $since))->update(['status' => 'DELETED']);
            }
        } catch (RuntimeException) {
            // Las plantillas se pueden sincronizar después desde el panel.
        }

        return $account;
    }

    /** No se dice en cuál negocio: solo que hay que quitarlo de allá. */
    public static function elsewhere(): string
    {
        return __('Ese número ya está conectado en otro negocio de Imagina Growth. Desconéctalo allá y vuelve a intentarlo.');
    }
}
