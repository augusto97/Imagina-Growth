<?php

declare(strict_types=1);

namespace App\Ingest\Http;

use Illuminate\Http\JsonResponse;

final class IngestResult
{
    /** @var list<array{event_id: string|null, reason: string}> */
    public array $rejected = [];

    public int $accepted = 0;

    public function reject(?string $eventId, string $reason): void
    {
        $this->rejected[] = ['event_id' => $eventId, 'reason' => $reason];
    }

    /** @param  string|null  $address  `pending` si llegó desde otra dirección y quedó guardado aparte (0.84.0) */
    public function toResponse(?string $address = null): JsonResponse
    {
        return response()->json(['accepted' => $this->accepted, 'rejected' => $this->rejected] + ($address !== null ? ['address' => $address] : []), 202);
    }
}
