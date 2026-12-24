<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Pace;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Carbon\CarbonImmutable;

/**
 * El ritmo de una campaña (0.93.0, docs/diseno/reglas-y-ritmo.md §5): cuántas personas por tanda, cada cuánto, en qué horario y con cuántos
 * chats esperando respuesta se detiene. Vive en `campaigns.pace`; sin él (null) la campaña sale de una vez, como siempre.
 *
 * - `size` personas cada `every` minutos. No reemplaza nada de lo que ya cuida el envío: la hora legal del país de cada persona, su
 *   consentimiento, la frecuencia y la prueba A/B siguen mandando; el ritmo solo hace esperar más.
 * - `hours`: `legal` (todo el horario permitido), `team` (el horario del equipo de Tu negocio) o una franja propia para todos los días.
 * - `pause_at` y `resume_at`: con más de esos chats esperando se detiene y sigue cuando quedan los otros. Los dos en null son tandas fijas,
 *   que no miran los chats.
 */
final readonly class Pace
{
    public const MIN_SIZE = 5;

    public const MAX_SIZE = 5000;

    /** Cada cuántos minutos sale una tanda: de cinco minutos a un día. */
    public const EVERY = [5, 10, 15, 20, 30, 60, 120, 240, 1440];

    public const LEGAL = 'legal';

    public const TEAM = 'team';

    /** Lo más que se puede pedir de chats esperando: por encima, mirar los chats no sirve de nada. */
    public const MAX_CHATS = 500;

    /** @param array{from: string, to: string}|null $between la franja propia, con `hours` en null */
    public function __construct(
        public int $size,
        public int $every,
        public ?string $hours = self::LEGAL,
        public ?array $between = null,
        public ?int $pauseAt = null,
        public ?int $resumeAt = null,
    ) {}

    public static function of(Campaign $campaign): ?self
    {
        return self::from($campaign->pace);
    }

    /**
     * El ritmo guardado o el que llega del panel, siempre dentro de lo posible; null si no hay ninguno.
     *
     * @param  array<array-key, mixed>|null  $raw
     */
    public static function from(?array $raw): ?self
    {
        if ($raw === null || ! is_numeric($raw['size'] ?? null)) {
            return null;
        }
        $every = is_numeric($raw['every'] ?? null) ? (int) $raw['every'] : 10;
        $between = self::between($raw['hours'] ?? null);
        $pause = is_numeric($raw['pause_at'] ?? null) ? max(1, min(self::MAX_CHATS, (int) $raw['pause_at'])) : null;
        // Siempre hay distancia entre los dos números: con uno solo, la campaña prendería y apagaría cada minuto.
        $resume = $pause === null ? null : max(0, min($pause - 1, is_numeric($raw['resume_at'] ?? null) ? (int) $raw['resume_at'] : self::resumeFor($pause)));

        return new self(
            size: max(self::MIN_SIZE, min(self::MAX_SIZE, (int) $raw['size'])),
            every: self::closest($every),
            hours: $between !== null ? null : (($raw['hours'] ?? null) === self::TEAM ? self::TEAM : self::LEGAL),
            between: $between,
            pauseAt: $pause,
            resumeAt: $resume,
        );
    }

    /** Con cuántos chats sigue si se detiene con esos: dos de cada tres. */
    public static function resumeFor(int $pauseAt): int
    {
        return max(0, min($pauseAt - 1, (int) floor($pauseAt * 2 / 3)));
    }

    /** @return array{size: int, every: int, hours: string|array{from: string, to: string}, pause_at: int|null, resume_at: int|null} */
    public function toArray(): array
    {
        return ['size' => $this->size, 'every' => $this->every, 'hours' => $this->between ?? (string) $this->hours, 'pause_at' => $this->pauseAt, 'resume_at' => $this->resumeAt];
    }

    public function withSize(int $size): self
    {
        return new self($size, $this->every, $this->hours, $this->between, $this->pauseAt, $this->resumeAt);
    }

    /** ¿Mira los chats que esperan respuesta? Sin eso, son tandas fijas. */
    public function watchesChats(): bool
    {
        return $this->pauseAt !== null;
    }

    /**
     * El horario del ritmo con la forma de `BusinessHours`, o null si solo manda la hora legal de cada persona. Un equipo sin ningún día de
     * atención no deja la campaña detenida para siempre: vale todo el horario permitido.
     *
     * @return array<string, string|bool|null>|null
     */
    public function schedule(Workspace $workspace): ?array
    {
        if ($this->between !== null) {
            return array_fill_keys(array_values(BusinessHours::DAYS), $this->between['from'].'-'.$this->between['to']) + ['closed_holidays' => false];
        }
        if ($this->hours !== self::TEAM) {
            return null;
        }
        $hours = AgentAttention::teamHours($workspace, AgentSettings::current($workspace->id));

        return BusinessHours::openDays($hours) === [] ? null : $hours;
    }

    /** ¿El horario del ritmo está abierto? La hora legal de cada persona se mira aparte. */
    public function isOpen(Workspace $workspace, CarbonImmutable $at): bool
    {
        $hours = $this->schedule($workspace);

        return $hours === null || BusinessHours::isOpen($workspace, $hours, $at);
    }

    /** El inicio de la tanda siguiente a una que se abrió a esa hora. Se cuenta desde el minuto, porque se mira una vez por minuto. */
    public function nextAfter(CarbonImmutable $openedAt): CarbonImmutable
    {
        return $openedAt->startOfMinute()->addMinutes($this->every);
    }

    /** @return array{from: string, to: string}|null */
    private static function between(mixed $hours): ?array
    {
        if (! is_array($hours)) {
            return null;
        }
        $time = '/^([01]\d|2[0-3]):[0-5]\d$/';
        [$from, $to] = [$hours['from'] ?? null, $hours['to'] ?? null];

        return is_string($from) && is_string($to) && preg_match($time, $from) === 1 && preg_match($time, $to) === 1 && $from < $to ? ['from' => $from, 'to' => $to] : null;
    }

    private static function closest(int $every): int
    {
        $best = self::EVERY[0];
        foreach (self::EVERY as $option) {
            $best = abs($option - $every) < abs($best - $every) ? $option : $best;
        }

        return $best;
    }
}
