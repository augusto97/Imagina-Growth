<?php

use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteConfig;
use App\Domain\Sites\Web\WebBundles;
use App\Domain\Sites\Web\WebLineFile;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\MeasurementFixtures;

/*
 * `web.js`, lo que carga la línea de código, y los archivos que pide después (0.95.0, docs/api-connector.md §8.5): la configuración que en
 * WordPress imprime el plugin sale del mismo lugar, y nada de esto puede ensuciar ni demorar la web del cliente.
 */

uses(MeasurementFixtures::class);

beforeEach(function () {
    config(['app.url' => 'https://panel.test', 'igr.urls.ingest' => 'https://panel.test']);
    $this->useIngestInfrastructure();
    $this->ws = $this->workspaceFor($this->userWith2fa(), 'Ropa Demo');
    $this->shop = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
});

/** Lo que el hub le puso a `web.js`: sus direcciones (`d`), dónde está `igr-web.js` (`s`) y la configuración (`c`). */
function webLineData(TestResponse $file): array
{
    $js = (string) $file->getContent();
    $start = strpos($js, '{"d":');
    expect($start)->not->toBeFalse();
    for ($end = $start; ($end = strpos($js, '}', $end + 1)) !== false;) {
        $data = json_decode(substr($js, $start, $end - $start + 1), true);
        if (is_array($data)) {
            return $data;
        }
    }
    throw new RuntimeException('web.js no trae la configuración: '.$js);
}

