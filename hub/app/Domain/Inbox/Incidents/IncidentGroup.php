<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents;

/** Las personas que escriben por lo mismo y las palabras que lo dicen (0.93.0). */
final class IncidentGroup
{
    /**
     * @param  list<string>  $words  lo que tienen en común; con ellas se reconoce al que escriba después (`IncidentGroups::belongs`)
     * @param  list<string>  $people  `contacts.id`
     */
    public function __construct(public readonly array $words, public readonly array $people, public readonly bool $failing) {}

    public function key(): string
    {
        return IncidentGroups::key($this->words);
    }
}
