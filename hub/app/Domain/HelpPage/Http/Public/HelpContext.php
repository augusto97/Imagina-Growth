<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Http\Public;

/**
 * Dónde está la persona en la página de ayuda (0.91.0): la dirección con la que entró, lo que buscaba y si es la vista previa del panel. Los enlaces
 * de la página salen de aquí, para que lo que buscaba y la vista previa la acompañen.
 */
final class HelpContext
{
    public readonly bool $preview;

    public function __construct(public readonly string $base, public readonly string $query = '', private readonly ?string $token = null)
    {
        $this->preview = $token !== null;
    }

    /** La clave de la vista previa, para que el buscador la lleve. */
    public function token(): ?string
    {
        return $this->token;
    }

    /** @param array<string, string> $more */
    public function url(string $path = '', array $more = [], bool $keepQuery = true): string
    {
        $query = array_filter(['q' => $keepQuery ? $this->query : '', 'vista' => (string) $this->token] + $more, fn (string $v): bool => $v !== '');

        return $this->base.$path.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }
}
