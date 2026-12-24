<?php

declare(strict_types=1);

namespace App\Domain\Sites\Models;

use App\Domain\Sites\Web\CheckWebLine;
use App\Domain\Sites\Web\WebGuide;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Cómo está puesta la línea de código en una web (0.95.0, modelo-de-datos.md §1): si se ve escrita en la página, lo que pasó la última vez que se
 * miró y el enlace con los pasos para quien la maneja. Si se vio funcionar en una visita lo dice `Site::script_seen_at`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $site_id
 * @property string $via
 * @property Carbon|null $html_seen_at
 * @property string|null $html_page
 * @property Carbon|null $checked_at
 * @property array<string, mixed>|null $last_check
 * @property Carbon|null $missing_since
 * @property int $misses
 * @property int $fails
 * @property Carbon|null $next_check_at
 * @property string|null $link_nonce
 * @property Carbon|null $link_expires_at
 * @property string|null $link_created_by
 */
class WebInstall extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'wln';

    /** Pegada en la web. */
    public const CODE = 'code';

    /** Con Google Tag Manager: funciona igual, pero no se ve escrita en la página. */
    public const TAG_MANAGER = 'tag_manager';

    public const VIAS = [self::CODE, self::TAG_MANAGER];

    /** Revisiones seguidas sin verla para decir que ya no está. */
    public const GONE_AFTER = 2;

    protected $guarded = [];

    protected $attributes = ['via' => self::CODE, 'misses' => 0, 'fails' => 0];

    protected function casts(): array
    {
        return [
            'html_seen_at' => 'datetime', 'checked_at' => 'datetime', 'last_check' => 'array', 'missing_since' => 'datetime', 'misses' => 'integer', 'fails' => 'integer',
            'next_check_at' => 'datetime', 'link_expires_at' => 'datetime',
        ];
    }

    /** La carga Google Tag Manager, porque lo dijeron o porque su plataforma no deja otra forma: no verla en la página no dice que falte. */
    public function throughTagManager(Site $site): bool
    {
        return $this->via === self::TAG_MANAGER || in_array($site->platform, WebGuide::ONLY_TAG_MANAGER, true);
    }

    /** Estaba escrita en la página, ya no está en dos revisiones seguidas y nadie ha abierto la web con ella desde entonces. */
    public function isGone(Site $site): bool
    {
        return $this->missing_since !== null && $this->misses >= self::GONE_AFTER && ($site->script_seen_at === null || $site->script_seen_at->lessThan($this->missing_since));
    }

    /** La última vez que se miró, la web no dejaba cargar nuestro servidor, y desde entonces nadie la ha visto funcionar. */
    public function isBlocked(Site $site): bool
    {
        return ($this->last_check['result'] ?? null) === CheckWebLine::CSP && ($site->script_seen_at === null || $this->checked_at === null || $site->script_seen_at->lessThan($this->checked_at));
    }

    /** Se vio escrita en esa página: se olvida lo que faltaba y queda para mirarla una vez al día (`igr:sites:web-line`). */
    public function sawLine(Site $site, string $page): self
    {
        return $this->forceFill([
            'html_seen_at' => now(), 'html_page' => mb_substr($page, 0, 255), 'missing_since' => null, 'misses' => 0, 'fails' => 0, 'next_check_at' => self::nextCheck($site->id),
        ]);
    }

    /** La próxima vez que toca mirar esa web: siempre a la misma hora, la suya, y al menos veinte horas después. */
    public static function nextCheck(string $siteId, ?CarbonInterface $after = null): CarbonImmutable
    {
        $after = CarbonImmutable::instance($after ?? now()->addHours(20))->utc();
        $at = $after->startOfDay()->addMinutes(crc32($siteId) % 1440);

        return $at->lessThan($after) ? $at->addDay() : $at;
    }

    /** La de esa web; si no tiene, la crea. */
    public static function for(Site $site): self
    {
        return self::query()->firstOrCreate(['site_id' => $site->id], ['workspace_id' => $site->workspace_id]);
    }
}
