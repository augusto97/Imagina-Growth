<?php

declare(strict_types=1);

namespace App\Domain\Reports\Mail;

use App\Domain\Intelligence\Insights\Money;
use App\Domain\Reports\Queries\ChatResults;
use App\Domain\Reports\WeeklyReport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Resumen semanal al dueño: 5 cifras, 3 hallazgos y 1 acción (M05). */
final class WeeklyReportMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** @param array<string, mixed> $facts */
    public function __construct(public array $facts, public string $recipientName) {}

    public function envelope(): Envelope
    {
        $values = array_column((array) $this->facts['numbers'], 'value', 'metric');
        // Un negocio de servicios no tiene «ventas» en la tienda: el asunto dice sus contactos nuevos (E18).
        if (($this->facts['kind'] ?? 'store') === 'services') {
            return new Envelope(subject: trans_choice('{0} Tu semana en :workspace|{1} Tu semana en :workspace: 1 contacto nuevo|[2,*] Tu semana en :workspace: :count contactos nuevos', (int) ($values['leads'] ?? 0), [
                'workspace' => $this->facts['workspace']['name'],
                'count' => Money::number((float) ($values['leads'] ?? 0)),
            ]));
        }

        return new Envelope(subject: __('Tu semana en :workspace: :revenue en ventas', [
            'workspace' => $this->facts['workspace']['name'],
            'revenue' => Money::format((float) ($values['revenue'] ?? 0), $this->facts['workspace']['currency']),
        ]));
    }

    public function content(): Content
    {
        $currency = (string) $this->facts['workspace']['currency'];
        $numbers = array_map(function (array $n) use ($currency): array {
            $value = match (WeeklyReport::unit((string) $n['metric'])) {
                'money' => Money::format($n['value'], $currency),
                'percent' => Money::percent((float) $n['value'], 2),
                default => Money::number($n['value']),
            };
            $change = $n['change'] === null ? null : ($n['change'] >= 0 ? '▲ ' : '▼ ').Money::percent(abs((float) $n['change']));

            return ['label' => WeeklyReport::label((string) $n['metric']), 'value' => $value, 'change' => $change, 'up' => ($n['change'] ?? 0) >= 0];
        }, $this->facts['numbers']);

        $base = rtrim((string) config('igr.urls.app'), '/').'/w/'.$this->facts['workspace']['id'].'/';

        return new Content(markdown: 'mail.weekly-report', with: [
            'name' => $this->recipientName,
            'kind' => (string) ($this->facts['kind'] ?? 'store'),
            'workspace' => $this->facts['workspace']['name'],
            'period' => $this->facts['period'],
            'numbers' => $numbers,
            'insights' => array_map(fn (array $i) => $i + ['impact_text' => $i['impact'] !== null ? Money::format($i['impact'], $currency) : null], $this->facts['insights']),
            'action' => $this->facts['action'],
            'analysis' => isset($this->facts['analysis']) ? [
                'body' => (string) $this->facts['analysis']['body'],
                'ai' => ($this->facts['analysis']['source'] ?? '') === 'ai',
                'actions' => array_map(fn (array $a) => ['title' => (string) ($a['titulo'] ?? ''), 'detail' => (string) ($a['detalle'] ?? ''), 'url' => $base.($a['ruta'] ?? 'hallazgos')], (array) $this->facts['analysis']['actions']),
            ] : null,
            'leads' => array_map(fn (array $f) => self::leadFunnel($f, $currency), (array) ($this->facts['leads'] ?? [])),
            'conversations' => self::conversations($this->facts['conversations'] ?? null),
            'chats' => self::chats($this->facts['chats'] ?? null, $currency),
            'inboxUrl' => $base.'bandeja',
            'qualityUrl' => $base.'bandeja/agente?seccion=calidad',
            'leadsUrl' => $base.'leads?tab=indicadores',
            'todayUrl' => $base.'hoy',
            'actionUrl' => $base.($this->facts['action']['to'] ?? ''),
            'dashboardUrl' => $base.(($this->facts['kind'] ?? 'store') === 'services' ? 'resultados' : 'analitica'),
        ]);
    }

    /**
     * Lo vendido por chat en la semana, listo para el correo (0.29.0, R3): lo de la IA y del equipo, los chats, lo que
     * atendió y resolvió sola la IA y el tiempo ahorrado. Null sin chats: el correo no lleva el bloque.
     *
     * @return array<string, mixed>|null
     */
    private static function chats(mixed $c, string $currency): ?array
    {
        if (! is_array($c) || ! is_array($c['actual'] ?? null)) {
            return null;
        }
        $now = $c['actual'];
        $change = $c['cambio_vendido_pct'] ?? null;

        return [
            'sold' => Money::format((float) $now['vendido'], $currency),
            'has_sales' => (float) $now['vendido'] > 0,
            'ai' => Money::format((float) $now['vendido_por_la_ia'], $currency),
            'team' => Money::format((float) $now['vendido_por_el_equipo'], $currency),
            'leads' => (float) $now['negocios_cerrados_por_chat'] > 0 ? Money::format((float) $now['negocios_cerrados_por_chat'], $currency) : null,
            'previous' => Money::format((float) ($c['anterior']['vendido'] ?? 0), $currency),
            'change' => $change === null ? null : ((float) $change >= 0 ? '▲ ' : '▼ ').Money::percent(abs((float) $change) / 100),
            'chats' => (int) $now['chats'],
            'attended' => (int) $now['atendidos_por_la_ia'],
            'alone' => (int) $now['resueltos_por_la_ia'],
            'saved' => (int) $now['minutos_ahorrados'] > 0 ? ChatResults::duration((int) $now['minutos_ahorrados']) : null,
            'replies' => (int) $now['respuestas_de_la_ia'],
        ];
    }

    /**
     * Los chats de la semana listos para el correo (0.18.0): nota, lo que resolvió la IA, los temas principales y lo que
     * cambió. Las cifras ya vienen formateadas en los hechos.
     *
     * @return array<string, mixed>|null
     */
    private static function conversations(mixed $c): ?array
    {
        if (! is_array($c) || ! is_array($c['facts'] ?? null)) {
            return null;
        }
        $f = $c['facts'];

        return [
            'scored' => (int) ($f['esta_semana']['chats_calificados'] ?? 0),
            'average' => $f['esta_semana']['nota_promedio'] ?? null,
            'previous_average' => $f['semana_anterior']['nota_promedio'] ?? null,
            'ai_rate' => $f['esta_semana']['resueltos_por_la_ia'] ?? null,
            'topics' => array_map(fn (array $t) => ['name' => (string) $t['tema'], 'chats' => (int) $t['chats'], 'previous' => (int) ($t['semana_anterior'] ?? 0),
                'average' => $t['nota_promedio'] ?? null], array_slice((array) ($f['temas_principales'] ?? []), 0, 5)),
            'text' => (string) ($c['text'] ?? ''),
            'ai' => ($c['source'] ?? '') === 'ai',
        ];
    }

    /**
     * Un embudo de leads listo para la tabla del correo: etapas con lo de la semana, la anterior
     * y el paso entre etapas; dónde se cae; perdidos y estancados; la conclusión.
     *
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    private static function leadFunnel(array $f, string $currency): array
    {
        $pct = fn (mixed $r): ?string => is_numeric($r) ? Money::percent((float) $r, 0) : null;

        return [
            'name' => (string) ($f['pipeline']['name'] ?? ''),
            'stages' => array_map(fn (array $s) => [
                'label' => (string) $s['label'], 'reached' => Money::number((int) $s['reached']), 'previous' => Money::number((int) $s['previous']),
                'conversion' => $pct($s['conversion']), 'previous_conversion' => $pct($s['previous_conversion']),
            ], (array) ($f['stages'] ?? [])),
            'drop' => is_array($f['drop'] ?? null) ? ['from' => (string) $f['drop']['from_label'], 'to' => (string) $f['drop']['to_label'], 'rate' => $pct($f['drop']['conversion'])] : null,
            'lost' => (int) ($f['lost']['count'] ?? 0),
            'reasons' => array_map(fn (array $r) => ['reason' => (string) ($r['reason'] ?? __('Sin motivo')), 'count' => (int) $r['count']], array_slice((array) ($f['lost']['reasons'] ?? []), 0, 3)),
            'stalled' => array_map(fn (array $s) => ['label' => (string) $s['label'], 'count' => (int) $s['count']], (array) ($f['stalled'] ?? [])),
            'stale_days' => (int) ($f['stale_days'] ?? 7),
            'won' => (int) ($f['won']['week']['count'] ?? 0),
            'won_value' => Money::format((float) ($f['won']['week']['value'] ?? 0), $currency),
            'conclusion' => (string) ($f['conclusion']['text'] ?? ''),
            'ai' => ($f['conclusion']['source'] ?? '') === 'ai',
        ];
    }
}
