<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Sites\Addresses\StoreAddress;
use App\Domain\Sites\Queries\ConnectOptions;
use App\Domain\Workspaces\Models\Workspace;

/**
 * La primera pregunta al conectar una web (0.95.0, docs/diseno/en-cualquier-web.md §2.1): de lo que la persona escribe saca la dirección, a dónde lleva,
 * con qué está hecha y si ya estaba en este negocio. Solo mira: no conecta nada. Si no se puede leer (no abre, un firewall, una contraseña) se dice
 * por qué y se sigue eligiendo la plataforma de una lista. Que esté en otro negocio no se dice.
 */
final class LookAtWeb
{
    /** Todo junto, con las redirecciones y los intentos con `www` y sin él. */
    private const SECONDS = 14;

    public function __construct(private readonly ReadPage $pages) {}

    /** @return array<string, mixed> */
    public function handle(Workspace $workspace, string $text): array
    {
        $address = WebAddress::read($text);
        if ($address->url === null) {
            return self::answer($workspace, $address);
        }
        [$page, $asked] = $this->open($address->url);
        $final = WebAddress::read($page->url);
        // Lleva a su Instagram o a su tienda en otra parte: ahí no se puede poner nada.
        if ($page->reason === WebPage::ELSEWHERE && in_array($final->problem, [WebAddress::SOCIAL, WebAddress::MARKETPLACE], true)) {
            return ['redirected_from' => $address->label()] + self::answer($workspace, $final);
        }
        $url = $page->reason === WebPage::ELSEWHERE || $final->url === null ? $asked : self::withScheme($final->url, $page->url);

        return [
            'url' => $url,
            'address' => WebAddress::labelOf($url),
            'redirected_from' => self::host($url) !== self::host($address->url) ? $address->label() : null,
            'platform' => $page->html === '' && $page->headers === [] ? null : RecognizeWeb::in($page->html, $page->headers),
            'reading' => $page->reason === WebPage::ELSEWHERE ? WebPage::HTTP_ERROR : $page->reason,
            'firewall' => $page->reason === WebPage::BLOCKED ? ['name' => $page->firewall, 'ip' => $page->ip] : null,
            'needs_domain' => (WebAddress::read($url))->needsDomain(),
            'known' => self::known($url),
        ] + self::answer($workspace, $address);
    }

    /** @return array<string, mixed> */
    private static function answer(Workspace $workspace, WebAddress $address): array
    {
        return [
            'url' => null, 'address' => null, 'problem' => $address->problem, 'where' => $address->where, 'suggestion' => $address->suggestion, 'redirected_from' => null,
            'platform' => null, 'reading' => null, 'firewall' => null, 'needs_domain' => false, 'known' => null, 'abilities' => WebAbilities::all($workspace),
        ];
    }

    /**
     * Hay webs que solo abren con `www`, sin él o sin candado: se prueban antes de decir que no abre.
     *
     * @return array{0: WebPage, 1: string} la página y la dirección que se pidió
     */
    private function open(string $url): array
    {
        $until = microtime(true) + self::SECONDS;
        $host = (string) preg_replace('~^https://(?:www\.)?~', '', $url);
        $first = null;
        foreach (array_unique([$url, 'https://www.'.$host, 'https://'.$host, 'http://'.$host, 'http://www.'.$host]) as $try) {
            // Sin nombre en el DNS, sin candado tampoco va a abrir.
            if ($first !== null && $first->reason === WebPage::NOT_FOUND && str_starts_with($try, 'http://')) {
                break;
            }
            $page = $this->pages->get($try, $until);
            if (! in_array($page->reason, [WebPage::NOT_FOUND, WebPage::UNREACHABLE], true)) {
                return [$page, $try];
            }
            // Si alguna existe pero no abre, esa es la razón que se cuenta.
            $first = $first === null || $first->reason === WebPage::NOT_FOUND ? $page : $first;
        }

        return [$first, $url];
    }

    /** `WebAddress` siempre deja `https`; si la web solo abre sin candado, se respeta. */
    private static function withScheme(string $url, string $opened): string
    {
        return str_starts_with($opened, 'http://') ? 'http://'.substr($url, 8) : $url;
    }

    private static function host(string $url): ?string
    {
        return StoreAddress::parse($url)?->host;
    }

    /** @return array{id: string, name: string|null, address: string, install: string, platform: string, status: string, removed: bool, can_switch: bool}|null */
    private static function known(string $url): ?array
    {
        $address = StoreAddress::parse($url);
        $site = $address === null ? null : ConnectOptions::known($address);

        return $site === null ? null : [
            'id' => $site->publicId(), 'name' => $site->name, 'address' => WebAddress::labelOf($site->url), 'install' => $site->install, 'platform' => $site->platform,
            'status' => $site->status, 'removed' => $site->removed_at !== null, 'can_switch' => ConnectWeb::canSwitch($site),
        ];
    }
}