it('trae la configuración de esa web y carga lo demás: igual para todos, sin cookies y con cinco minutos de caché', function () {
    $file = $this->get('/p/'.$this->shop->public_key.'/web.js')->assertOk();
    $data = webLineData($file);
    $base = 'https://panel.test/p/'.$this->shop->public_key;

    expect($data['d'])->toBe(['mitienda.com', 'www.mitienda.com'])
        ->and($data['s'])->toBe('https://panel.test/p/js/'.WebBundles::version().'/igr-web.js')
        ->and($data['c'])->toBe([
            'siteId' => $this->shop->publicId(), 'siteKey' => $this->shop->public_key, 'endpoint' => 'https://panel.test/v1/b', 'platform' => 'web', 'web' => 'shopify',
            'consentMode' => 'auto', 'country' => 'CO', 'currency' => 'COP',
            'waRef' => ['enabled' => false, 'format' => '{text} (ref: {token})', 'numbers' => [], 'widgets' => true],
            'widgetsUrl' => $base.'/widgets.json', 'widgetsJs' => 'https://panel.test/p/js/'.WebBundles::version().'/igr-widgets.js',
        ])
        ->and($file->headers->get('Content-Type'))->toBe('text/javascript; charset=utf-8')
        ->and($file->headers->getCookies())->toBe([])
        ->and($file->headers->get('Cross-Origin-Resource-Policy'))->toBe('cross-origin')
        ->and($file->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($file->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')->toContain('stale-while-revalidate=')->toContain('stale-if-error=');

    // Otra persona, desde otra red y con sus cookies, recibe el mismo archivo.
    $other = $this->withHeaders(['User-Agent' => 'Otro/1.0', 'Cookie' => 'a=1', 'CF-IPCountry' => 'MX', 'Origin' => 'https://mitienda.com'])->get('/p/'.$this->shop->public_key.'/web.js');
    expect($other->getContent())->toBe($file->getContent())->and((string) $other->headers->get('Vary'))->not->toContain('Origin')->not->toContain('Cookie');

    // Y si ya lo tiene, no lo baja otra vez.
    $this->withHeaders(['If-None-Match' => (string) $file->headers->get('ETag')])->get('/p/'.$this->shop->public_key.'/web.js')->assertStatus(304);
});

it('con todo encendido pesa menos de 2 KB', function () {
    app(CurrentWorkspace::class)->run($this->ws, function (): void {
        foreach (range(1, 12) as $i) {
            ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA '.$i, 'identity' => '+57300'.random_int(1000000, 9999999), 'status' => 'active']);
        }
    });
    $this->destination($this->ws, Platform::Meta, ['pixel_id' => '1234567890123456']);
    $this->destination($this->ws, Platform::TikTok, ['pixel_id' => 'CABC1234567890DEFGHI']);
    $this->ws->forceFill(['privacy_policy_url' => 'https://mitienda.com/politicas/tratamiento-de-datos-personales-y-cookies', 'settings' => ['consent_mode' => 'strict']])->save();
    $this->shop->forceFill(['domains' => array_map(fn (int $i) => bin2hex(random_bytes(6)).'.mitienda-de-ejemplo.com', range(1, 10))])->save();

    $file = $this->get('/p/'.$this->shop->public_key.'/web.js')->assertOk();
    $config = webLineData($file)['c'];

    expect($config['waRef']['numbers'])->toHaveCount(10)->and($config['pixels'])->toHaveCount(2)->and($config['banner'])->toHaveCount(5)
        ->and(strlen((string) gzencode((string) $file->getContent(), 6)))->toBeLessThan(2048);
});

it('con una clave que no existe, desconectada, quitada o de una web con el plugin responde un archivo vacío y no un error', function (Closure $key) {
    $file = $this->get('/p/'.$key->call($this).'/web.js')->assertOk();

    expect($file->getContent())->toBe('')->and($file->headers->get('Content-Type'))->toBe('text/javascript; charset=utf-8')
        ->and($file->headers->get('Cache-Control'))->toContain('max-age=300');
})->with([
    'no existe' => [fn () => 'pk_'.str_repeat('z', 32)],
    'mal escrita' => [fn () => 'otra-cosa'],
    'desconectada' => [function () {
        $this->shop->forceFill(['status' => Site::STATUS_DISCONNECTED])->save();

        return $this->shop->public_key;
    }],
    'quitada' => [function () {
        $this->shop->forceFill(['status' => Site::STATUS_PENDING, 'removed_at' => now()])->save();

        return $this->shop->public_key;
    }],
    'con el plugin' => [fn () => $this->connectedSite($this->ws, 'tienda.co')[0]->public_key],
]);

it('la que se acaba de crear ya la recibe: es como se ve por primera vez', function () {
    $this->shop->forceFill(['status' => Site::STATUS_PENDING, 'connected_at' => null, 'script_seen_at' => null])->save();

    expect(webLineData($this->get('/p/'.$this->shop->public_key.'/web.js'))['c']['siteKey'])->toBe($this->shop->public_key);
});

it('las direcciones van en minúsculas, como las compara el navegador', function () {
    $this->shop->forceFill(['domains' => ['MiTienda.com', 'WWW.MiTienda.com', 'mitienda.com']])->save();

    expect(webLineData($this->get('/p/'.$this->shop->public_key.'/web.js'))['d'])->toBe(['mitienda.com', 'www.mitienda.com']);
});

it('lo que se ajusta en el panel llega solo a los pocos minutos, sin volver a pegar nada', function () {
    $url = '/p/'.$this->shop->public_key.'/web.js';
    expect(webLineData($this->get($url))['c'])->not->toHaveKeys(['banner', 'pixels', 'pixelsJs']);

    app(CurrentWorkspace::class)->run($this->ws, function (): void {
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Ventas', 'identity' => '+57 300 123 4567', 'status' => 'active', 'is_default' => true]);
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Viejo', 'identity' => '+573009999999', 'status' => 'disconnected']);
    });
    $this->destination($this->ws, Platform::Meta, ['pixel_id' => '123456789012345']);
    $this->destination($this->ws, Platform::TikTok, ['pixel_id' => 'CABC1234567890', 'mode' => DestinationMode::ServerOnly]);
    $this->ws->forceFill(['privacy_policy_url' => 'https://mitienda.com/privacidad', 'country' => 'MX', 'settings' => ['consent_mode' => 'strict']])->save();
    $this->shop->forceFill(['currency' => 'MXN'])->save();
    $this->travel(2)->minutes();
    $config = webLineData($this->get($url))['c'];

    expect($config['consentMode'])->toBe('strict')->and($config['country'])->toBe('MX')->and($config['currency'])->toBe('MXN')
        ->and($config['pixels'])->toBe(['meta' => '123456789012345'])->and($config['pixelsJs'])->toEndWith('/igr-pixels.js')
        ->and($config['waRef'])->toBe(['enabled' => true, 'format' => '{text} (ref: {token})', 'numbers' => ['573001234567'], 'widgets' => true])
        // En estricto, sin un aviso que leer, sale el nuestro: si no, nadie podría aceptar.
        ->and($config['banner'])->toBe([
            'text' => 'Usamos cookies para medir las visitas y mostrarte ofertas que te interesen. Puedes aceptarlas o seguir solo con las necesarias.',
            'accept' => 'Aceptar', 'reject' => 'Solo las necesarias', 'privacyUrl' => 'https://mitienda.com/privacidad', 'privacyLabel' => 'Política de privacidad',
        ]);
});

it('con la marca de la agencia todo sale de su dominio, y los eventos de su propio servidor si lo tienen', function () {
    DB::table('custom_domains')->insert(['id' => (string) str()->ulid(), 'account_id' => $this->ws->account_id, 'workspace_id' => null, 'host' => 'app.agencia.test', 'purpose' => 'booking', 'verification_token' => 'x',
        'status' => 'verified', 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $url = '/p/'.$this->shop->public_key.'/web.js';
    $file = $this->get($url);

    expect((string) $file->getContent())->not->toContain('panel.test')->and(webLineData($file)['c']['endpoint'])->toBe('https://app.agencia.test/v1/b');

    config(['igr.urls.ingest' => 'https://eventos.test']);
    $this->travel(2)->minutes();
    expect(webLineData($this->get($url))['c']['endpoint'])->toBe('https://eventos.test/v1/b');
});

it('una red que lo pide sin parar deja de recibirlo, sin que su navegador guarde el archivo vacío', function () {
    foreach (range(1, WebLineFile::PER_MINUTE) as $i) {
        $this->get('/p/'.$this->shop->public_key.'/web.js');
    }
    $file = $this->get('/p/'.$this->shop->public_key.'/web.js')->assertOk();
    expect($file->getContent())->toBe('')->and($file->headers->get('Cache-Control'))->toContain('no-store');

    // Las demás siguen igual.
    $this->call('GET', '/p/'.$this->shop->public_key.'/web.js', server: ['REMOTE_ADDR' => '190.20.30.40']);
    expect(webLineData($this->call('GET', '/p/'.$this->shop->public_key.'/web.js', server: ['REMOTE_ADDR' => '190.20.30.40']))['c']['siteKey'])->toBe($this->shop->public_key);
});

it('los archivos que carga se guardan un año en su versión y se dejan usar desde otra web', function () {
    $current = $this->get('/p/js/'.WebBundles::version().'/igr-web.js')->assertOk();
    expect($current->headers->get('Cache-Control'))->toContain('max-age=31536000')->toContain('immutable')
        ->and($current->headers->get('Content-Type'))->toBe('text/javascript; charset=utf-8')
        ->and($current->headers->get('Cross-Origin-Resource-Policy'))->toBe('cross-origin')->and($current->headers->getCookies())->toBe([]);

    // La versión de antes, que alguien todavía tiene en caché, recibe la de hoy y no la guarda un año.
    expect($this->get('/p/js/000000000000/igr-web.js')->assertOk()->headers->get('Cache-Control'))->toContain('max-age=300')->not->toContain('immutable');

    // El runtime arma la dirección de cada familia cambiando el nombre: todas tienen que estar.
    foreach (['igr-widgets.js', 'igr-banner.js', 'igr-pixels.js', 'igr-w-chat.js', 'igr-w-wa.js', 'igr-w-capture.js', 'igr-w-wheel.js', 'igr-w-quiz.js', 'igr-w-quote.js', 'igr-w-verify.js'] as $file) {
        $this->get('/p/js/'.WebBundles::version().'/'.$file)->assertOk();
    }
    // Y nada más: ni la plantilla de la línea ni lo que ahí no funciona.
    foreach (['igr-line.js', 'igr-w-store.js', 'igr-push.js', 'tracker.min.js', '..%2F..%2F.env'] as $file) {
        expect($this->get('/p/js/'.WebBundles::version().'/'.$file)->status())->toBeIn([404, 405]);
    }
});

it('un ajuste nuevo del plugin obliga a decidir si también vale en la línea', function () {
    $config = app(CurrentWorkspace::class)->run($this->ws, fn () => app(SiteConfig::class)->for($this->shop, $this->ws));
    $sent = [];
    foreach ($config as $section => $value) {
        $sent = [...$sent, ...(in_array($section, ['push', 'help'], true) ? [$section] : array_map(fn (string $k) => $section.'.'.$k, array_keys($value)))];
    }
    $known = [...WebLineFile::SHARED, ...array_merge(...array_values(WebLineFile::NOT_HERE))];
    sort($sent);
    sort($known);

    expect($known)->toBe($sent);
});
