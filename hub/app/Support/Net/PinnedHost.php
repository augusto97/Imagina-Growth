<?php

declare(strict_types=1);

namespace App\Support\Net;

/**
 * Un host ya revisado y la IP pública a la que hay que conectar (null = sin fijar: local y pruebas).
 *
 * `$spellings`: cómo puede escribirlo la URL que se envía (0.67.0, seguridad E6). curl busca la entrada de
 * CURLOPT_RESOLVE con el host tal como viene en la URL: sin distinguir mayúsculas, pero `ejemplo.com.` (con el punto
 * final) no encuentra `ejemplo.com` y vuelve a preguntar al DNS, que el atacante controla (DNS rebinding). Por eso va
 * una entrada por cada forma: sin y con el punto final, y la del nombre internacional (`tiendá.co`) además de su
 * punycode.
 */
final readonly class PinnedHost
{
    /** @param  list<string>  $spellings */
    public function __construct(public string $host, public int $port, public ?string $ip, public array $spellings = []) {}

    /** Entrada de CURLOPT_RESOLVE («host:puerto:ip»; las IPv6 van entre corchetes) del host normalizado. */
    public function curlResolve(): ?string
    {
        return $this->curlResolves()[0] ?? null;
    }

    /**
     * Las entradas de CURLOPT_RESOLVE de todas las formas del host (la normalizada primero).
     *
     * @return list<string>
     */
    public function curlResolves(): array
    {
        if ($this->ip === null || IpAddress::isIp($this->host)) {
            return [];
        }
        $ip = str_contains($this->ip, ':') ? '['.$this->ip.']' : $this->ip;
        $names = [];
        foreach ([$this->host, ...$this->spellings] as $name) {
            $name = rtrim($name, '.');
            if ($name === '' || str_contains($name, ':')) {
                continue;
            }
            $names[] = $name;
            $names[] = $name.'.';
        }

        return array_values(array_map(fn (string $name) => "{$name}:{$this->port}:{$ip}", array_unique($names)));
    }
}
