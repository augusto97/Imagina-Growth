<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Data;

final class InboundClassification
{
    /** `personal`: charla social (familia, amigos, saludos, planes): no es un cliente pidiendo algo (lote 0.4.2). */
    public const INTENTS = ['purchase', 'support', 'complaint', 'optout', 'personal', 'other'];

    public const SENTIMENTS = ['positive', 'neutral', 'negative'];

    /**
     * @param  'purchase'|'support'|'complaint'|'optout'|'personal'|'other'  $intent
     * @param  'positive'|'neutral'|'negative'  $sentiment
     * @param  'heuristic'|'ai'  $source
     * @param  bool|null  $waits  si la persona espera que le respondan o hagan algo (0.96.3, `NothingToAnswer`); null si no se sabe
     */
    public function __construct(
        public readonly string $intent,
        public readonly string $sentiment,
        public readonly float $confidence,
        public readonly string $source,
        public readonly ?bool $waits = null,
    ) {}

    public function optOut(): bool
    {
        return $this->intent === 'optout';
    }

    /** @return array{intent: string, sentiment: string, confidence: float, source: string, waits: bool|null} */
    public function toArray(): array
    {
        return ['intent' => $this->intent, 'sentiment' => $this->sentiment, 'confidence' => $this->confidence, 'source' => $this->source, 'waits' => $this->waits];
    }
}
