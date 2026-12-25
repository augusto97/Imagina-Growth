<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

/**
 * Lo que una web deja cargar (0.95.0): su Content-Security-Policy, de la cabecera y de la página, leída como la lee el navegador. Con el código bien
 * pegado y una regla que no nos nombra, no aparece nada y nadie sabe por qué: aquí se dice qué parte lo impide y a qué dirección hay que dejar.
 */
final class PageRules
{
    /** La regla que se mira primero y las que la reemplazan si no está. Se nombra la segunda: es la que casi todas usan. */
    private const FILE = ['script-src-elem', 'script-src', 'default-src'];

    private const SEND = ['connect-src', 'default-src'];

    /**
     * @param  string  $header  la cabecera; varias van separadas por comas
     * @param  string  $page  la dirección de la página, para `'self'`
     * @param  list<string>  $files  los archivos que carga
     * @param  list<string>  $sends  a dónde manda y pregunta
     * @param  string|null  $nonce  la clave de un solo uso que la web le puso a la etiqueta
     * @return array{script-src?: list<string>, connect-src?: list<string>} lo que no deja, por parte y con la dirección que hay que permitir
     */
    public static function blocked(string $header, string $html, string $page, array $files, array $sends, ?string $nonce = null): array
    {
        $policies = array_values(array_filter(array_map(self::parse(...), [...explode(',', $header), ...self::inPage($html)])));
        $out = [];
        foreach (['script-src' => [self::FILE, $files, $nonce], 'connect-src' => [self::SEND, $sends, null]] as $part => [$chain, $urls, $key]) {
            $origins = [];
            foreach ($urls as $url) {
                foreach ($policies as $policy) {
                    if (! self::allows($policy, $chain, $url, $page, $key)) {
                        $origins[] = self::origin($url);

                        break;
                    }
                }
            }
            if ($origins !== []) {
                $out[$part] = array_values(array_unique($origins));
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function inPage(string $html): array
    {
        $found = [];
        foreach (preg_match_all('~<meta\b[^>]*>~i', $html, $tags) > 0 ? $tags[0] : [] as $tag) {
            if (preg_match('~http-equiv\s*=\s*["\']?content-security-policy["\'\s>]~i', $tag) === 1 && preg_match('~\bcontent\s*=\s*(["\'])(.*?)\1~is', $tag, $content) === 1) {
                $found[] = html_entity_decode($content[2], ENT_QUOTES | ENT_HTML5);
            }
        }

        return $found;
    }

    /** @return array<string, list<string>> cada parte con lo que deja; si se repite, vale la primera */
    private static function parse(string $policy): array
    {
        $out = [];
        foreach (explode(';', $policy) as $rule) {
            $words = preg_split('/\s+/', trim($rule), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $name = strtolower((string) array_shift($words));
            if ($name !== '' && ! isset($out[$name])) {
                $out[$name] = $words;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, list<string>>  $policy
     * @param  list<string>  $chain
     */
    private static function allows(array $policy, array $chain, string $url, string $page, ?string $nonce): bool
    {
        foreach ($chain as $part) {
            if (! isset($policy[$part])) {
                continue;
            }
            $sources = $policy[$part];
            if ($nonce !== null && in_array("'nonce-".$nonce."'", $sources, true)) {
                return true;
            }
            // Con `strict-dynamic` el navegador no mira las direcciones: solo entra lo que trae la clave.
            if ($part !== 'connect-src' && in_array("'strict-dynamic'", array_map('strtolower', $sources), true)) {
                return false;
            }
            foreach ($sources as $source) {
                if (self::matches($source, $url, $page)) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    private static function matches(string $source, string $url, string $page): bool
    {
        $source = trim($source);
        if ($source === '*') {
            return true;
        }
        if (strtolower($source) === "'self'") {
            return self::origin($url) === self::origin($page);
        }
        if (preg_match('~^([a-z][a-z0-9+.\-]*):$~i', $source, $scheme) === 1) {
            return strtolower($scheme[1]) === parse_url($url, PHP_URL_SCHEME) || (strtolower($scheme[1]) === 'http' && str_starts_with($url, 'https:'));
        }
        if (preg_match('~^(?:([a-z][a-z0-9+.\-]*)://)?([^/:\'\s]+)(?::(\d+|\*))?(/[^?#]*)?$~i', $source, $m) !== 1) {
            return false;
        }
        $to = parse_url($url);
        $scheme = strtolower($m[1]);
        $host = strtolower($m[2]);
        $target = strtolower((string) ($to['host'] ?? ''));
        $port = (string) ($to['port'] ?? (($to['scheme'] ?? '') === 'http' ? 80 : 443));
        if ($scheme !== '' && $scheme !== ($to['scheme'] ?? '') && ! ($scheme === 'http' && ($to['scheme'] ?? '') === 'https')) {
            return false;
        }
        if ($host !== $target && ! ($host === '*' || (str_starts_with($host, '*.') && str_ends_with($target, substr($host, 1))))) {
            return false;
        }
        $wanted = $m[3] ?? '';
        if ($wanted !== '*' && ($wanted !== '' ? $wanted !== $port : ! in_array($port, ['80', '443'], true) && isset($to['port']))) {
            return false;
        }
        $path = $m[4] ?? '';

        return $path === '' || $path === '/' || (str_ends_with($path, '/') ? str_starts_with((string) ($to['path'] ?? '/'), $path) : (string) ($to['path'] ?? '/') === $path);
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url) ?: [];

        return strtolower(($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '')).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
