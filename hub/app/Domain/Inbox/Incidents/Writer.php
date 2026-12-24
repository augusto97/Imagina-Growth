<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents;

/** Una persona que escribió en la última hora y de qué habla (0.93.0). Sin lo que escribió: solo palabras sueltas y en qué chats. */
final class Writer
{
    /**
     * @param  list<string>  $words  las de `IncidentWords`, de todos sus mensajes de esa hora
     * @param  array<string, int>  $chats  `conversations.id` → cuándo escribió ahí por última vez
     * @param  bool  $invited  el negocio le escribió primero (una campaña, una automatización, un mensaje a varios chats) o llegó de un anuncio en las
     *                         últimas 48 horas: lo que pregunta es lo que se buscaba
     * @param  string|null  $campaign  la última campaña que le llegó
     * @param  list<string>  $messages  sus mensajes de esa hora (`messages.id`), del más viejo al más nuevo
     */
    public function __construct(
        public readonly string $contact,
        public array $words,
        public array $chats = [],
        public bool $invited = false,
        public ?string $campaign = null,
        public array $messages = [],
        public int $first = 0,
    ) {}

    public function fails(): bool
    {
        return in_array(IncidentWords::FAILS, $this->words, true);
    }

    /**
     * De qué habla, con la campaña que contesta como si fuera una palabra más: «no me sirve» a secas habla de lo que le acaban de mandar.
     *
     * @return list<string>
     */
    public function about(): array
    {
        return $this->campaign !== null && $this->fails() ? [...$this->words, IncidentWords::CAMPAIGN.$this->campaign] : $this->words;
    }
}
