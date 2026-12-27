<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\WebInstall;
use App\Domain\Sites\Support\SiteCapabilities;

/**
 * La mirada de cada día a una web donde el código se vio escrito (0.95.0, docs/diseno/en-cualquier-web.md §2.3): anota si sigue ahí, si no está o si no
 * se pudo leer. Aquí nadie avisa: con dos seguidas sin verla y sin visitas, `WebInstall::isGone` lo dice y `SiteAlerts` lo cuenta.
 *
 * - Que la web no abra, pida una contraseña o tenga un firewall no dice nada del código: tres intentos y se espera a la otra semana.
 * - Una visita después de no verla escrita puede ser una copia guardada de antes: se empieza a contar otra vez. Si a los tres días siguen llegando sin
 *   que se vea, es que ahora se carga de otra forma (Google Tag Manager): ya no se puede dar por perdida y se deja de mirar.
 * - Donde se sabe que la carga Google Tag Manager (`throughTagManager`) no se mira más. Si ya se había dado por perdida, sigue así hasta una visita: no
 *   verla en la página tampoco dice que haya vuelto.
 */
final class ReviewWebLine
{
    private const TRIES = 3;

    private const REST_DAYS = 5;

    private const OTHER_WAY_DAYS = 3;

    public function __construct(private readonly CheckWebLine $check) {}

    public function handle(Site $site): void
    {
        $install = WebInstall::for($site);
        if ($install->html_seen_at === null || $site->install !== SiteCapabilities::SCRIPT || ! $site->isActive()) {
            $this->stop($install);

            return;
        }
        $check = $this->check->read($site, $install, $install->html_page, review: true);
        if (in_array($check['result'], CheckWebLine::PRESENT, true)) {
            $install->forceFill(['checked_at' => now(), 'last_check' => $check])->sawLine($site, (string) ($check['page'] ?? '/'))->save();
        } elseif ($check['result'] === CheckWebLine::CSP) {
            $install->forceFill(['checked_at' => now(), 'last_check' => $check, 'missing_since' => null, 'misses' => 0, 'fails' => 0])->save();
        } elseif (in_array($check['result'], CheckWebLine::MISSING, true)) {
            $this->missing($site, $install, $check);
        } else {
            $rest = $install->fails + 1 >= self::TRIES;
            $install->forceFill(['fails' => $rest ? 0 : $install->fails + 1] + ($rest ? ['next_check_at' => WebInstall::nextCheck($site->id, now()->addDays(self::REST_DAYS))] : []))->save();
        }
    }

    /** @param  array{result: string, ...}  $check */
    private function missing(Site $site, WebInstall $install, array $check): void
    {
        $visited = $install->missing_since !== null && $site->script_seen_at?->greaterThanOrEqualTo($install->missing_since) === true;
        if ($install->throughTagManager($site) || ($visited && $install->html_seen_at?->lessThan(now()->subDays(self::OTHER_WAY_DAYS)))) {
            $this->stop($install, lost: $install->isGone($site));

            return;
        }
        $again = $visited || $install->missing_since === null;
        $install->forceFill(['checked_at' => now(), 'last_check' => $check, 'fails' => 0, 'missing_since' => $again ? now() : $install->missing_since, 'misses' => $again ? 1 : min(200, $install->misses + 1)])->save();
    }

    /** @param  bool  $lost  ya se dio por perdida: eso lo borra una visita, no dejar de mirarla */
    private function stop(WebInstall $install, bool $lost = false): void
    {
        $install->forceFill(['html_seen_at' => null, 'html_page' => null, 'fails' => 0, 'next_check_at' => null] + ($lost ? [] : ['missing_since' => null, 'misses' => 0]))->save();
    }
}
