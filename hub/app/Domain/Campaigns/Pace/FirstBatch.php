<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Pace;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Messaging\Support\MetaMarketingLimit;
use App\Domain\Messaging\Support\MetaMarketingPreference;
use App\Support\Money\NumberStyle;
use Illuminate\Support\Facades\DB;

/**
 * La primera tanda es una prueba (0.93.0, docs/diseno/reglas-y-ritmo.md §5): antes de abrir otra tanda se mira cómo cayó lo que ya salió. Si
 * a muchas personas no les llegó, se dieron de baja o la reportaron, la campaña se detiene y espera a que alguien decida.
 *
 * - Se detiene con `HoldCampaign`, el mismo freno de siempre: no hay dos. Aquí solo se decide si salió mal.
 * - Se cuenta como grave lo mismo que ya es grave en «Hallazgos» (`WhatsappQualityDetector`, `EmailReputationDetector`).
 * - Nunca se concluye con menos de `MIN_PEOPLE` personas ni con uno o dos casos (`MIN_CASES`). Como una baja puede llegar una hora después,
 *   se mira al abrir cada tanda con todo lo que va, hasta que alguien diga que siga: a esa persona no se le vuelve a preguntar.
 * - No cuenta en contra el tope de promociones que Meta le pone a cada persona: no dice nada de la campaña.
 */
final class FirstBatch
{
    /** El motivo de la pausa en `HoldCampaign`. */
    public const REASON = 'first_batch';

    public const MIN_PEOPLE = 20;

    public const MIN_CASES = 3;

    /** WhatsApp y SMS: uno de cada cinco sin entregar es una lista vieja o mal cargada. */
    private const UNDELIVERED = 0.2;

    /** Bajas y bloqueos: el mismo 5 % que «Hallazgos» marca como grave. */
    private const GONE = 0.05;

    /**
     * Qué salió mal con lo que ya se mandó, o null si va bien o todavía no se puede saber.
     *
     * @return array{people: int, undelivered: int, gone: int, reported: int, worst: string, message: string}|null
     */
    public static function problem(Campaign $campaign): ?array
    {
        $row = self::measure($campaign);
        if ($row['people'] < self::MIN_PEOPLE) {
            return null;
        }
        $email = $campaign->channel === 'email';
        // «Hallazgos» marca un correo como grave con el doble del umbral desde el que avisa.
        $limits = [
            'reported' => $email ? 2 * (float) config('igr-insights.thresholds.complaint_rate', 0.001) : 1.1,
            'gone' => self::GONE,
            'undelivered' => $email ? 2 * (float) config('igr-insights.thresholds.bounce_rate', 0.02) : self::UNDELIVERED,
        ];
        foreach ($limits as $kind => $limit) {
            if ($row[$kind] >= self::MIN_CASES && $limit <= $row[$kind] / $row['people']) {
                return $row + ['worst' => $kind, 'message' => self::words($campaign->channel, $kind, $row[$kind], $row['people'])];
            }
        }

        return null;
    }

    /**
     * Cómo va lo que ya salió: a cuántas personas se les mandó de verdad y a cuántas no les llegó, se fueron o la reportaron.
     *
     * @return array{people: int, undelivered: int, gone: int, reported: int}
     */
    public static function measure(Campaign $campaign): array
    {
        // Lo que Meta no entregó por su tope de promociones por persona no es una mala señal de esta campaña; ni una baja es «no llegó».
        $ignored = [...MetaMarketingLimit::ERROR_CODES, MetaMarketingPreference::ERROR_CODE];
        $marks = implode(',', array_fill(0, count($ignored), '?'));
        $row = DB::table('messages as m')
            ->join('campaign_recipients as r', fn ($j) => $j->on('r.campaign_id', '=', 'm.campaign_id')->on('r.contact_id', '=', 'm.contact_id')->where('r.status', CampaignRecipient::SENT))
            ->leftJoin('contact_consents as c', fn ($j) => $j->on('c.workspace_id', '=', 'm.workspace_id')->on('c.contact_id', '=', 'm.contact_id')
                ->where('c.channel', $campaign->channel)->where('c.purpose', 'marketing')->where('c.status', 'revoked')->whereColumn('c.revoked_at', '>=', 'm.created_at'))
            ->where('m.workspace_id', $campaign->workspace_id)->where('m.campaign_id', $campaign->id)
            ->whereIn('m.status', ['sent', 'delivered', 'read', 'failed', 'bounced'])
            ->selectRaw("COUNT(*) AS people,
                SUM(CASE WHEN m.status IN ('failed','bounced') AND COALESCE(m.error_code, '') NOT IN ($marks) THEN 1 ELSE 0 END) AS undelivered,
                SUM(CASE WHEN c.id IS NOT NULL OR m.error_code = ? THEN 1 ELSE 0 END) AS gone,
                SUM(CASE WHEN EXISTS (SELECT 1 FROM consent_events e WHERE e.workspace_id = m.workspace_id AND e.contact_id = m.contact_id AND e.channel = ?
                    AND e.action = 'revoked' AND e.occurred_at >= m.created_at AND JSON_UNQUOTE(JSON_EXTRACT(e.evidence, '$.via')) = 'complaint') THEN 1 ELSE 0 END) AS reported",
                [...$ignored, MetaMarketingPreference::ERROR_CODE, $campaign->channel])
            ->first();

        return ['people' => (int) ($row->people ?? 0), 'undelivered' => (int) ($row->undelivered ?? 0), 'gone' => (int) ($row->gone ?? 0), 'reported' => (int) ($row->reported ?? 0)];
    }

    private static function words(string $channel, string $kind, int $cases, int $people): string
    {
        $numbers = ['n' => NumberStyle::format($cases), 'people' => NumberStyle::format($people)];

        return match (true) {
            $kind === 'reported' => __('De las primeras :people personas, :n la marcaron como correo no deseado.', $numbers),
            $kind === 'gone' && $channel === 'whatsapp' => __('De las primeras :people personas, :n se dieron de baja o bloquearon tus promociones.', $numbers),
            $kind === 'gone' => __('De las primeras :people personas, :n se dieron de baja.', $numbers),
            default => __('De las primeras :people personas, a :n no les llegó.', $numbers),
        };
    }
}
