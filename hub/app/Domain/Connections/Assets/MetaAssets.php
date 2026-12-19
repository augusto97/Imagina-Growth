<?php

declare(strict_types=1);

namespace App\Domain\Connections\Assets;

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\MetaProvider;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use Illuminate\Http\Client\Response;

/**
 * Lo que la persona autorizó en Meta (Login for Business): cuentas publicitarias, conjuntos de datos (píxeles)
 * para la Conversions API y las audiencias, y páginas con su cuenta profesional de Instagram para la bandeja.
 * Nunca devuelve tokens: el de la página se pide al conectarla (pageToken).
 * Marketing API: /me/adaccounts y /act_{id}/adspixels; páginas: /me/accounts. [verificar con la app real]
 *
 * Cada parte va por su lado (0.52.1): si Meta no entrega las cuentas publicitarias (la conexión no tiene los permisos
 * de anuncios o la app todavía no tiene el acceso avanzado), las páginas igual se muestran para Messenger e Instagram,
 * y al revés. Lo que falló va en `problems` con el mensaje de Meta. Con el token de un usuario del sistema,
 * `/me/accounts` puede volver vacío aunque la persona haya elegido páginas: entonces se usan las páginas que dice
 * `debug_token` (`granular_scopes[].target_ids`, guardadas al conectar en `assets.granted`).
 *
 * 0.69.9: los conjuntos de datos se piden para todas las cuentas publicitarias (antes solo las primeras 25), de a 50
 * cuentas por petición con la Batch API, y un token vencido (190 o 102, que Meta manda con HTTP 400) se reconoce como
 * vencido y pide volver a conectar.
 */
final class MetaAssets
{
    private const MAX_GRANTED_PAGES = 25;

    /** Cualquiera de los dos deja leer las cuentas publicitarias (`/me/adaccounts`). */
    private const ADS_SCOPES = ['ads_management', 'ads_read'];

    /** Permisos cuyos `target_ids` son páginas. */
    private const PAGE_SCOPES = ['pages_show_list', 'pages_messaging', 'pages_manage_metadata', 'pages_read_engagement', 'pages_manage_ads'];

    /** Sin estos no se lee la cuenta de Instagram de la página ni sus mensajes (los de los comentarios no hacen falta para eso). */
    public const INSTAGRAM_MESSAGING_SCOPES = ['pages_show_list', 'pages_manage_metadata', 'instagram_basic', 'instagram_manage_messages'];

    /**
     * Lo que necesita cada canal de la bandeja (la SPA dice cuál falta y pide volver a conectar). Instagram también los
     * de sus comentarios y las respuestas por privado (0.69.9): `instagram_manage_comments` y `pages_read_engagement`
     * («comments … instagram_basic, instagram_manage_comments, pages_manage_metadata, pages_read_engagement,
     * pages_show_list», Instagram Webhooks).
     */
    public const CHANNEL_SCOPES = [
        'messenger' => ['pages_show_list', 'pages_manage_metadata', 'pages_messaging'],
        'instagram' => [...self::INSTAGRAM_MESSAGING_SCOPES, 'instagram_manage_comments', 'pages_read_engagement'],
    ];

    public function __construct(private readonly ConnectionTokens $tokens, private readonly MetaProvider $meta = new MetaProvider) {}

    /**
     * @return array{ad_accounts: list<array<string, mixed>>, datasets: list<array<string, mixed>>, pages: list<array<string, mixed>>,
     *     problems: list<array{part: string, message: string, code?: string}>, missing: array<string, list<string>>}
     */
    public function list(OAuthConnection $connection): array
    {
        $token = $this->tokens->accessToken($connection);
        $problems = [];
        $accounts = [];
        $datasets = [];
        $blocked = self::adsBlocker($connection);
        if ($blocked !== null) {
            // Sin el permiso de anuncios no se le pregunta a Meta: respondería «(#200) Missing Permissions» (0.59.2).
            $problems[] = ['part' => 'ads', 'code' => $blocked, 'message' => $blocked === 'ads_scope'
                ? __('La conexión no trae el permiso de anuncios (ads_read o ads_management).')
                : __('Al conectar no se eligió ninguna cuenta publicitaria.')];
        }
        try {
            foreach ($blocked !== null ? [] : $this->pages('me/adaccounts', ['fields' => 'id,account_id,name,currency', 'limit' => 100], $token) as $row) {
                $accounts[] = ['id' => (string) ($row['account_id'] ?? preg_replace('/^act_/', '', (string) ($row['id'] ?? ''))), 'name' => (string) ($row['name'] ?? ''), 'currency' => isset($row['currency']) ? (string) $row['currency'] : null];
            }
            $datasets = $this->datasets($accounts, $token);
        } catch (ConnectionError $e) {
            if ($e->permanent) {
                throw $e; // el token ya no sirve: hay que volver a conectar (lo dice la pantalla)
            }
            $problems[] = ['part' => 'ads', 'code' => 'ads_access', 'message' => $e->getMessage()];
        }
        [$pages, $pageProblem] = $this->pageList($connection, $token);
        if ($pageProblem !== null) {
            $problems[] = ['part' => 'pages', 'message' => $pageProblem];
        }

        return ['ad_accounts' => $accounts, 'datasets' => array_values($datasets), 'pages' => $pages, 'problems' => $problems, 'missing' => self::missingFor($connection)];
    }

