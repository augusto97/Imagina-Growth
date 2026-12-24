<?php

declare(strict_types=1);

namespace App\Domain\Flows\Watches;

use Illuminate\Contracts\Container\Container;

/** Los momentos que conoce esta versión (0.93.0), en el orden en que los registran sus módulos. */
final class WatchedMoments
{
    /** @var array<string, WatchedMoment>|null */
    private ?array $byKey = null;

    public function __construct(private readonly Container $app) {}

    public function get(string $key): ?WatchedMoment
    {
        return $this->all()[$key] ?? null;
    }

    /** @return array<string, WatchedMoment> */
    public function all(): array
    {
        if ($this->byKey === null) {
            $this->byKey = [];
            foreach ($this->app->tagged(WatchedMoment::TAG) as $moment) {
                if ($moment instanceof WatchedMoment) {
                    $this->byKey[$moment->key()] = $moment;
                }
            }
        }

        return $this->byKey;
    }
}
