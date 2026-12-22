<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Support;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\WaTemplateBuilder;
use App\Domain\Onsite\Support\WidgetsCache;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use Illuminate\Validation\ValidationException;

/**
 * **La** regla de si un número recibe llamadas de WhatsApp (0.35.0, docs/diseno/llamadas-whatsapp.md):
 *
 * - `platformOn()`: el interruptor de la plataforma «Llamadas de WhatsApp (en prueba)» (Plataforma → Ajustes → Meta,
 *   `igr-messaging.meta.calls.enabled`, respaldo `IGR_WHATSAPP_CALLS`, apagado de fábrica). Apagado, no se ofrece nada de
 *   llamadas: ni la pantalla, ni el menú, ni se atiende el webhook.
 * - `supports()`: solo un número oficial (`meta_cloud`) conectado. Imagina Whats y Zender nunca tienen llamadas.
 * - `of()`: lo guardado en `channel_accounts.config.calling` (`enabled`, `callback_permission`, `show_icon`, `synced_at`,
 *   `hours_fingerprint` y `last_error`).
 * - `receives()`: todo lo anterior y activado en ese número.
 * - `guardTemplate()`: el botón «Llamar por WhatsApp» y el permiso para llamar de una plantilla solo van a Meta por un número
 *   que `receives()` (Las de Meta y el editor de una sola pantalla, 0.36.0).
 */
final class CallingAccount
{
    public static function platformOn(): bool
    {
        return (bool) config('igr-messaging.meta.calls.enabled', false);
    }

    public static function supports(ChannelAccount $account): bool
    {
        return $account->provider === 'meta_cloud' && $account->status !== 'disconnected';
    }

    /**
     * @return array{enabled: bool, callback_permission: bool, show_icon: bool, synced_at: string|null, hours_fingerprint: string|null, last_error: array{message: string, at: string}|null}
     */
    public static function of(ChannelAccount $account): array
    {
        $raw = is_array($account->config['calling'] ?? null) ? $account->config['calling'] : [];
        $error = is_array($raw['last_error'] ?? null) && is_string($raw['last_error']['message'] ?? null) && is_string($raw['last_error']['at'] ?? null)
            ? ['message' => $raw['last_error']['message'], 'at' => $raw['last_error']['at']] : null;

        return [
            'enabled' => (bool) ($raw['enabled'] ?? false),
            'callback_permission' => (bool) ($raw['callback_permission'] ?? true),
            'show_icon' => (bool) ($raw['show_icon'] ?? true),
            'synced_at' => is_string($raw['synced_at'] ?? null) ? $raw['synced_at'] : null,
            'hours_fingerprint' => is_string($raw['hours_fingerprint'] ?? null) ? $raw['hours_fingerprint'] : null,
            'last_error' => $error,
        ];
    }

    /** @param  array<string, mixed>  $values */
    public static function remember(ChannelAccount $account, array $values): void
    {
        $account->mergeConfig(['calling' => array_replace(is_array($account->config['calling'] ?? null) ? $account->config['calling'] : [], $values)]);
        $account->save();
        // «Llamar por WhatsApp» en el sitio (0.36.0) depende de esto: widgets.json se vuelve a armar.
        WidgetsCache::bump((string) $account->workspace_id);
    }

