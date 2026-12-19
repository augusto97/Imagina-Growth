<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Conversions;

use App\Domain\Measurement\Conversions\Platforms\DataManagerTarget;
use App\Domain\Measurement\Conversions\Platforms\Ga4Target;
use App\Domain\Measurement\Conversions\Platforms\LinkedInTarget;
use App\Domain\Measurement\Conversions\Platforms\MetaCapiTarget;
use App\Domain\Measurement\Conversions\Platforms\MetaMessagingTarget;
use App\Domain\Measurement\Conversions\Platforms\TikTokTarget;
use InvalidArgumentException;

final class TargetRegistry
{
    /** @var array<string, ConversionTarget> */
    private array $targets;

    /**
     * Los que no son un endpoint de un destino (no salen en `all()`): solo los entrega `DeliverConversion` con `get()`.
     *
     * @var array<string, ConversionTarget>
     */
    private array $internal;

    public function __construct(MetaCapiTarget $meta, Ga4Target $ga4, DataManagerTarget $dataManager, TikTokTarget $tiktok, LinkedInTarget $linkedin, MetaMessagingTarget $messaging)
    {
        foreach ([$meta, $ga4, $dataManager, $tiktok, $linkedin] as $target) {
            $this->targets[$target->key()] = $target;
        }
        $this->internal = [$messaging->key() => $messaging];
    }

    /** @return array<string, ConversionTarget> */
    public function all(): array
    {
        return $this->targets;
    }

    public function get(string $key): ConversionTarget
    {
        return $this->targets[$key] ?? $this->internal[$key] ?? throw new InvalidArgumentException("Destino de conversión desconocido: {$key}");
    }
}
