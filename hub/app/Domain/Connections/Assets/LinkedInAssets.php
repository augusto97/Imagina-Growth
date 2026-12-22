<?php

declare(strict_types=1);

namespace App\Domain\Connections\Assets;

use App\Domain\Connections\LinkedIn\LinkedInApi;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use App\Domain\Messaging\Comments\Support\LinkedInPageAccount;
use App\Domain\Workspaces\Actions\RecordAuditLog;

/**
 * Lo que autorizó una conexión de LinkedIn (0.66.0): las cuentas publicitarias (para los leads de formularios y las
 * conversiones) y las páginas de empresa que la persona administra (para los comentarios, `LinkedInPageAccount`). Se leen al
 * conectar y se guardan en `assets.linkedin`, con la cuenta y la página elegidas:
 *
 *     assets.linkedin = {
 *         ad_accounts: [{id, urn: "urn:li:sponsoredAccount:…", name, currency, status, test}],
 *         pages: [{id, urn: "urn:li:organization:…", name}],
 *         ad_account: "urn:li:sponsoredAccount:…" | null,   // la elegida
 *         page: "urn:li:organization:…" | null,             // la elegida (la usa «Comentarios»)
 *         refresh_expires_at: ISO-8601,                     // el refresh token vence al año de autorizar
 *     }
 *
 * - Cuentas: `GET /rest/adAccounts?q=search` con las activas y en borrador del usuario (r_ads).
 *   https://learn.microsoft.com/linkedin/marketing/integrations/ads/account-structure/create-and-manage-accounts
 * - Páginas: `GET /rest/organizationAcls?q=roleAssignee&role=ADMINISTRATOR&state=APPROVED` (r_organization_admin) y el
 *   nombre con `GET /rest/organizations/{id}` [verificar que `localizedName` llegue con r_organization_admin].
 *   https://learn.microsoft.com/linkedin/marketing/community-management/organizations/organization-access-control-by-role
 */
class LinkedInAssets
{
    /** Tope de páginas a las que se les pide el nombre (una llamada por página). */
    private const MAX_PAGES = 25;

    public function __construct(private readonly LinkedInApi $api, private readonly ConnectionTokens $tokens, private readonly RecordAuditLog $audit) {}

    /**
     * Las cuentas y páginas con un token recién canjeado.
     *
     * @param  list<string>  $scopes
     * @return array{ad_accounts: list<array<string, mixed>>, pages: list<array<string, mixed>>}
     */
    public function discover(string $token, array $scopes): array
    {
        return [
            'ad_accounts' => in_array('r_ads', $scopes, true) ? $this->adAccounts($token) : [],
            'pages' => in_array('r_organization_admin', $scopes, true) ? $this->pages($token) : [],
        ];
    }

    /**
     * Lo guardado y lo elegido, para la SPA. `refresh` vuelve a pedir la lista a LinkedIn.
     *
     * @return array<string, mixed>
     */
    public function list(OAuthConnection $connection, bool $refresh = false): array
    {
        if ($refresh) {
            $found = $this->discover($this->tokens->accessToken($connection), array_values($connection->scopes ?? []));
            $assets = $connection->assets ?? [];
            $assets['linkedin'] = array_replace($connection->asset('linkedin'), $found);
            $connection->forceFill(['assets' => $assets])->save();
        }
        $data = $connection->asset('linkedin');

        return [
            'ad_accounts' => array_values((array) ($data['ad_accounts'] ?? [])),
            'pages' => array_values((array) ($data['pages'] ?? [])),
            'ad_account' => is_string($data['ad_account'] ?? null) ? $data['ad_account'] : null,
            'page' => is_string($data['page'] ?? null) ? $data['page'] : null,
        ];
    }

    /**
     * Guarda la cuenta publicitaria y la página elegidas (solo de las que autorizó la conexión). Null deja la que había y vacío la
     * quita («No usar», 0.80.0).
     *
     * @throws ConnectionError
     */
    public function choose(OAuthConnection $connection, ?string $adAccount, ?string $page, string $userId): OAuthConnection
    {
        $data = $connection->asset('linkedin');
        if ($adAccount === '') {
            $data['ad_account'] = null;
        } elseif ($adAccount !== null) {
            $account = collect((array) ($data['ad_accounts'] ?? []))->first(fn ($a) => is_array($a) && ($a['urn'] ?? null) === $adAccount);
            if (! is_array($account)) {
                throw new ConnectionError(__('Esa cuenta publicitaria no está entre las que autorizaste en LinkedIn.'), 'asset');
            }
            $data['ad_account'] = $adAccount;
        }
        if ($page === '') {
            $data['page'] = null;
        } elseif ($page !== null) {
            $found = collect((array) ($data['pages'] ?? []))->first(fn ($p) => is_array($p) && ($p['urn'] ?? null) === $page);
            if (! is_array($found)) {
                throw new ConnectionError(__('Esa página no está entre las que administras en LinkedIn.'), 'asset');
            }
            $data['page'] = $page;
        }
        $assets = $connection->assets ?? [];
        $assets['linkedin'] = $data;
        $connection->forceFill(['assets' => $assets, 'account_name' => self::label($data) ?? $connection->account_name])->save();
        $this->audit->handle('connection.linkedin_assets_chosen', $connection, ['ad_account' => $data['ad_account'] ?? null, 'page' => $data['page'] ?? null], $connection->workspace_id, null, $userId);
        // La página elegida trae sus comentarios a «Comentarios» (0.66.0).
        LinkedInPageAccount::sync($connection);

        return $connection;
    }

