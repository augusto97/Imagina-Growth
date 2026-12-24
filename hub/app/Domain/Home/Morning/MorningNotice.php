<?php

declare(strict_types=1);

namespace App\Domain\Home\Morning;

/**
 * El resumen de la mañana de una persona, listo para decirse (0.89.0): cómo fue ayer, lo que hay que hacer hoy y cuánto más queda. Lo arma
 * `MorningNotices`; el correo lo muestra con sus botones (`MorningNoticeMail`) y WhatsApp y el celular, en una línea.
 *
 * @phpstan-type Point array{key: string, title: string, why: string, action: string, to: string, value: float|null}
 * @phpstan-type Alert array{key: string, title: string, body: string, to: string|null, value: float|null, new: bool}
 */
final readonly class MorningNotice
{
    /**
     * @param  string  $since  «ayer» o «desde el viernes»
     * @param  string  $happened  lo de ayer en una o dos frases; vacío si no hubo movimiento
     * @param  int  $waiting  chats que esperan a una persona
     * @param  list<Alert>  $alerts  lo que ya grita en rojo arriba del Inicio
     * @param  list<Point>  $points  los que tocan hoy, en el orden del Inicio; `to` es una ruta dentro del negocio
     * @param  int  $others  los demás que siguen en el Inicio
     */
    public function __construct(
        public string $greeting,
        public string $since,
        public string $happened,
        public int $waiting,
        public bool $newWaiting,
        public array $alerts,
        public array $points,
        public int $others,
    ) {}

    /** ¿Hay algo que no se le haya dicho? */
    public function hasNews(): bool
    {
        return $this->news() !== [];
    }

    /** El asunto del correo: lo primero que hay que hacer o, sin nada nuevo, cómo fue ayer. */
    public function subject(): string
    {
        $news = $this->news();

        return match (count($news)) {
            0 => __('home.daily.quiet', ['since' => $this->since]),
            1 => $news[0],
            default => trans_choice('home.daily.more', count($news) - 1, ['first' => $news[0], 'n' => count($news) - 1]),
        };
    }

    /** El título en el celular; lo demás va en `detail`. */
    public function title(): string
    {
        return $this->news()[0] ?? __('home.daily.quiet', ['since' => $this->since]);
    }

    /** Debajo del título: lo demás que hay que hacer, o por qué importa si es una sola cosa, y cómo fue ayer. */
    public function detail(): string
    {
        $rest = array_slice($this->news(), 1);

        return self::join([
            $rest !== [] ? __('home.daily.also', ['list' => self::join(array_map(self::sentence(...), $rest))]) : ($this->urgent()[0]['body'] ?? $this->points[0]['why'] ?? ''),
            $this->happened, $this->newWaiting ? '' : $this->waitingText(), $this->points === [] ? $this->othersText() : '',
        ]);
    }

    /** El saludo y cómo va todo, en una línea. */
    public function summary(): string
    {
        return self::join([self::sentence($this->greeting), ...array_map(fn (array $a) => self::sentence($a['title']), $this->alerts), $this->happened, $this->waitingText()]);
    }

    /** Lo que hay que hacer hoy, en una línea: «Para hoy: 1) … 2) … Quedan 4 pendientes más en tu Inicio.» */
    public function todo(): string
    {
        $titles = array_map(fn (array $p) => self::sentence($p['title']), $this->points);
        $list = count($titles) > 1 ? array_map(fn (string $title, int $i) => ($i + 1).') '.$title, $titles, array_keys($titles)) : $titles;

        return self::join([$list !== [] ? __('home.daily.todo', ['list' => self::join($list)]) : '', $this->othersText()]);
    }

    /** Todo, en una sola línea: una plantilla de WhatsApp no acepta saltos. */
    public function line(): string
    {
        return self::join([$this->summary(), $this->todo()]);
    }

    /** Lo que abre, dentro del negocio: el Inicio en el primer punto, o arriba si lo primero es un aviso en rojo. */
    public function path(): string
    {
        return $this->urgent() !== [] || $this->points === [] ? '' : self::pointPath($this->points[0]['key']);
    }

    public static function pointPath(string $key): string
    {
        return '?punto='.rawurlencode($key);
    }

    public function waitingText(): string
    {
        return $this->waiting > 0 ? self::sentence($this->waitingTitle()) : '';
    }

    public function othersText(): string
    {
        return $this->others > 0 ? trans_choice('home.daily.'.($this->points !== [] ? 'others' : 'pending'), $this->others, ['n' => $this->others]) : '';
    }

    /** @return list<string> lo nuevo, de lo más urgente a lo menos */
    private function news(): array
    {
        return [...array_column($this->urgent(), 'title'), ...array_column($this->points, 'title'), ...($this->newWaiting ? [$this->waitingTitle()] : [])];
    }

    /** @return list<Alert> los avisos en rojo que no se le han dicho */
    private function urgent(): array
    {
        return array_values(array_filter($this->alerts, fn (array $a) => $a['new']));
    }

    private function waitingTitle(): string
    {
        return trans_choice('home.daily.waiting', $this->waiting, ['n' => $this->waiting]);
    }

    /** Con su punto final, si no termina ya en otro signo. */
    private static function sentence(string $text): string
    {
        return $text === '' || preg_match('/[.!?…»]$/u', $text) === 1 ? $text : $text.'.';
    }

    /** @param list<string> $parts */
    private static function join(array $parts): string
    {
        return implode(' ', array_filter($parts, fn (string $part) => $part !== ''));
    }
}
