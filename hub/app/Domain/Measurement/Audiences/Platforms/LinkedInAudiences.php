<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Audiences\Platforms;

use App\Domain\Measurement\Audiences\Models\AudienceSync;
use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;

/**
 * LinkedIn todavía no sincroniza audiencias (0.66.0: solo conversiones y leads). El destino de LinkedIn aparece en
 * Audiencias con el aviso en palabras y nada se envía.
 */
final class LinkedInAudiences implements AudiencePlatform
{
    public function platform(): Platform
    {
        return Platform::LinkedIn;
    }

    public function missing(AdDestination $destination): string
    {
        return __('Las audiencias de LinkedIn todavía no están disponibles. Por ahora LinkedIn recibe las conversiones y entrega los leads de sus formularios.');
    }

    public function create(AdDestination $destination, AudienceSync $sync): array
    {
        return [new DeliveryResult(DeliveryResult::FAILED, 0, 'linkedin:audiences', $this->missing($destination)), null];
    }

    public function add(AdDestination $destination, string $audienceId, array $members): DeliveryResult
    {
        return new DeliveryResult(DeliveryResult::FAILED, 0, 'linkedin:audiences', $this->missing($destination));
    }

    public function remove(AdDestination $destination, string $audienceId, array $members): DeliveryResult
    {
        return new DeliveryResult(DeliveryResult::FAILED, 0, 'linkedin:audiences', $this->missing($destination));
    }

    public function identifiers(?string $email, ?string $phone, string $defaultCountry): array
    {
        return [];
    }

    public function batchSize(): int
    {
        return 1;
    }
}