    /** La cuenta publicitaria elegida (`urn:li:sponsoredAccount:…`), o null. */
    public static function adAccount(OAuthConnection $connection): ?string
    {
        $urn = $connection->asset('linkedin')['ad_account'] ?? null;

        return is_string($urn) && str_starts_with($urn, 'urn:li:sponsoredAccount:') ? $urn : null;
    }

    /** La página de empresa elegida (`urn:li:organization:…`), o null. La usa «Comentarios» (`LinkedInPageAccount`). */
    public static function page(OAuthConnection $connection): ?string
    {
        $urn = $connection->asset('linkedin')['page'] ?? null;

        return is_string($urn) && str_starts_with($urn, 'urn:li:organization:') ? $urn : null;
    }

    /**
     * Al volver a conectar: la cuenta y la página que se habían elegido siguen elegidas si LinkedIn las volvió a
     * autorizar.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $now
     * @return array<array-key, mixed>
     */
    public static function keepChoice(array $before, array $now): array
    {
        foreach (['ad_account' => 'ad_accounts', 'page' => 'pages'] as $chosen => $list) {
            $previous = $before[$chosen] ?? null;
            if (($now[$chosen] ?? null) === null && is_string($previous)
                && collect((array) ($now[$list] ?? []))->contains(fn ($a) => is_array($a) && ($a['urn'] ?? null) === $previous)) {
                $now[$chosen] = $previous;
            }
        }

        return $now;
    }

    /**
     * El nombre que se muestra de la conexión: la cuenta elegida, o la primera.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function label(array $data): ?string
    {
        $accounts = array_values(array_filter((array) ($data['ad_accounts'] ?? []), 'is_array'));
        $chosen = collect($accounts)->first(fn (array $a) => ($a['urn'] ?? null) === ($data['ad_account'] ?? null)) ?? ($accounts[0] ?? null);
        if (is_array($chosen) && is_string($chosen['name'] ?? null)) {
            return $chosen['name'];
        }
        $pages = array_values(array_filter((array) ($data['pages'] ?? []), 'is_array'));

        return is_string($pages[0]['name'] ?? null) ? $pages[0]['name'] : null;
    }

    /** @return list<array<string, mixed>> */
    private function adAccounts(string $token): array
    {
        $out = [];
        $pageToken = null;
        for ($i = 0; $i < 5; $i++) {
            $query = ['q' => 'search', 'search' => '(status:(values:List(ACTIVE,DRAFT)))', 'pageSize' => 100];
            if ($pageToken !== null) {
                $query['pageToken'] = rawurlencode($pageToken);
            }
            $response = $this->api->call($token, 'get', 'adAccounts', $query);
            if (! $response->successful()) {
                throw new ConnectionError(LinkedInApi::message($response), 'asset');
            }
            foreach ((array) $response->json('elements', []) as $a) {
                $id = is_array($a) ? LinkedInApi::idOf($a['id'] ?? null) : null;
                if ($id === null) {
                    continue;
                }
                $out[] = [
                    'id' => $id,
                    'urn' => 'urn:li:sponsoredAccount:'.$id,
                    'name' => mb_substr(is_string($a['name'] ?? null) ? $a['name'] : $id, 0, 160),
                    'currency' => is_string($a['currency'] ?? null) ? $a['currency'] : null,
                    'status' => is_string($a['status'] ?? null) ? $a['status'] : null,
                    'test' => (bool) ($a['test'] ?? false),
                ];
            }
            $next = $response->json('metadata.nextPageToken');
            if (! is_string($next) || $next === '') {
                break;
            }
            $pageToken = $next;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function pages(string $token): array
    {
        $response = $this->api->call($token, 'get', 'organizationAcls', ['q' => 'roleAssignee', 'role' => 'ADMINISTRATOR', 'state' => 'APPROVED', 'count' => 100]);
        if (! $response->successful()) {
            // Sin páginas la conexión sirve igual para leads y conversiones: se sigue sin ellas.
            return [];
        }
        $ids = [];
        foreach ((array) $response->json('elements', []) as $acl) {
            $id = is_array($acl) ? LinkedInApi::idOf($acl['organization'] ?? $acl['organizationTarget'] ?? null) : null;
            if ($id !== null && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        $out = [];
        foreach (array_slice($ids, 0, self::MAX_PAGES) as $id) {
            $org = $this->api->call($token, 'get', 'organizations/'.$id);
            $name = $org->successful() ? $org->json('localizedName') : null;
            $out[] = ['id' => $id, 'urn' => 'urn:li:organization:'.$id, 'name' => is_string($name) && $name !== '' ? mb_substr($name, 0, 160) : __('Página :id', ['id' => $id])];
        }

        return $out;
    }
}
