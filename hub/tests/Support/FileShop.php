<?php

namespace Tests\Support;

use App\Domain\Commerce\Feed\Actions\ConnectProductFeed;
use App\Domain\Commerce\Feed\Actions\UseProductFeed;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Una tienda sin plugin con los productos de su archivo ya en uso (0.95.0): pasa por lo mismo que cuando el dueño pega el enlace. */
trait FileShop
{
    /** @param  list<array<string, string>>|string|null  $items  sin nada, la zapatería de siempre */
    public function fileShop(Workspace $ws, User $by, array|string|null $items = null, string $host = 'mitienda.com', string $platform = 'shopify'): Site
    {
        Storage::fake('local');
        $site = $this->scriptSite($ws, $host, $platform);
        $body = is_string($items) ? $items : FeedFiles::rss($items ?? self::shoes());
        Http::fake([$host.'/productos.xml*' => fn () => Http::response($body)]);
        app(CurrentWorkspace::class)->run($ws, function () use ($site, $by, $host): void {
            $draft = app(ConnectProductFeed::class)->link($site, 'https://'.$host.'/productos.xml', $by)->refresh();
            app(UseProductFeed::class)->handle($draft);
            ProductFeed::activeFor($site) ?? throw new RuntimeException('El archivo no quedó en uso: '.json_encode($draft->refresh()->problem));
        });

        return $site->refresh();
    }

    /** De cuándo son sus productos. */
    public function fileFrom(Site $site, CarbonInterface $at): void
    {
        ProductFeed::query()->withoutGlobalScopes()->where('site_id', $site->id)->update(['data_at' => $at->copy()->utc()]);
    }

    /** @return list<array<string, string>> */
    public static function shoes(): array
    {
        $shoe = fn (string $id, string $size, string $color, string $price = '189900 COP', string $stock = 'in_stock'): array => FeedFiles::item($id, 'Tenis urbanos', $price, [
            'item_group_id' => 'TENIS', 'size' => $size, 'color' => $color, 'availability' => $stock, 'product_type' => 'Calzado > Tenis',
            'link' => 'https://mitienda.com/products/tenis-urbanos?variant='.$id, 'description' => '<p>Suela de goma y <b>plantilla suave</b>.</p>',
        ]);

        return [
            $shoe('T38N', '38', 'Negro'), $shoe('T40N', '40', 'Negro'), $shoe('T41N', '41', 'Negro', stock: 'out_of_stock'), $shoe('T40B', '40', 'Blanco', '179900 COP'),
            FeedFiles::item('TRAIL', 'Tenis de montaña', '259900 COP', ['color' => 'Gris', 'size' => '42']),
            FeedFiles::item('GORRA', 'Gorra clásica', '59900 COP', ['availability' => 'out_of_stock']),
            FeedFiles::item('BOLSO', 'Bolso de mano', '120000 COP', ['availability' => 'consultar']),
            FeedFiles::item('BUFANDA', 'Bufanda de lana', 'Consultar'),
        ];
    }
}
