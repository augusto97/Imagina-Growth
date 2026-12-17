<?php

use App\Domain\Knowledge\Support\KnowledgeFailure;
use App\Domain\Knowledge\Support\WebFetcher;
use App\Support\Net\HostResolver;
use App\Support\Net\ResponseTooLarge;
use App\Support\Net\SafeHttp;
use App\Support\Net\SafeUrl;
use App\Support\Net\UnsafeUrl;
use Illuminate\Support\Facades\Http;

/*
 * Lo que el hub descarga de URL que eligen los clientes (0.67.0, seguridad E4 y E6): la descarga tiene un tope real de
 * bytes aunque la respuesta no diga cuánto pesa (chunked), y la IP fijada vale para cualquier forma del host de la URL
 * (con el punto final, en mayúsculas o internacional), así curl nunca vuelve a preguntarle al DNS.
 * Prefijo de las ayudas: «iob».
 */

/** @param array<string, list<string>> $answers */
function iobDns(array $answers): void
{
    app()->instance(HostResolver::class, new class($answers) extends HostResolver
    {
        /** @param array<string, list<string>> $answers */
        public function __construct(private array $answers) {}

        public function resolve(string $host): array
        {
            return $this->answers[$host] ?? [];
        }
    });
}

/** Un servidor local que responde sin Content-Length, por trozos, sin parar. Devuelve [proceso, puerto, archivo de bytes enviados]. */
function iobEndlessServer(): array
{
    $dir = sys_get_temp_dir().'/iob-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $sent = $dir.'/sent';
    file_put_contents($dir.'/index.php', '<?php
        header("Content-Type: text/html");
        $chunk = str_repeat("<p>relleno</p>", 4096);
        $total = 0;
        for ($i = 0; $i < 4000 && ! connection_aborted(); $i++) {
            echo $chunk;
            flush();
            $total += strlen($chunk);
            file_put_contents('.var_export($sent, true).', (string) $total);
        }');
    for ($try = 0; $try < 5; $try++) {
        $port = random_int(20000, 60000);
        $process = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $dir], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 50; $i++) {
            usleep(50_000);
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return [$process, $port, $sent];
            }
        }
        proc_terminate($process);
    }
    throw new RuntimeException('No se pudo iniciar el servidor de prueba');
}

it('E4: corta una respuesta chunked sin Content-Length al pasar el tope, mientras llega', function () {
    config(['igr.webhooks.allow_private_urls' => true]);
    [$process, $port, $sent] = iobEndlessServer();
    try {
        $url = "http://127.0.0.1:{$port}/";
        $started = microtime(true);
        try {
            SafeHttp::for($url, httpsOnly: false, maxBytes: 512 * 1024)->timeout(20)->get($url);
            $this->fail('Debía cortar la descarga');
        } catch (Throwable $e) {
            expect(ResponseTooLarge::in($e))->toBeTrue();
        }
        expect(microtime(true) - $started)->toBeLessThan(10.0);

        // WebFetcher (fuentes web de la base de conocimiento) lo dice como «demasiado grande».
        config(['igr-ai.knowledge.web_max_bytes' => 512 * 1024]);
        try {
            app(WebFetcher::class)->get($url);
            $this->fail('Debía cortar la descarga');
        } catch (KnowledgeFailure $e) {
            expect($e->reason)->toBe('too_large');
        }
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
    // El servidor alcanzó a mandar poco más del tope, no los ~230 MB que tenía.
    expect((int) @file_get_contents($sent))->toBeLessThan(64 * 1024 * 1024);
});

it('E4: el tope también vale para un cuerpo que ya llegó entero (y por defecto en todo SafeHttp)', function () {
    config(['igr.webhooks.allow_private_urls' => true, 'igr.outbound.max_response_mb' => 1]);
    Http::fake(['grande.test/*' => Http::response(str_repeat('a', 2 * 1024 * 1024)), 'chico.test/*' => Http::response('ok')]);

    expect(fn () => SafeHttp::for('https://grande.test/x')->get('https://grande.test/x'))->toThrow(ResponseTooLarge::class)
        ->and(SafeHttp::for('https://chico.test/x')->get('https://chico.test/x')->body())->toBe('ok');
});

it('E6: la IP fijada vale con el punto final, en mayúsculas y con el nombre internacional', function () {
    config(['igr.webhooks.allow_private_urls' => false]);
    $idn = (string) idn_to_ascii('tiendá.co', IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
    iobDns(['hooks.ejemplo.com' => ['93.184.216.34'], $idn => ['93.184.216.35']]);

    $resolve = SafeHttp::options('https://Hooks.Ejemplo.COM./x')['curl'][CURLOPT_RESOLVE];
    expect($resolve)->toContain('hooks.ejemplo.com:443:93.184.216.34', 'hooks.ejemplo.com.:443:93.184.216.34');

    $resolve = SafeHttp::options('https://tiendá.co/x')['curl'][CURLOPT_RESOLVE];
    expect($resolve)->toContain("{$idn}:443:93.184.216.35", 'tiendá.co:443:93.184.216.35');
});

it('E6: un host con caracteres que curl y el DNS leerían distinto no es una URL válida', function (string $url) {
    expect(SafeUrl::problem($url))->not->toBeNull()
        ->and(fn () => SafeHttp::options($url))->toThrow(UnsafeUrl::class);
})->with(['https://exa%6dple.com/x', 'https://ejemplo .com/x', 'https://ejemplo.com%00.evil/x', 'https://ejemplo,com/x']);
