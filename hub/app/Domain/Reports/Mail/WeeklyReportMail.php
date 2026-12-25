<?php

declare(strict_types=1);

namespace App\Domain\Reports\Mail;

use App\Domain\Billing\Mail\BrandedMail;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Reports\Queries\ChatResults;
use App\Domain\Reports\WeeklyReport;
use App\Domain\Workspaces\Data\BrandingData;
use App\Support\Dates\CalendarDays;
use App\Support\Queue\RetriesMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Arr;

/**
 * Resumen semanal al dueño: 5 cifras, 3 hallazgos y 1 acción (M05). Cada cosa va una vez (0.84.0): las cifras en la tabla, las
 * recomendaciones como acciones y solo las que falten aparte, y el texto del analista cuando lo escribió la IA. Las frases se
 * arman aquí y no en la plantilla: un `@if` al final de una línea se come el salto y pegaba dos párrafos.
 */
final class WeeklyReportMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use BrandedMail, Queueable, RetriesMail;

    /** @param array<string, mixed> $facts */
    public function __construct(public array $facts, public string $recipientName, public ?BrandingData $brand = null) {}

    public function envelope(): Envelope
    {
        $values = array_column((array) $this->facts['numbers'], 'value', 'metric');
        // Un correo que quedó en la cola antes de la 0.87.0 no trae la marca.
        $from = isset($this->brand) ? $this->brandFrom($this->brand) : null;
        // Un negocio de servicios no tiene «ventas» en la tienda: el asunto dice sus contactos nuevos (E18).
        if (($this->facts['kind'] ?? 'store') === 'services') {
            return new Envelope(from: $from, subject: trans_choice('{0} Tu semana en :workspace|{1} Tu semana en :workspace: 1 contacto nuevo|[2,*] Tu semana en :workspace: :count contactos nuevos', (int) ($values['leads'] ?? 0), [
                'workspace' => $this->facts['workspace']['name'],
                'count' => Money::number((float) ($values['leads'] ?? 0)),
            ]));
        }

        return new Envelope(from: $from, subject: __('Tu semana en :workspace: :revenue en ventas', [
            'workspace' => $this->facts['workspace']['name'],
            'revenue' => Money::format((float) ($values['revenue'] ?? 0), $this->facts['workspace']['currency']),
        ]));
    }

    public function content(): Content
    {
        $currency = (string) $this->facts['workspace']['currency'];
        $base = rtrim((string) config('igr.urls.app'), '/').'/w/'.$this->facts['workspace']['id'].'/';
        $analysis = is_array($this->facts['analysis'] ?? null) ? $this->facts['analysis'] : [];
        $ai = ($analysis['source'] ?? '') === 'ai';
        $actions = $this->actions($analysis, $currency, $base);
        $conversations = self::conversations($this->facts['conversations'] ?? null);
        $leads = array_map(fn (array $f): array => self::leadFunnel($f), (array) ($this->facts['leads'] ?? []));
        // Lo que encontramos y no está ya entre las acciones: sin IA, las acciones salen de ahí.
        $others = array_filter((array) $this->facts['insights'], fn (array $i): bool => ! in_array((string) $i['title'], $actions['covers'], true));
        $stakes = array_filter(array_column((array) $this->facts['insights'], 'impact'), fn ($v): bool => $v !== null);

        return new Content(markdown: 'mail.weekly-report', with: [
            'greeting' => __('Hola, :name', ['name' => explode(' ', $this->recipientName)[0]]),
            'intro' => __('Así le fue a :workspace :period.', ['workspace' => $this->facts['workspace']['name'], 'period' => CalendarDays::span((string) $this->facts['period']['from'], (string) $this->facts['period']['to'])]),
            'numbers' => array_map(fn (array $n): array => [
                'label' => WeeklyReport::label((string) $n['metric']),
                'value' => match (WeeklyReport::unit((string) $n['metric'])) {
                    'money' => Money::format($n['value'], $currency),
                    'percent' => Money::percent((float) $n['value'], 2),
                    default => Money::number($n['value']),
                },
                'change' => WeeklyReport::changeText($n['change'], $n['points'] ?? null),
            ], $this->facts['numbers']),
            'chats' => self::chats($this->facts['chats'] ?? null, $currency),
            // Sin IA, el texto repite la tabla y las recomendaciones: solo va el que escribió la IA (0.84.0).
            'analysis' => $ai ? (string) $analysis['body'] : null,
            'actions' => $actions['lines'],
            'actionUrl' => $actions['url'],
            'insights' => array_map(fn (array $i): string => '**['.$i['title'].']('.$base.'hallazgos/'.$i['id'].')**'.self::stake($i['impact'], $currency, ' — '), array_values($others)),
            'leads' => $leads,
            'conversations' => $conversations,
            'notes' => self::notes((string) ($this->facts['kind'] ?? 'store'), in_array('revenue', array_column((array) $this->facts['numbers'], 'metric'), true), $stakes !== [], $ai || ($conversations['ai'] ?? false) || in_array(true, array_column($leads, 'ai'), true)),
            'urls' => [
                'inbox' => $base.'bandeja', 'quality' => $base.'bandeja/agente?seccion=calidad', 'leads' => $base.'leads?tab=indicadores',
                'today' => $base.'hoy', 'insights' => $base.'hallazgos', 'results' => $base.'resultados', 'reports' => $base.'reportes?tipo=semanal#correo',
            ],
        ]);
    }

    /**
     * Qué hacer esta semana: las acciones del análisis (con o sin IA) en una línea cada una, la primera con su botón, y las
     * recomendaciones que ya dicen, para no repetirlas. Un informe sin análisis lleva la acción de siempre.
     *
     * @param  array<string, mixed>  $analysis
     * @return array{lines: list<string>, url: string, covers: list<string>}
     */
    private function actions(array $analysis, string $currency, string $base): array
    {
        $rows = array_map(fn (array $a): array => ['title' => (string) ($a['titulo'] ?? ''), 'detail' => (string) ($a['detalle'] ?? ''), 'url' => $base.($a['ruta'] ?? 'hallazgos')], (array) ($analysis['actions'] ?? []));
        if ($rows === []) {
            $action = $this->facts['action'];
            // Lo que se arregla en otra página (el administrador de la tienda, PageSpeed) se abre ahí mismo (0.84.0).
            $rows = [['title' => (string) $action['label'], 'detail' => '', 'url' => $action['url'] ?? $base.($action['to'] ?? 'hallazgos')]];
        }
        $impacts = array_column((array) $this->facts['insights'], 'impact', 'title');
        $lines = [];
        foreach ($rows as $n => $row) {
            $title = $n === 0 ? $row['title'] : '['.$row['title'].']('.$row['url'].')';
            $lines[] = '**'.(count($rows) > 1 ? ($n + 1).'. ' : '').$title.'**'.($row['detail'] === '' ? '' : ' — '.$row['detail'].self::stake($impacts[$row['detail']] ?? null, $currency, ' · '));
        }

        return ['lines' => $lines, 'url' => $rows[0]['url'], 'covers' => array_column($rows, 'detail')];
    }

    /** « · unos $300.000 en juego», o nada si la recomendación no tiene un estimado. */
    private static function stake(mixed $impact, string $currency, string $before): string
    {
        return $impact === null ? '' : $before.__('unos :amount en juego', ['amount' => Money::estimate($impact, $currency)]);
    }

    /**
     * De dónde salen las cifras, con la regla de hoy (inteligencia.md §1): solo lo que aplica a lo que lleva este correo.
     *
     * @return list<string>
     */
    private static function notes(string $kind, bool $sales, bool $stakes, bool $ai): array
    {
        $notes = array_values(array_filter([
            $sales ? (string) __('Las ventas son todo lo que te pagaron en la semana, por la fecha del pago: pedidos, cobros y clientes que marcaste como ganados.') : null,
            $kind === 'services' ? (string) __('Los contactos nuevos son las consultas que llegaron en la semana y los ganados, los que se cerraron como venta.') : null,
        ]));
        if ($stakes) {
            $notes[] = (string) __('Lo que está en juego es un estimado; en cada recomendación ves cómo se calcula.');
        }
        if ($ai) {
            $notes[] = (string) __('Lo escrito con IA usa solo tus cifras: cada número se revisó contra los datos.');
        }

        return $notes;
    }

    /**
     * Lo vendido por chat en la semana, listo para el correo (0.29.0, R3): lo que se vendió y quién lo cerró (solo las partes
     * que hay, 0.84.0), los chats, lo que atendió y resolvió sola la IA y el tiempo ahorrado. Null sin chats: el correo no
     * lleva el bloque.
     *
     * @return array{sales: string, work: string}|null
     */
    private static function chats(mixed $c, string $currency): ?array
    {
        if (! is_array($c) || ! is_array($c['actual'] ?? null)) {
            return null;
        }
        $now = $c['actual'];
        $sold = (float) $now['vendido'];
        $previous = (float) ($c['anterior']['vendido'] ?? 0);
        $parts = array_filter(['ai' => (float) $now['vendido_por_la_ia'], 'team' => (float) $now['vendido_por_el_equipo'], 'leads' => (float) $now['negocios_cerrados_por_chat']], fn (float $v): bool => $v > 0);
        $amount = '**'.Money::format($sold, $currency).'**';
        $of = fn (string $key): array => ['amount' => Money::format($parts[$key] ?? 0, $currency)];
        $sales = match (true) {
            $sold <= 0 => $previous > 0
                ? __('Esta semana no hubo ventas por tus chats (la anterior: :previous).', ['previous' => Money::format($previous, $currency)])
                : __('Esta semana no hubo ventas por tus chats.'),
            array_keys($parts) === ['ai'] => __(':amount vendidos por tus chats: todo lo cerró la IA.', ['amount' => $amount]),
            array_keys($parts) === ['team'] => __(':amount vendidos por tus chats: todo lo cerró tu equipo.', ['amount' => $amount]),
            array_keys($parts) === ['leads'] => __(':amount vendidos por tus chats, en clientes ganados.', ['amount' => $amount]),
            default => __(':amount vendidos por tus chats: :parts.', ['amount' => $amount, 'parts' => Arr::join(array_values(array_filter([
                isset($parts['ai']) ? __('la IA :amount', $of('ai')) : null,
                isset($parts['team']) ? __('tu equipo :amount', $of('team')) : null,
                isset($parts['leads']) ? __('clientes ganados :amount', $of('leads')) : null,
            ])), ', ', ' '.__('y').' ')]),
        };
        if ($sold > 0 && $previous > 0) {
            $sales .= ' '.__('La semana anterior fueron :previous.', ['previous' => Money::format($previous, $currency)]);
        }
        $work = trans_choice('{0} Ningún chat con mensajes de tus clientes|{1} 1 chat con mensajes de tus clientes|[2,*] :n chats con mensajes de tus clientes', (int) $now['chats'], ['n' => Money::number((int) $now['chats'])]);
        if ((int) $now['atendidos_por_la_ia'] > 0) {
            $work .= ': '.__('la IA atendió :n y resolvió sola :m', ['n' => Money::number((int) $now['atendidos_por_la_ia']), 'm' => Money::number((int) $now['resueltos_por_la_ia'])]);
            $work .= (int) $now['minutos_ahorrados'] > 0 ? __(', y te ahorró :time respondiendo', ['time' => ChatResults::duration((int) $now['minutos_ahorrados'])]) : '';
        }

        return ['sales' => $sales, 'work' => $work.'.'];
    }

    /**
     * Los chats de la semana listos para el correo (0.18.0): nota, lo que resolvió la IA, los temas principales y lo que
     * cambió. Las cifras ya vienen formateadas en los hechos.
     *
     * @return array{summary: string, topics: list<array{name: string, chats: string, previous: string, average: string|null}>, text: string, ai: bool}|null
     */
    private static function conversations(mixed $c): ?array
    {
        if (! is_array($c) || ! is_array($c['facts'] ?? null)) {
            return null;
        }
        $week = (array) ($c['facts']['esta_semana'] ?? []);
        $before = $c['facts']['semana_anterior']['nota_promedio'] ?? null;
        $scored = (int) ($week['chats_calificados'] ?? 0);
        $summary = [trans_choice('{1} 1 chat calificado|[0,*] :n chats calificados', $scored, ['n' => Money::number($scored)])];
        if (isset($week['nota_promedio'])) {
            $summary[] = __('nota promedio :note de 5', ['note' => $week['nota_promedio']]).($before === null ? '' : ' ('.__('antes :note', ['note' => $before]).')');
        }
        if (isset($week['resueltos_por_la_ia'])) {
            $summary[] = (string) __('la IA resolvió sola :rate', ['rate' => $week['resueltos_por_la_ia']]);
        }

        return [
            'summary' => implode(' · ', $summary),
            'topics' => array_map(fn (array $t): array => ['name' => (string) $t['tema'], 'chats' => Money::number((int) $t['chats']), 'previous' => Money::number((int) ($t['semana_anterior'] ?? 0)),
                'average' => $t['nota_promedio'] ?? null], array_slice(array_values((array) ($c['facts']['temas_principales'] ?? [])), 0, 5)),
            'text' => (string) ($c['text'] ?? ''),
            'ai' => ($c['source'] ?? '') === 'ai',
        ];
    }

    /**
     * Un embudo de leads listo para el correo: cuántos llegaron a cada etapa en la semana y en la anterior, y debajo, en un
     * párrafo cada uno, dónde se cae, los perdidos con su motivo y los que están quietos. La conclusión, solo si la escribió la IA:
     * la de siempre repite esas tres líneas. El paso entre etapas de una sola semana no va (0.84.0): son personas de semanas
     * distintas y podía decir «133 %»; el de 90 días sí sirve.
     *
     * @param  array<string, mixed>  $f
     * @return array{name: string, stages: list<array{label: string, reached: string, previous: string}>, lines: list<string>, ai: bool}
     */
    private static function leadFunnel(array $f): array
    {
        $list = fn (array $rows, string $label): string => implode(', ', array_map(fn (array $r): string => ($r[$label] ?? __('Sin motivo')).' ('.Money::number((int) $r['count']).')', $rows));
        $lost = (int) ($f['lost']['count'] ?? 0);
        $reasons = array_slice((array) ($f['lost']['reasons'] ?? []), 0, 3);
        $stalled = (array) ($f['stalled'] ?? []);
        $drop = $f['drop'] ?? null;
        $ai = ($f['conclusion']['source'] ?? '') === 'ai';

        return [
            'name' => (string) ($f['pipeline']['name'] ?? ''),
            'stages' => array_map(fn (array $s): array => ['label' => (string) $s['label'], 'reached' => Money::number((int) $s['reached']), 'previous' => Money::number((int) $s['previous'])], array_values((array) ($f['stages'] ?? []))),
            'lines' => array_values(array_filter([
                is_array($drop) && is_numeric($drop['conversion'] ?? null)
                    ? '**'.__('Dónde se cae la venta:').'** '.__('entre «:from» y «:to» pasa :rate de los leads de los últimos 90 días.', ['from' => $drop['from_label'], 'to' => $drop['to_label'], 'rate' => Money::percent((float) $drop['conversion'], 0)])
                    : null,
                $lost > 0 ? '**'.trans_choice('{1} :n lead perdido|[2,*] :n leads perdidos', $lost, ['n' => Money::number($lost)]).'**'.($reasons === [] ? '' : ': '.$list($reasons, 'reason')).'.' : null,
                $stalled !== [] ? '**'.__('Quietos más de :days días:', ['days' => (int) ($f['stale_days'] ?? 7)]).'** '.$list($stalled, 'label').'.' : null,
                $ai ? (string) ($f['conclusion']['text'] ?? '') : null,
            ])),
            'ai' => $ai,
        ];
    }
}
