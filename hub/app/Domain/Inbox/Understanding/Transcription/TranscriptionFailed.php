<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Transcription;

use App\Domain\Inbox\Understanding\MediaNotUnderstood;

/**
 * No se pudo transcribir. `reason` es una de `MediaUnderstanding::REASONS` (lo que ve la bandeja); `retryable` dice si
 * vale la pena que la cola lo intente otra vez (el servicio está cargando el modelo o no respondió).
 */
final class TranscriptionFailed extends MediaNotUnderstood {}