    /**
     * «Llamar por WhatsApp» en el sitio (0.36.0): el enlace `wa.me/call/…` de ese número si es un número oficial de ese
     * espacio de trabajo con las llamadas activas; null si no. Se compara en E.164 sin el «+» (como lo pide wa.me).
     */
    public static function callLink(Workspace $workspace, ?string $digits): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $digits) ?? '';
        if (! self::platformOn() || strlen($digits) < 8 || strlen($digits) > 15) {
            return null;
        }
        $country = strtoupper((string) ($workspace->country ?: 'CO'));
        $match = ChannelAccount::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->where('provider', 'meta_cloud')
            ->whereIn('status', ChannelAccount::CONNECTED)->get()
            ->contains(fn (ChannelAccount $a) => self::receives($a) && ltrim((string) Phone::toE164((string) $a->identity, $country), '+') === $digits);

        return $match ? 'https://wa.me/call/'.$digits : null;
    }

    public static function receives(ChannelAccount $account): bool
    {
        return self::platformOn() && self::supports($account) && $account->isConnected() && self::of($account)['enabled'];
    }

    /**
     * **La** regla de las plantillas (0.36.0): una que trae el botón «Llamar por WhatsApp» o pide permiso para llamar
     * (`WaTemplateBuilder::usesCalling`) solo va a Meta por un número que recibe llamadas; si no, el motivo en palabras.
     * La usan Las de Meta (WaTemplateController) y el editor de una sola pantalla (SubmitWhatsAppTemplate).
     *
     * @param  list<array<string, mixed>>  $components
     */
    public static function guardTemplate(ChannelAccount $account, array $components, string $field = 'buttons'): void
    {
        if (WaTemplateBuilder::usesCalling($components) && ! self::receives($account)) {
            throw ValidationException::withMessages([$field => __('Activa las llamadas de WhatsApp en este número para usar el botón de llamar o pedir permiso para llamar.')]);
        }
    }

    /**
     * ¿El editor de una sola pantalla ofrece el botón de llamar y el permiso? Con el interruptor encendido y algún número
     * oficial que recibe llamadas (`receives()`); nunca con solo WhatsApp no oficial.
     */
    public static function offeredIn(string $workspaceId): bool
    {
        return (self::forWorkspace($workspaceId)['enabled'] ?? false) === true;
    }

    /** ¿Algún número oficial conectado de ese espacio de trabajo tiene las llamadas activadas? (la config va cifrada: se lee en PHP) */
    public static function anyEnabled(string $workspaceId): bool
    {
        if (! self::platformOn()) {
            return false;
        }

        return ChannelAccount::query()->withoutGlobalScopes()->where('workspace_id', $workspaceId)->where('provider', 'meta_cloud')
            ->where('status', '!=', 'disconnected')->get()->contains(fn (ChannelAccount $a) => self::of($a)['enabled']);
    }

    /**
     * Lo que va en el espacio de trabajo para la SPA: null si las llamadas no se ofrecen (interruptor apagado o sin un
     * número oficial); si no, si alguno ya las tiene activadas.
     *
     * @return array{enabled: bool}|null
     */
    public static function forWorkspace(string $workspaceId): ?array
    {
        return self::forWorkspaces([$workspaceId])[$workspaceId];
    }

    /**
     * `forWorkspace` de varios espacios de trabajo en una consulta (`/api/me` con todos los de una agencia).
     *
     * @param  list<string>  $workspaceIds
     * @return array<string, array{enabled: bool}|null> por ID interno, todos los pedidos
     */
    public static function forWorkspaces(array $workspaceIds): array
    {
        $out = array_fill_keys($workspaceIds, null);
        if ($workspaceIds === [] || ! self::platformOn()) {
            return $out;
        }
        $accounts = ChannelAccount::query()->withoutGlobalScopes()->whereIn('workspace_id', $workspaceIds)->where('provider', 'meta_cloud')
            ->where('status', '!=', 'disconnected')->get()->groupBy(fn (ChannelAccount $a) => (string) $a->workspace_id);
        foreach ($accounts as $workspaceId => $list) {
            $out[(string) $workspaceId] = ['enabled' => $list->contains(fn (ChannelAccount $a) => $a->isConnected() && self::of($a)['enabled'])];
        }

        return $out;
    }

    /**
     * Lo que va en la lista de canales: null si no se ofrece (interruptor apagado o un número que no es oficial).
     *
     * @return array{enabled: bool}|null
     */
    public static function summary(ChannelAccount $account): ?array
    {
        return self::platformOn() && self::supports($account) ? ['enabled' => self::of($account)['enabled']] : null;
    }
}
