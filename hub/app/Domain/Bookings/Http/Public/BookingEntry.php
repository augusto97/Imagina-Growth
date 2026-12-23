<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Bookings\Access\BookingAccessLinks;
use App\Domain\Bookings\Access\BookingVisitor;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * La puerta de las páginas de `/p/{clave}/reservar` (0.79.0; aparte desde la 0.83.0, que suma la de comprar un paquete): el negocio, los
 * topes, el plan y quién es.
 */
final class BookingEntry
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly PublicBooking $public,
        private readonly BookingPageParts $parts,
        private readonly BookingAccessLinks $links,
    ) {}

    /**
     * Un enlace personal vencido, anulado, inventado o de otro negocio responde lo mismo.
     *
     * @param  callable(Workspace, BookingVisitor, Site|null): Response  $answer
     */
    public function visit(Request $request, string $key, ?string $token, callable $answer, string $bucket = 'page', int $perMinute = 60): Response
    {
        $ctx = $this->public->resolve($key);
        if ($ctx === null || $this->public->limited($request, $bucket, $perMinute)) {
            return $this->public->missing(null, $ctx === null ? 404 : 429);
        }
        [$workspace, $site] = $ctx;
        if (! $this->public->bookable($workspace)) {
            return $this->public->missing($workspace);
        }

        return $this->current->run($workspace, function () use ($workspace, $site, $key, $token, $answer): Response {
            $visitor = $token === null ? BookingVisitor::anyone() : $this->links->open($workspace, $token);

            return $visitor !== null ? $answer($workspace, $visitor, $site) : $this->public->view('bookings.access', $workspace, $this->parts->brand($workspace, $key)
                + ['step' => 'gone'] + self::ask($key), 404);
        });
    }

    /**
     * «Pide tu enlace»: dónde se pide y por qué le serviría a alguien (un paquete por usar o algo que solo abre ese enlace). Se mira el
     * negocio, no a quien visita: nunca dice si alguien es cliente. `askUrl` null: no hay nada que pedir.
     *
     * @return array{askUrl: string|null, askPackages: bool, askOthers: bool}
     */
    public static function ask(string $key): array
    {
        $rules = app(BookingRules::class);
        $packages = $rules->packagesInUse();
        $others = $rules->usesLinks(withPackages: false);

        return ['askUrl' => $packages || $others ? BookingPageParts::base($key).'/reservar/mi-enlace' : null, 'askPackages' => $packages, 'askOthers' => $others];
    }
}
