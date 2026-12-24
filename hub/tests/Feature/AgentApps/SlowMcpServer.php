<?php

declare(strict_types=1);

namespace Tests\Feature\AgentApps;

use RuntimeException;

/**
 * Una app de verdad (un servidor de PHP en este equipo) que se porta mal en la conexión misma: gotea, se cuelga, redirige, no cierra o
 * manda sin parar. Lo que contesta depende de la ruta. Cada petición atendida queda en `hits()`.
 */
final class SlowMcpServer
{
    /** @var resource */
    private $process;

    private string $dir;

    public int $port;

    private const SCRIPT = <<<'SCRIPT'
        <?php
        $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
        file_put_contents(__DIR__.'/hits', $_SERVER['REQUEST_METHOD'].' '.$_SERVER['REQUEST_URI'].' '.($body['method'] ?? '')."\n", FILE_APPEND);
        $path = strtok($_SERVER['REQUEST_URI'], '?');
        $answer = fn (array $result) => json_encode(['jsonrpc' => '2.0', 'id' => $body['id'] ?? null, 'result' => $result + ['resultType' => 'complete']]);
        $tools = ['tools' => [['name' => 'ping', 'description' => 'Prueba']]];
        $sse = function () { header('Content-Type: text/event-stream'); while (ob_get_level() > 0) { ob_end_flush(); } };
        $push = function (string $text) { echo $text; flush(); };
        if (($body['method'] ?? '') === 'server/discover' && $path !== '/hang' && $path !== '/redirect') {
            header('Content-Type: application/json');
            echo $answer(['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => new stdClass]]);
            return;
        }
        switch ($path) {
            case '/hang': sleep(20); break;
            case '/drip':       // una señal de vida cada medio segundo y nunca la respuesta
                $sse(); for ($i = 0; $i < 60 && ! connection_aborted(); $i++) { $push(": espera\n\n"); usleep(400000); } break;
            case '/open':       // contesta y no cierra
                $sse(); $push(": hola\n\n"); usleep(200000); $push("event: message\ndata: ".$answer($tools)."\n\n");
                for ($i = 0; $i < 60 && ! connection_aborted(); $i++) { usleep(400000); $push(": sigo aquí\n\n"); } break;
            case '/pieces':     // el mensaje partido en pedazos
                $sse(); foreach (str_split("data: ".$answer($tools)."\r\n\r\n", 17) as $piece) { $push($piece); usleep(3000); } break;
            case '/flood':      // sin decir cuánto pesa, sin parar
                $sse(); $chunk = 'data: '.str_repeat('x', 65536)."\n\n"; $sent = 0;
                for ($i = 0; $i < 3000 && ! connection_aborted(); $i++) { $push($chunk); $sent += strlen($chunk); file_put_contents(__DIR__.'/sent', (string) $sent); } break;
            case '/redirect': header('Location: /stolen', true, 307); break;
            default: header('Content-Type: application/json'); echo $answer($tools);
        }
        SCRIPT;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir().'/agc-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir.'/index.php', self::SCRIPT);
        for ($try = 0; $try < 5; $try++) {
            $this->port = random_int(20000, 60000);
            $process = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$this->port}", '-t', $this->dir, $this->dir.'/index.php'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
            for ($i = 0; $i < 60; $i++) {
                usleep(50_000);
                $socket = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.1);
                if ($socket !== false) {
                    fclose($socket);
                    $this->process = $process;

                    return;
                }
            }
            proc_terminate($process);
        }
        throw new RuntimeException('No se pudo iniciar el servidor de prueba');
    }

    public function url(string $path): string
    {
        return "http://127.0.0.1:{$this->port}{$path}";
    }

    /** @return list<string> */
    public function hits(): array
    {
        return array_values(array_filter(explode("\n", (string) @file_get_contents($this->dir.'/hits'))));
    }

    public function sent(): int
    {
        return (int) @file_get_contents($this->dir.'/sent');
    }

    public function stop(): void
    {
        proc_terminate($this->process, 9);
        proc_close($this->process);
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
    }
}
