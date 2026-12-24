<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Bookings\Access\BookingAccessLinks;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Messaging\Models\TrackedLink;
use App\Domain\SalesQuotes\Support\QuoteLink;

/**
 * Cambia cada URL http(s) del contenido por un enlace rastreado
 * `{links_url}/c/{code}` (hub/CLAUDE.md §8). No toca mailto:, tel:, anclas ni
 * los enlaces de baja, de preferencias y el personal de la agenda. La misma URL dentro de un mensaje usa un
 * solo código. El de un caso (0.91.0) y el de una cotización (0.92.0) son una clave: salen por `/c/` con ella misma, sin
 * guardarla ni contar el clic.
 */
final class LinkRewriter
{
    private const URLS = '#https?://[^\s<>"\')\]]+#i';

    /** @var array<string, string> URL → código */
    private array $codes = [];

    public function __construct(
        private readonly string $workspaceId,
        private readonly string $messageId,
        private readonly ?string $contactId,
    ) {}

    public function html(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }

        return (string) preg_replace_callback('/(<a\b[^>]*?\bhref\s*=\s*)(["\'])(https?:\/\/[^"\']+)\2/i', function (array $m) {
            return $m[1].$m[2].htmlspecialchars($this->track(html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5)), ENT_QUOTES).$m[2];
        }, $html);
    }

    public function text(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        return (string) preg_replace_callback(self::URLS, fn (array $m) => $this->track($m[0]), $text);
    }

    /**
     * Como `text()`, salvo si el mensaje venía justo y con los enlaces rastreados ya no cabría (0.85.0): un enlace corto crece, y el
     * canal lo rechazaría o lo partiría. Ese sale como se escribió, sin crear ninguno.
     */
    public function textWithin(?string $text, int $max, bool $bytes): ?string
    {
        $size = fn (string $s): int => $bytes ? strlen($s) : mb_strlen($s);
        if ($text !== null && $size($text) <= $max && preg_match_all(self::URLS, $text, $found) > 0) {
            $base = strlen(ContactLinkToken::base().'/c/');
            $grows = array_sum(array_map(fn (string $url): int => self::excluded($url) ? 0 : $base + strlen(self::ownKey($url) ?? str_repeat('x', LinkCode::LENGTH)) - $size($url), $found[0]));
            if ($size($text) + $grows > $max) {
                return $text;
            }
        }

        return $this->text($text);
    }

    /** La dirección de un botón (0.94.0): entera, aunque traiga paréntesis o comillas. */
    public function url(string $url): string
    {
        return $this->track($url);
    }

    /**
     * Parámetros de plantillas de WhatsApp: los de texto con URL se rastrean; el
     * de un botón URL solo si la plantilla apunta a `{links_url}/c/{{1}}` (el
     * parámetro es entonces el código).
     *
     * @param  list<array<string, mixed>>  $components
     * @return list<array<string, mixed>>
     */
    public function waComponents(array $components): array
    {
        foreach ($components as &$component) {
            $isUrlButton = ($component['type'] ?? '') === 'button' && ($component['sub_type'] ?? '') === 'url';
            foreach ((array) ($component['parameters'] ?? []) as $i => $param) {
                if (! is_array($param) || ($param['type'] ?? '') !== 'text' || ! is_string($param['text'] ?? null)) {
                    continue;
                }
                if ($isUrlButton && preg_match('#^https?://#i', $param['text']) === 1) {
                    $component['parameters'][$i]['text'] = $this->code($param['text']);
                } elseif (! $isUrlButton) {
                    $component['parameters'][$i]['text'] = (string) $this->text($param['text']);
                }
            }
        }

        return $components;
    }

    /** @return list<string> códigos creados */
    public function created(): array
    {
        return array_values($this->codes);
    }

    private function track(string $url): string
    {
        // La baja, las preferencias y los ya rastreados quedan tal cual (antes salían como `/c/https://…/u/…`).
        return self::excluded($url) ? $url : ContactLinkToken::base().'/c/'.$this->code($url);
    }

    private static function excluded(string $url): bool
    {
        $base = ContactLinkToken::base();

        // El enlace personal de la agenda es una credencial (0.79.0): rastreado quedaría en claro en `tracked_links` y se abriría
        // con un código corto.
        return str_starts_with($url, $base.'/u/') || str_starts_with($url, $base.'/preferencias/') || str_starts_with($url, $base.'/c/')
            || preg_match(BookingAccessLinks::URL_PATTERN, $url) === 1;
    }

    /** La clave de una página que ya es una credencial, la de un caso (0.91.0) o la de una cotización (0.92.0): sale corta con ella y no se guarda. */
    private static function ownKey(string $url): ?string
    {
        return CaseLink::tokenIn($url) ?? QuoteLink::tokenIn($url);
    }

    private function code(string $url): string
    {
        if (self::excluded($url)) {
            return $url;
        }
        $key = self::ownKey($url);
        if ($key !== null) {
            return $key;
        }
        if (! isset($this->codes[$url])) {
            for ($i = 0; $i < 5; $i++) {
                $code = LinkCode::generate();
                if (TrackedLink::withoutWorkspaceScope()->whereKey($code)->doesntExist()) {
                    break;
                }
            }
            TrackedLink::query()->create([
                'code' => $code,
                'workspace_id' => $this->workspaceId,
                'message_id' => $this->messageId,
                'contact_id' => $this->contactId,
                'url' => mb_substr($url, 0, 4000),
            ]);
            $this->codes[$url] = $code;
        }

        return $this->codes[$url];
    }
}
