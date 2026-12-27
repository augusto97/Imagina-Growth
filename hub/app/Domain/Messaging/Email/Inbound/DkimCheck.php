<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Inbound;

use App\Domain\Messaging\Support\DnsResolver;

/**
 * ¿Qué dominio firmó este correo? (0.96.0, docs/diseno/correo-que-entra.md §5; DKIM, RFC 6376 y 8463). Cualquiera puede escribir «te
 * transferimos» con el nombre de un banco; la firma del dominio no se puede inventar. Se comprueba aquí, sobre el correo entero, porque el
 * veredicto de quien lo recibe dice que **alguna** firma sirve y no de quién es.
 *
 * Es más estricta que un buzón: no vale una firma que cubra solo una parte del texto (`l=`: se le puede agregar algo debajo), ni una que
 * no cubra el remitente, ni un correo con dos remitentes, ni una llave en pruebas o de menos de 1024 bits.
 *
 * Una firma sobrevive a un reenvío automático y se pierde cuando una persona lo reenvía a mano.
 */
final class DkimCheck
{
    private const MAX_SIGNATURES = 6;

    private const DOMAIN = '/^(?=.{3,253}$)(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)+[a-z0-9-]{2,63}$/';

    /** Un reloj algo corrido no invalida nada. */
    private const CLOCK_SECONDS = 300;

    public function __construct(private readonly DnsResolver $dns) {}

    /**
     * ¿Lo firmó el dominio de quien dice que lo escribió (o el principal, o uno suyo)? Null si no: no se puede confiar en el remitente.
     */
    public function senderDomain(string $raw): ?string
    {
        $from = MailAddress::all(self::split($raw)[0]['from'] ?? null);
        if (count($from) !== 1) {
            return null;
        }
        $domain = $from[0]->domain();
        foreach ($this->check($raw) as $signature) {
            if ($signature->valid() && self::same($signature->domain, $domain)) {
                return $signature->domain;
            }
        }

        return null;
    }

    /**
     * Las cabeceras que de verdad firmó ese dominio (0.96.0): las que cubre una firma suya que vale y vienen una sola vez. Las demás las pudo
     * cambiar quien lo reenvió: con un aviso verdadero que le llegó a otra persona, por ejemplo, a quién iba dirigido.
     *
     * @return list<string> en minúsculas
     */
    public function covered(string $raw, string $domain): array
    {
        [, $fields] = self::split($raw);
        $times = array_count_values(array_map(fn (array $f): string => $f[0], $fields));
        $out = [];
        foreach ($this->check($raw) as $signature) {
            if ($signature->valid() && $signature->domain === $domain) {
                $out = [...$out, ...array_filter($signature->covers, fn (string $h): bool => ($times[$h] ?? 0) === 1)];
            }
        }

        return array_values(array_unique($out));
    }

