<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Inbound;

/**
 * Una dirección de un correo con su nombre (0.96.0): «Ana Gómez <ana@ejemplo.co>».
 */
final readonly class MailAddress
{
    private const NAME_MAX = 200;

    /** Más destinatarios que estos no se leen. */
    private const MAX = 200;

    /** @param string $email en minúsculas */
    public function __construct(public string $email, public ?string $name = null) {}

    public function domain(): string
    {
        return substr((string) strrchr($this->email, '@'), 1);
    }

    /**
     * Todas las de una cabecera, sin repetir. Lo que no es una dirección se salta.
     *
     * @param  string|null  $raw  la cabecera como venía: los nombres se leen después de separarlos (uno codificado puede traer una coma)
     * @return list<self>
     */
    public static function all(?string $raw): array
    {
        $out = [];
        $loose = '';
        foreach (self::split(MimeWords::unfold((string) $raw)) as $piece) {
            if (! str_contains($piece, '@')) {
                // «Gómez, Ana <ana@…>» sin comillas: lo de antes de la coma es parte del nombre.
                $loose .= trim($piece) !== '' ? trim($piece).', ' : '';

                continue;
            }
            $address = self::one($loose.trim($piece));
            $loose = '';
            if ($address !== null && ! isset($out[$address->email])) {
                $out[$address->email] = $address;
            }
            if (count($out) >= self::MAX) {
                break;
            }
        }

        return array_values($out);
    }

    /** La primera de una cabecera, o null. */
    public static function first(?string $raw): ?self
    {
        return self::all($raw)[0] ?? null;
    }

    private static function one(string $piece): ?self
    {
        if (preg_match('/^(.*)<([^<>]*)>[^<>]*$/s', $piece, $m) === 1) {
            [$name, $email] = [$m[1], $m[2]];
        } else {
            // «ana@ejemplo.co (Ana Gómez)»
            preg_match('/\(([^()]*)\)/', $piece, $c);
            [$name, $email] = [$c[1] ?? '', (string) preg_replace('/\([^()]*\)/', '', $piece)];
        }
        $email = strtolower((string) preg_replace('/^mailto:|\s+/i', '', trim($email, " \t\"'")));
        $at = strrpos($email, '@');
        if ($at === false) {
            return null;
        }
        $domain = substr($email, $at + 1);
        if (preg_match('/[^\x20-\x7E]/', $domain) === 1) {
            $domain = (string) idn_to_ascii(MimeWords::utf8($domain, null));
        }
        $email = substr($email, 0, $at).'@'.$domain;
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $name = trim($name);
        if (strlen($name) > 1 && $name[0] === '"' && str_ends_with($name, '"')) {
            $name = substr($name, 1, -1);
        }
        $name = MimeWords::decode((string) preg_replace('/\\\\(.)/s', '$1', $name));
        $name = trim(mb_substr(trim($name, " \t\"'"), 0, self::NAME_MAX));

        return new self($email, $name !== '' && strcasecmp($name, $email) !== 0 ? $name : null);
    }

    /**
     * Separa por comas (o punto y coma) sin partir un nombre entre comillas, un comentario ni lo que va entre «<>». De un grupo
     * («Equipo: ana@…, luis@…;») quedan las personas.
     *
     * @return list<string>
     */
    private static function split(string $value): array
    {
        $out = [];
        $piece = '';
        [$quoted, $comment, $angle] = [false, 0, false];
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $c = $value[$i];
            if ($c === '\\' && ($quoted || $comment > 0) && $i + 1 < $length) {
                $piece .= $c.$value[++$i];

                continue;
            }
            if ($c === '"' && $comment === 0 && ! $angle) {
                $quoted = ! $quoted;
            } elseif (! $quoted && ! $angle && $c === '(') {
                $comment++;
            } elseif (! $quoted && $comment > 0 && $c === ')') {
                $comment--;
            } elseif (! $quoted && $comment === 0 && ($c === '<' || $c === '>')) {
                $angle = $c === '<';
            } elseif (! $quoted && $comment === 0 && ! $angle) {
                if ($c === ',' || $c === ';') {
                    $out[] = $piece;
                    $piece = '';

                    continue;
                }
                if ($c === ':' && ! str_contains($piece, '@') && ! str_contains($piece, '=?')) {
                    $piece = '';

                    continue;
                }
            }
            $piece .= $c;
        }
        $out[] = $piece;

        return $out;
    }
}
