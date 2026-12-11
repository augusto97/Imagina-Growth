<?php

declare(strict_types=1);

namespace Tests\Support;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Busca en el código cada llamada a `RecordAuditLog::handle` (`$audit->handle(…)`, `$this->audit->handle(…)` y
 * `app(RecordAuditLog::class)->handle(…)`) y lee su primer argumento: las acciones escritas tal cual (también las dos
 * de un `? :` o un `match`) y los sitios donde la acción se arma (una variable, una constante o una concatenación),
 * que la prueba exige declarar a mano (A8: toda acción registrada tiene su texto).
 */
final class AuditActionScanner
{
    /** @var array<string, list<string>> acción → dónde («ruta:línea») */
    public array $actions = [];

    /** @var array<string, list<string>> ruta relativa → primeros argumentos armados («ruta» → [«$action», …]) */
    public array $dynamic = [];

    public static function scan(string $root): self
    {
        $scanner = new self;
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (stripos($source, 'audit') === false) {
                continue;
            }
            $scanner->file(str_replace($root.'/', '', $file->getPathname()), $source);
        }
        ksort($scanner->actions);
        ksort($scanner->dynamic);

        return $scanner;
    }

    private function file(string $path, string $source): void
    {
        $tokens = token_get_all($source);
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (! is_array($token) || $token[0] !== T_STRING || $token[1] !== 'handle' || ! $this->isAuditReceiver($tokens, $i)) {
                continue;
            }
            $open = $this->skip($tokens, $i + 1);
            if (($tokens[$open] ?? null) !== '(') {
                continue;
            }
            [$literals, $raw, $built] = $this->firstArgument($tokens, $open);
            $where = $path.':'.$token[2];
            if ($built || $literals === []) {
                $this->dynamic[$path][] = trim((string) preg_replace('/\s+/', ' ', $raw));

                continue;
            }
            foreach ($literals as $action) {
                $this->actions[$action][] = $where;
            }
        }
    }

    /** @param  list<mixed>  $tokens */
    private function isAuditReceiver(array $tokens, int $i): bool
    {
        $arrow = $this->back($tokens, $i - 1);
        if (! is_array($tokens[$arrow] ?? null) || $tokens[$arrow][0] !== T_OBJECT_OPERATOR) {
            return false;
        }
        $receiver = $this->back($tokens, $arrow - 1);
        $t = $tokens[$receiver] ?? null;
        if (is_array($t) && (($t[0] === T_VARIABLE && $t[1] === '$audit') || ($t[0] === T_STRING && $t[1] === 'audit'))) {
            return true;
        }
        if ($t !== ')') {
            return false;
        }
        $behind = '';
        for ($m = $receiver; $m > $receiver - 8 && $m >= 0; $m--) {
            $behind = (is_array($tokens[$m]) ? $tokens[$m][1] : $tokens[$m]).$behind;
        }

        return str_contains($behind, 'RecordAuditLog::class');
    }

    /**
     * Las acciones escritas en el primer argumento, el texto del argumento y si se arma (variable, constante o
     * concatenación al nivel del argumento).
     *
     * @param  list<mixed>  $tokens
     * @return array{0: list<string>, 1: string, 2: bool}
     */
    private function firstArgument(array $tokens, int $open): array
    {
        $depth = 0;
        $literals = [];
        $raw = '';
        $built = false;
        $count = count($tokens);
        for ($q = $open; $q < $count; $q++) {
            $t = $tokens[$q];
            $text = is_array($t) ? $t[1] : $t;
            if (in_array($text, ['(', '[', '{'], true) || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            }
            if (in_array($text, [')', ']', '}'], true)) {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
            if ($depth === 1 && $text === ',') {
                break;
            }
            if ($q > $open) {
                $raw .= $text;
            }
            if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
                $value = substr($t[1], 1, -1);
                if (preg_match('/^[a-z][a-z0-9_]*\.[a-z0-9_.-]*[a-z0-9]$/', $value) === 1) {
                    $literals[] = $value;
                } elseif (preg_match('/^[a-z][a-z0-9_]*\.[a-z0-9_.]*$/', $value) === 1) {
                    // «platform.invoice_» y similares: el resto se concatena.
                    $built = true;
                }
            }
            if ($depth === 1 && ($text === '.' || (is_array($t) && in_array($t[0], [T_VARIABLE, T_DOUBLE_COLON, T_ENCAPSED_AND_WHITESPACE], true)))) {
                // Una variable sola en un `? :` o `match` junto a literales también es armada; la condición del
                // ternario (antes del `?`) no cuenta.
                if (! $this->isTernaryCondition($tokens, $q, $open)) {
                    $built = true;
                }
            }
        }

        return [array_values(array_unique($literals)), $raw, $built];
    }

    /**
     * ¿El token está en la condición de un ternario o en el sujeto de un `match` (antes del `?` o dentro de
     * `match (…)`), donde no decide el texto de la acción?
     *
     * @param  list<mixed>  $tokens
     */
    private function isTernaryCondition(array $tokens, int $at, int $open): bool
    {
        $count = count($tokens);
        $depth = 0;
        for ($q = $at; $q < $count; $q++) {
            $text = is_array($tokens[$q]) ? $tokens[$q][1] : $tokens[$q];
            if (in_array($text, ['(', '['], true)) {
                $depth++;
            }
            if (in_array($text, [')', ']'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            }
            if ($depth === 0 && $text === ',') {
                break;
            }
            if ($depth === 0 && $text === '?') {
                return true;
            }
            if ($depth === 0 && ($text === ':' || $text === '=>')) {
                return false;
            }
        }
        // Sujeto de `match (…)`: el token va entre los paréntesis que siguen a `match`.
        for ($q = $at; $q > $open; $q--) {
            $t = $tokens[$q];
            if (is_array($t) && $t[0] === T_MATCH) {
                return true;
            }
            if ($t === '{') {
                return false;
            }
        }

        return false;
    }

    /** @param  list<mixed>  $tokens */
    private function skip(array $tokens, int $i): int
    {
        while (is_array($tokens[$i] ?? null) && $tokens[$i][0] === T_WHITESPACE) {
            $i++;
        }

        return $i;
    }

    /** @param  list<mixed>  $tokens */
    private function back(array $tokens, int $i): int
    {
        while ($i >= 0 && is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE) {
            $i--;
        }

        return $i;
    }
}