    /**
     * Las páginas que autorizó la conexión, con su cuenta de Instagram si se puede leer. Devuelve también el mensaje
     * de Meta si no se pudo leer ninguna (null si salió bien, aunque no haya páginas). También la usa Lead Ads.
     *
     * @return array{0: list<array{id: string, name: string, instagram: array{id: string, username: string|null}|null}>, 1: string|null}
     */
    public function pageList(OAuthConnection $connection, ?string $token = null): array
    {
        $token ??= $this->tokens->accessToken($connection);
        $problem = null;
        $rows = [];
        try {
            $rows = $this->pages('me/accounts', ['fields' => 'id,name,instagram_business_account{id,username}', 'limit' => 100], $token);
        } catch (ConnectionError $e) {
            if ($e->permanent) {
                throw $e;
            }
            // Sin `instagram_basic` Meta puede rechazar toda la lista por ese campo: se pide otra vez sin Instagram.
            try {
                $rows = $this->pages('me/accounts', ['fields' => 'id,name', 'limit' => 100], $token);
            } catch (ConnectionError $again) {
                if ($again->permanent) {
                    throw $again;
                }
                $problem = $again->getMessage();
            }
        }
        $pages = [];
        foreach ($rows as $row) {
            $page = self::pageRow($row);
            if ($page !== null) {
                $pages[$page['id']] = $page;
            }
        }
        // Las páginas que dice debug_token y /me/accounts no trajo (token de usuario del sistema).
        foreach (array_slice(self::grantedPageIds($connection), 0, self::MAX_GRANTED_PAGES) as $id) {
            if (isset($pages[$id])) {
                continue;
            }
            $response = $this->meta->get($id, ['fields' => 'id,name,instagram_business_account{id,username}'], $token);
            if (! $response->successful()) {
                $response = $this->meta->get($id, ['fields' => 'id,name'], $token);
            }
            $page = $response->successful() ? self::pageRow((array) $response->json()) : null;
            if ($page !== null) {
                $pages[$page['id']] = $page;
            } elseif ($problem === null && $pages === []) {
                $problem = MetaProvider::errorMessage($response);
            }
        }

        return [array_values($pages), $pages === [] ? $problem : null];
    }

    /**
     * Token de la página (para Messenger e Instagram) con su cuenta de Instagram. Con un token de usuario del
     * sistema, el de la página tampoco vence. Instagram se pide aparte: sin sus permisos, Messenger igual conecta.
     *
     * @return array{id: string, name: string, access_token: string, instagram_id: string|null}
     */
    public function pageToken(OAuthConnection $connection, string $pageId): array
    {
        $token = $this->tokens->accessToken($connection);
        $response = $this->meta->get($pageId, ['fields' => 'id,name,access_token'], $token);
        $access = $response->json('access_token');
        if (! $response->successful() || ! is_string($access) || $access === '') {
            throw new ConnectionError(__('Meta no entregó el acceso a esa página: :msg', ['msg' => self::pageError($response)]), 'asset');
        }
        $instagram = $this->meta->get($pageId, ['fields' => 'instagram_business_account{id}'], $token);
        $igId = $instagram->successful() ? $instagram->json('instagram_business_account.id') : null;

        return [
            'id' => (string) $response->json('id', $pageId),
            'name' => (string) $response->json('name', ''),
            'access_token' => $access,
            'instagram_id' => is_scalar($igId) ? (string) $igId : null,
        ];
    }

    /**
     * Por qué no se pueden leer las cuentas publicitarias sin preguntarle a Meta (0.59.2): `ads_scope` si la conexión no
     * trae `ads_read` ni `ads_management` (la persona no lo aceptó o la configuración de inicio de sesión de la app no lo
     * pide) y `ads_none_picked` si los trae sin ninguna cuenta elegida (`granular_scopes` con `target_ids` vacío); null si
     * hay que preguntar.
     */
    public static function adsBlocker(OAuthConnection $connection): ?string
    {
        $scopes = array_values(array_filter(self::ADS_SCOPES, fn (string $scope) => $connection->hasScope($scope)));
        if ($scopes === []) {
            return 'ads_scope';
        }
        $granted = $connection->asset('granted');
        foreach ($scopes as $scope) {
            // Sin la clave (o null) Meta no dijo cuáles: todas. Una lista vacía es que no eligió ninguna.
            if (! array_key_exists($scope, $granted) || ! is_array($granted[$scope]) || $granted[$scope] !== []) {
                return null;
            }
        }

        return 'ads_none_picked';
    }

