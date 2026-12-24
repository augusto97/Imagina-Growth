<?php

declare(strict_types=1);

namespace App\Domain\Measurement\AdVisits;

use App\Domain\Measurement\AdChats\AdChatOrigin;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Las campañas y los anuncios que ya se importaron de cada red (0.94.0), para saber de cuál es cada cita: un chat trae el anuncio y no su
 * campaña; la etiqueta `utm_campaign` de un enlace trae el nombre o el número, como lo haya escrito quien hizo el anuncio.
 */
final class AdNames
{
    /** Días hacia atrás en que se buscan los nombres: un anuncio viejo puede traer una cita hoy. */
    private const DAYS = 400;

    /** @var array<string, array<string, string|null>> red → campaña → nombre */
    private array $campaigns = [];

    /** @var array<string, array<string, string|null>> red → anuncio → nombre */
    private array $ads = [];

    /** @var array<string, array<string, string>> red → anuncio → campaña */
    private array $campaignOf = [];

    /** @var array<string, array<string, string|false>> red → nombre sin tildes ni mayúsculas → campaña; false: hay dos que se llaman igual */
    private array $byName = [];

    public static function of(Workspace $workspace, CarbonImmutable $to): self
    {
        $names = new self;
        $rows = DB::table('ad_spend_daily')->where('workspace_id', $workspace->id)->where('date', '>=', $to->subDays(self::DAYS)->toDateString())
            ->groupBy('platform', 'campaign_id', 'ad_id')->select(['platform', 'campaign_id', 'ad_id'])->selectRaw('MAX(campaign_name) AS campaign_name, MAX(ad_name) AS ad_name')->get();
        foreach ($rows as $r) {
            [$platform, $campaign, $ad] = [(string) $r->platform, (string) $r->campaign_id, (string) $r->ad_id];
            if ($campaign !== '') {
                $names->campaigns[$platform][$campaign] = $r->campaign_name !== null ? (string) $r->campaign_name : ($names->campaigns[$platform][$campaign] ?? null);
            }
            if ($ad !== '') {
                $names->ads[$platform][$ad] = $r->ad_name !== null ? (string) $r->ad_name : null;
                $names->campaignOf[$platform][$ad] = $campaign;
            }
        }
        foreach ($names->campaigns as $platform => $some) {
            foreach ($some as $id => $name) {
                $key = $name !== null ? self::key($name) : '';
                if ($key !== '') {
                    $names->byName[$platform][$key] = isset($names->byName[$platform][$key]) ? false : (string) $id;
                }
            }
        }

        return $names;
    }

    /**
     * La campaña y el anuncio de lo que trajo a la persona. `campaign` null: vino de esa red y no se sabe de cuál. Una etiqueta que no es de
     * ninguna campaña importada se queda con su propio texto (`tag:…`): la cuenta puede no estar conectada.
     *
     * @return array{campaign: string|null, ad: string|null}
     */
    public function locate(AdTouch $touch): array
    {
        $campaign = $touch->campaign;
        if ($touch->ad !== null) {
            $campaign = $this->campaignOf[$touch->platform][$touch->ad] ?? $campaign;
        }
        if ($campaign !== null && ! isset($this->campaigns[$touch->platform][$campaign])) {
            $match = $this->byName[$touch->platform][self::key($campaign)] ?? null;
            $campaign = $match === false ? null : ($match ?? ($touch->via === AdTouch::WEB && preg_match('/^\d{6,}$/', $campaign) !== 1 ? 'tag:'.$campaign : $campaign));
        }

        return ['campaign' => $campaign, 'ad' => $touch->ad];
    }

    public function campaign(string $platform, string $id): ?string
    {
        return str_starts_with($id, 'tag:') ? mb_substr($id, 4, 160) : ($this->campaigns[$platform][$id] ?? null);
    }

    public function ad(string $platform, string $id): ?string
    {
        return $this->ads[$platform][$id] ?? null;
    }

    /**
     * Los que siguen sin nombre porque su cuenta no está conectada: el título que la persona vio en el chat y la campaña que decía el formulario.
     *
     * @param  list<string>  $ads  de Meta
     * @param  list<array{0: string, 1: string}>  $campaigns  red y campaña
     */
    public function fill(Workspace $workspace, array $ads, array $campaigns): void
    {
        $unnamed = array_values(array_filter($ads, fn (string $ad): bool => ($this->ads['meta'][$ad] ?? null) === null));
        if ($unnamed !== []) {
            $messages = DB::table('ad_chat_arrivals')->where('workspace_id', $workspace->id)->whereIn('ad_id', $unnamed)->groupBy('ad_id')
                ->select('ad_id')->selectRaw('MAX(message_id) AS message')->pluck('message', 'ad_id')->all();
            foreach (AdChatOrigin::titles($workspace->id, array_map('strval', $messages)) as $ad => $title) {
                $this->ads['meta'][$ad] = $title;
            }
        }
        $missing = array_values(array_filter($campaigns, fn (array $c): bool => ! str_starts_with($c[1], 'tag:') && ($this->campaigns[$c[0]][$c[1]] ?? null) === null));
        if ($missing === []) {
            return;
        }
        foreach (DB::table('lead_ad_leads as f')->join('leads as l', 'l.id', '=', 'f.lead_id')->where('f.workspace_id', $workspace->id)->whereIn('f.campaign_id', array_column($missing, 1))
            ->groupBy('f.platform', 'f.campaign_id')->select(['f.platform', 'f.campaign_id'])->selectRaw("MAX(JSON_UNQUOTE(JSON_EXTRACT(l.source, '$.utm_campaign'))) AS name")->get() as $r) {
            if (is_string($r->name) && $r->name !== '' && $r->name !== (string) $r->campaign_id) {
                $this->campaigns[(string) $r->platform][(string) $r->campaign_id] ??= mb_substr($r->name, 0, 160);
            }
        }
    }

    private static function key(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii(rawurldecode($name)))));
    }
}