    /** @return list<DkimSignature> cada firma del correo, con lo que se encontró */
    public function check(string $raw): array
    {
        [$first, $fields, $body] = self::split($raw);
        $out = [];
        if (! isset($first['from']) || count(array_filter($fields, fn (array $f): bool => $f[0] === 'from')) !== 1) {
            return [];
        }
        foreach ($fields as $i => [$name, $line]) {
            if ($name !== 'dkim-signature' || count($out) >= self::MAX_SIGNATURES) {
                continue;
            }
            $tags = self::tags(substr($line, strpos($line, ':') + 1));
            $domain = strtolower($tags['d'] ?? '');
            $selector = strtolower($tags['s'] ?? '');
            if (preg_match(self::DOMAIN, $domain) !== 1 || preg_match('/^[a-z0-9_](?:[a-z0-9._-]{0,120}[a-z0-9_])?$/', $selector) !== 1) {
                continue; // no dice de quién es
            }
            $out[] = new DkimSignature($domain, $selector, $this->problem($tags, $domain, $selector, $fields, $i, $body),
                array_values(array_map(fn (string $h): string => strtolower(trim($h)), explode(':', $tags['h'] ?? ''))));
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $tags
     * @param  list<array{0: string, 1: string}>  $fields
     */
    private function problem(array $tags, string $domain, string $selector, array $fields, int $own, string $body): ?string
    {
        $covered = array_map(fn (string $h): string => strtolower(trim($h)), explode(':', $tags['h'] ?? ''));
        $signature = base64_decode((string) preg_replace('/\s+/', '', $tags['b'] ?? ''), true);
        $identity = strtolower(substr((string) strrchr($tags['i'] ?? '@'.$domain, '@'), 1));
        if (($tags['v'] ?? '') !== '1' || $signature === false || $signature === '' || ! in_array('from', $covered, true)
            || ($identity !== $domain && ! str_ends_with($identity, '.'.$domain)) || ($tags['q'] ?? 'dns/txt') !== 'dns/txt') {
            return 'malformed';
        }
        $algorithm = strtolower($tags['a'] ?? '');
        if (! in_array($algorithm, ['rsa-sha256', 'ed25519-sha256'], true)) {
            return 'algorithm';
        }
        if (isset($tags['x']) && (! ctype_digit($tags['x']) || (int) $tags['x'] < now()->getTimestamp() - self::CLOCK_SECONDS)) {
            return 'expired';
        }
        [$headerWay, $bodyWay] = explode('/', strtolower($tags['c'] ?? 'simple/simple').'/simple');
        $body = self::body($body, $bodyWay === 'relaxed');
        if (isset($tags['l']) && (! ctype_digit($tags['l']) || (int) $tags['l'] < strlen($body))) {
            return 'partial';
        }
        if (! hash_equals(base64_encode(hash('sha256', $body, true)), (string) preg_replace('/\s+/', '', $tags['bh'] ?? ''))) {
            return 'body';
        }
        [$key, $problem] = $this->key($domain, $selector, str_starts_with($algorithm, 'rsa') ? 'rsa' : 'ed25519', $identity === $domain);
        if ($key === null) {
            return $problem;
        }
        $relaxed = $headerWay === 'relaxed';
        $signed = self::headers($covered, $fields, $own, $relaxed);
        $good = is_string($key)
            ? strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES && sodium_crypto_sign_verify_detached($signature, hash('sha256', $signed, true), $key)
            : openssl_verify($signed, $signature, $key, OPENSSL_ALGO_SHA256) === 1;

        return $good ? null : 'signature';
    }

    /**
     * La llave pública que el dominio publica en su DNS.
     *
     * @param  bool  $exact  firma con el dominio mismo y no con uno suyo
     * @return array{0: \OpenSSLAsymmetricKey|non-empty-string|null, 1: string}
     */
    private function key(string $domain, string $selector, string $type, bool $exact): array
    {
        foreach ($this->dns->txt($selector.'._domainkey.'.$domain) as $record) {
            $tags = self::tags($record);
            $data = (string) preg_replace('/\s+/', '', $tags['p'] ?? '');
            if ($data === '' || strtoupper($tags['v'] ?? 'DKIM1') !== 'DKIM1' || strtolower($tags['k'] ?? 'rsa') !== $type
                || (isset($tags['h']) && ! in_array('sha256', array_map(trim(...), explode(':', strtolower($tags['h']))), true))) {
                continue;
            }
            $flags = array_map(trim(...), explode(':', strtolower($tags['t'] ?? '')));
            if (in_array('y', $flags, true)) {
                return [null, 'testing'];
            }
            if (in_array('s', $flags, true) && ! $exact) {
                return [null, 'malformed'];
            }
            if ($type === 'ed25519') {
                $raw = base64_decode($data, true);

                return $raw !== false && strlen($raw) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? [$raw, ''] : [null, 'no_key'];
            }
            $pem = chunk_split($data, 64, "\n");
            // Casi todos la publican como SubjectPublicKeyInfo; el estándar decía RSAPublicKey.
            $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n{$pem}-----END PUBLIC KEY-----\n") ?: openssl_pkey_get_public("-----BEGIN RSA PUBLIC KEY-----\n{$pem}-----END RSA PUBLIC KEY-----\n");
            $about = $key !== false ? openssl_pkey_get_details($key) : false;
            if ($key === false || $about === false || ($about['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
                return [null, 'no_key'];
            }

            return (int) $about['bits'] >= 1024 ? [$key, ''] : [null, 'weak_key'];
        }

        return [null, 'no_key'];
    }

    /**
     * Las cabeceras firmadas, en el orden que dice la firma y tomando cada una de abajo hacia arriba, y la firma misma sin su valor.
     *
     * @param  list<string>  $covered
     * @param  list<array{0: string, 1: string}>  $fields
     */
    private static function headers(array $covered, array $fields, int $own, bool $relaxed): string
    {
        $places = [];
        foreach ($fields as $i => [$name]) {
            if ($i !== $own) {
                $places[$name][] = $i;
            }
        }
        $out = '';
        foreach ($covered as $name) {
            $i = isset($places[$name]) ? array_pop($places[$name]) : null;
            if ($i !== null) {
                $out .= ($relaxed ? self::relaxed($fields[$i][1]) : $fields[$i][1])."\r\n";
            }
        }
        $mine = (string) preg_replace('/((?:^|[;:])\s*b\s*=)[^;]*/s', '$1', $fields[$own][1], 1);

        return $out.($relaxed ? self::relaxed($mine) : $mine);
    }

    private static function relaxed(string $line): string
    {
        [$name, $value] = explode(':', $line, 2);

        return strtolower(rtrim($name)).':'.trim((string) preg_replace('/[ \t]+/', ' ', str_replace("\r\n", '', $value)));
    }

    private static function body(string $body, bool $relaxed): string
    {
        if ($relaxed) {
            $body = rtrim(str_replace(" \r\n", "\r\n", (string) preg_replace('/[ \t]+/', ' ', $body)), ' ');
        }
        $end = strlen($body);
        while ($end >= 2 && $body[$end - 1] === "\n" && $body[$end - 2] === "\r") {
            $end -= 2;
        }

        return $end === 0 && $relaxed ? '' : substr($body, 0, $end)."\r\n";
    }

    /**
     * @return array{0: array<string, string>, 1: list<array{0: string, 1: string}>, 2: string} la primera cabecera de cada nombre, todas
     *                                                                                          como vienen y el texto
     */
    private static function split(string $raw): array
    {
        $raw = (string) preg_replace('/(?<!\r)\n/', "\r\n", ltrim($raw, "\r\n"));
        [$head, $body] = explode("\r\n\r\n", $raw, 2) + [1 => ''];
        $fields = [];
        foreach (explode("\r\n", $head) as $line) {
            if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
                $last = array_pop($fields);
                if ($last !== null) {
                    $last[1] .= "\r\n".$line;
                    $fields[] = $last;
                }
            } elseif (preg_match('/^([!-9;-~]+)[ \t]*:/', $line, $m) === 1) {
                $fields[] = [strtolower($m[1]), $line];
            }
        }
        $first = [];
        foreach ($fields as [$name, $line]) {
            $first[$name] ??= trim(substr($line, strpos($line, ':') + 1));
        }

        return [$first, $fields, $body];
    }

    /** @return array<string, string> `v=1; a=rsa-sha256` → `['v' => '1', 'a' => 'rsa-sha256']` */
    private static function tags(string $value): array
    {
        $out = [];
        foreach (explode(';', str_replace(["\r\n", "\n"], '', $value)) as $piece) {
            $pair = explode('=', $piece, 2);
            if (isset($pair[1])) {
                $out[strtolower(trim($pair[0]))] ??= trim($pair[1]);
            }
        }

        return $out;
    }

    private static function same(string $a, string $b): bool
    {
        return $a === $b || str_ends_with($a, '.'.$b) || str_ends_with($b, '.'.$a);
    }
}
