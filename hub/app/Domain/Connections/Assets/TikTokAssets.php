<?php

declare(strict_types=1);

namespace App\Domain\Connections\Assets;

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\TikTokProvider;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;

/**
 * Anunciantes que autorizaron la app (`/oauth2/advertiser/get/`) y los píxeles de cada uno (`/pixel/list/`, `pixels`
 * con `pixel_code` y `pixel_name`, de a 20 por página según la API v1.3) para la Events API y las audiencias.
 */
final class TikTokAssets
{
    public const PIXELS_PER_PAGE = 20;

    public const MAX_PIXEL_PAGES = 10;

    public function __construct(private readonly ConnectionTokens $tokens, private readonly TikTokProvider $tiktok = new TikTokProvider) {}

    /** @return array{advertisers: list<array{id: string, name: string}>} */
    public function list(OAuthConnection $connection): array
    {
        $response = $this->tiktok->advertisers($this->tokens->accessToken($connection));
        if (! TikTokProvider::ok($response)) {
            throw new ConnectionError(__('TikTok no entregó los anunciantes: :msg', ['msg' => TikTokProvider::errorMessage($response)]), 'provider');
        }
        $out = [];
        foreach ((array) $response->json('data.list', []) as $row) {
            if (is_array($row) && isset($row['advertiser_id'])) {
                $out[] = ['id' => (string) $row['advertiser_id'], 'name' => (string) ($row['advertiser_name'] ?? $row['advertiser_id'])];
            }
        }

        return ['advertisers' => $out];
    }

    /** @return list<array{id: string, name: string}> */
    public function pixels(OAuthConnection $connection, string $advertiserId): array
    {
        $this->assertAdvertiser($connection, $advertiserId);
        $token = $this->tokens->accessToken($connection);
        $out = [];
        $page = 1;
        do {
            // `page_size` va de 1 a 20: con más píxeles, antes solo se veían los primeros 20 (0.69.7).
            $response = $this->tiktok->call('get', 'pixel/list/', ['advertiser_id' => $advertiserId, 'page' => $page, 'page_size' => self::PIXELS_PER_PAGE], $token);
            if (! TikTokProvider::ok($response)) {
                throw new ConnectionError(__('TikTok no entregó los píxeles: :msg', ['msg' => TikTokProvider::errorMessage($response)]), 'provider');
            }
            foreach ((array) $response->json('data.pixels', []) as $row) {
                if (is_array($row) && isset($row['pixel_code'])) {
                    $out[] = ['id' => (string) $row['pixel_code'], 'name' => (string) ($row['pixel_name'] ?? $row['pixel_code'])];
                }
            }
            $pages = (int) $response->json('data.page_info.total_page', 1);
            $page++;
        } while ($page <= min($pages, self::MAX_PIXEL_PAGES));

        return $out;
    }

    /**
     * El anunciante tiene que estar entre los que autorizaron esta conexión. Si no está en lo guardado al conectar, se
     * pregunta a TikTok (pudo autorizar otro después) y se guarda la lista nueva; antes, una lista vacía dejaba pasar
     * cualquier ID (0.69.7).
     */
    public function assertAdvertiser(OAuthConnection $connection, string $advertiserId): void
    {
        $ids = array_values(array_map('strval', $connection->asset('advertiser_ids')));
        if (in_array($advertiserId, $ids, true)) {
            return;
        }
        $live = array_values(array_map(fn (array $a) => $a['id'], $this->list($connection)['advertisers']));
        if ($live !== $ids) {
            $connection->forceFill(['assets' => array_merge((array) $connection->assets, ['advertiser_ids' => $live])])->save();
        }
        if (! in_array($advertiserId, $live, true)) {
            throw new ConnectionError(__('Ese anunciante no está entre los que autorizaste en TikTok.'), 'asset');
        }
    }
}
