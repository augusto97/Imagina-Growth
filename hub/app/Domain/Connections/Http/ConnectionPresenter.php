<?php

declare(strict_types=1);

namespace App\Domain\Connections\Http;

use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\LinkedInProvider;
use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Messaging\Models\ChannelAccount;

/** Una conexión para la SPA: estado, cuenta, alcances y qué la usa. Nunca tokens. */
final class ConnectionPresenter
{
    /** @return array<string, mixed> */
    public static function present(OAuthConnection $c): array
    {
        $whatsapp = $c->asset('whatsapp');

        return [
            'id' => $c->publicId(),
            'provider' => $c->provider->value,
            'kind' => match (true) {
                str_starts_with($c->subject, 'staff:') => 'calendar',
                $c->provider === ConnectionProvider::MetaWhatsApp => 'whatsapp',
                default => 'workspace',
            },
            'status' => $c->status,
            'account_name' => $c->account_name,
            'scopes' => array_values($c->scopes ?? []),
            'uses' => self::uses($c),
            'whatsapp' => $whatsapp !== [] ? ['waba_id' => $whatsapp['waba_id'] ?? null, 'coexistence' => (bool) ($whatsapp['coexistence'] ?? false)] : null,
            'linkedin' => $c->provider === ConnectionProvider::LinkedIn ? self::linkedin($c) : null,
            'expires_at' => $c->expires_at?->toIso8601String(),
            // No `updated_at`: la revisión de cada noche la mueve (0.81.0).
            'connected_at' => ($c->connected_at ?? $c->getAttribute('created_at'))?->toIso8601String(),
            'last_error' => $c->last_error,
            'used_by' => [
                'destinations' => AdDestination::query()->where('oauth_connection_id', $c->id)->get()
                    ->map(fn (AdDestination $d) => ['id' => $d->publicId(), 'platform' => $d->platform->value, 'name' => $d->name, 'status' => $d->status])->values(),
                'channels' => ChannelAccount::query()->where('oauth_connection_id', $c->id)->where('status', '!=', 'disconnected')->get()
                    ->map(fn (ChannelAccount $a) => ['id' => $a->publicId(), 'channel' => $a->channel->value, 'name' => $a->display_name, 'identity' => $a->identity, 'external_id' => $a->external_id, 'status' => $a->status, 'last_error' => $a->last_error,
                        'history' => self::history($a)])->values(),
            ],
        ];
    }

    /**
     * Coexistencia: cuánto del historial de la app de WhatsApp Business ya se copió (o si el negocio no lo compartió).
     *
     * @return array{progress: int, messages: int, declined: bool}|null
     */
    private static function history(ChannelAccount $a): ?array
    {
        $h = $a->config['history'] ?? null;
        if (! is_array($h)) {
            return null;
        }

        return ['progress' => (int) ($h['progress'] ?? 0), 'messages' => (int) ($h['messages'] ?? 0), 'declined' => (bool) ($h['declined'] ?? false)];
    }

    /**
     * Para qué sirve, según lo que se concedió.
     *
     * @return list<string>
     */
    private static function uses(OAuthConnection $c): array
    {
        $scopes = $c->scopes ?? [];
        $has = fn (string ...$any): bool => array_intersect($any, $scopes) !== [];

        return array_keys(array_filter(match ($c->provider) {
            ConnectionProvider::Google => [
                'conversions' => $has('https://www.googleapis.com/auth/datamanager'),
                'ads' => $has('https://www.googleapis.com/auth/adwords'),
                'analytics' => $has('https://www.googleapis.com/auth/analytics.edit'),
                'calendar' => $has('https://www.googleapis.com/auth/calendar.events'),
            ],
            ConnectionProvider::Meta => [
                'conversions' => $has('ads_management', 'business_management'),
                'audiences' => $has('ads_management'),
                'spend' => $has('ads_read', 'ads_management'),
                'messenger' => $has('pages_messaging'),
                'instagram' => $has('instagram_manage_messages'),
            ],
            ConnectionProvider::MetaWhatsApp => ['whatsapp' => true],
            ConnectionProvider::TikTok => ['conversions' => true, 'audiences' => true, 'spend' => true],
            ConnectionProvider::Microsoft => ['calendar' => $has('Calendars.ReadWrite')],
            ConnectionProvider::LinkedIn => array_intersect_key(LinkedInProvider::uses($scopes), array_flip(['leads', 'conversions', 'comments'])),
        }));
    }

    /**
     * LinkedIn (0.66.0): las cuentas publicitarias y páginas autorizadas, las elegidas, los productos de la app que
     * faltan (en palabras en la SPA) y cuándo vence el año del refresh token.
     *
     * @return array<string, mixed>
     */
    private static function linkedin(OAuthConnection $c): array
    {
        $data = $c->asset('linkedin');
        $short = fn (mixed $list): array => array_values(array_map(fn ($a) => ['urn' => (string) ($a['urn'] ?? ''), 'name' => (string) ($a['name'] ?? '')],
            array_filter((array) $list, fn ($a) => is_array($a) && is_string($a['urn'] ?? null))));

        return [
            'ad_accounts' => $short($data['ad_accounts'] ?? []),
            'pages' => $short($data['pages'] ?? []),
            'ad_account' => is_string($data['ad_account'] ?? null) ? $data['ad_account'] : null,
            'page' => is_string($data['page'] ?? null) ? $data['page'] : null,
            'missing_products' => LinkedInProvider::missingProducts(array_values($c->scopes ?? [])),
            'assets_error' => is_string($data['assets_error'] ?? null) ? $data['assets_error'] : null,
            'reconnect_by' => ConnectionAlerts::deadline($c)?->toIso8601String(),
        ];
    }
}