    /**
     * Los permisos que le faltan a la conexión para cada canal de la bandeja.
     *
     * @return array<string, list<string>>
     */
    public static function missingFor(OAuthConnection $connection): array
    {
        $out = [];
        foreach (self::CHANNEL_SCOPES as $channel => $scopes) {
            $out[$channel] = array_values(array_filter($scopes, fn (string $scope) => ! $connection->hasScope($scope)));
        }

        return $out;
    }

    /** @return list<string> los IDs de página de `granular_scopes` (solo los que Meta lista; sin lista = todas, no se sabe cuáles) */
    public static function grantedPageIds(OAuthConnection $connection): array
    {
        $granted = $connection->asset('granted');
        $ids = [];
        foreach (self::PAGE_SCOPES as $scope) {
            foreach ((array) ($granted[$scope] ?? []) as $id) {
                if (is_scalar($id) && preg_match('/^\d{5,30}$/', (string) $id) === 1) {
                    $ids[(string) $id] = true;
                }
            }
        }

        // Las claves numéricas de un array de PHP vuelven como enteros: se pasan otra vez a texto.
        return array_map(strval(...), array_keys($ids));
    }

    /**
     * @param  array<mixed>  $row
     * @return array{id: string, name: string, instagram: array{id: string, username: string|null}|null}|null
     */
    private static function pageRow(array $row): ?array
    {
        $id = $row['id'] ?? null;
        if (! is_scalar($id) || (string) $id === '') {
            return null;
        }
        $ig = (array) ($row['instagram_business_account'] ?? []);

        return [
            'id' => (string) $id,
            'name' => (string) ($row['name'] ?? $id),
            'instagram' => isset($ig['id']) && is_scalar($ig['id']) ? ['id' => (string) $ig['id'], 'username' => isset($ig['username']) && is_string($ig['username']) ? $ig['username'] : null] : null,
        ];
    }

    /** El mensaje de Meta con lo que suele faltar cuando no entrega el token de la página. */
    private static function pageError(Response $response): string
    {
        $code = $response->json('error.code');
        $message = MetaProvider::errorMessage($response);
        if (in_array($code, [10, 200, 210, 230, 283, 298], true)) {
            return $message.' — '.__('La página no quedó con permiso para la app: vuelve a conectar Meta y, al elegir las páginas, marca esta.');
        }

        return $message;
    }

    /**
     * Los conjuntos de datos (píxeles) de todas las cuentas publicitarias, de a `MetaProvider::BATCH_MAX` cuentas por
     * petición. Una cuenta que Meta no deja leer se salta, como antes; un token vencido corta todo.
     *
     * @param  list<array{id: string, name: string, currency: string|null}>  $accounts
     * @return array<string, array{id: string, name: string, ad_account_id: string}>
     */
    private function datasets(array $accounts, string $token): array
    {
        $datasets = [];
        foreach (array_chunk($accounts, MetaProvider::BATCH_MAX) as $chunk) {
            $response = $this->meta->batch(array_map(fn (array $account) => [
                'method' => 'GET',
                'relative_url' => 'act_'.$account['id'].'/adspixels?'.http_build_query(['fields' => 'id,name', 'limit' => 100]),
            ], $chunk), $token);
            if (! $response->successful()) {
                if (MetaProvider::tokenExpired($response)) {
                    throw new ConnectionError(__('Meta no entregó la lista: :msg', ['msg' => MetaProvider::errorMessage($response)]), 'expired', true);
                }

                continue;
            }
            foreach ((array) $response->json() as $i => $item) {
                $account = $chunk[$i] ?? null;
                if ($account === null || ! is_array($item) || (int) ($item['code'] ?? 0) !== 200 || ! is_string($item['body'] ?? null)) {
                    continue;
                }
                $body = json_decode($item['body'], true);
                foreach ((array) (is_array($body) ? ($body['data'] ?? []) : []) as $row) {
                    $id = is_array($row) && is_scalar($row['id'] ?? null) ? (string) $row['id'] : '';
                    if ($id !== '' && ! isset($datasets[$id])) {
                        $datasets[$id] = ['id' => $id, 'name' => (string) ($row['name'] ?? $id), 'ad_account_id' => $account['id']];
                    }
                }
            }
        }

        return $datasets;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    private function pages(string $path, array $query, string $token, bool $strict = true): array
    {
        $out = [];
        $response = $this->meta->get($path, $query, $token);
        for ($page = 0; $page < 5; $page++) {
            if (! $response->successful()) {
                // Un token vencido no es un problema de esta lista: hay que volver a conectar (190 llega con HTTP 400).
                $expired = MetaProvider::tokenExpired($response);
                if ($strict || $expired) {
                    throw new ConnectionError(__('Meta no entregó la lista: :msg', ['msg' => MetaProvider::errorMessage($response)]), $expired ? 'expired' : 'provider', $expired);
                }

                return $out;
            }
            foreach ((array) $response->json('data', []) as $row) {
                if (is_array($row)) {
                    $out[] = $row;
                }
            }
            $after = $response->json('paging.cursors.after');
            if (! is_string($after) || $response->json('paging.next') === null) {
                break;
            }
            $response = $this->meta->get($path, $query + ['after' => $after], $token);
        }

        return $out;
    }
}
