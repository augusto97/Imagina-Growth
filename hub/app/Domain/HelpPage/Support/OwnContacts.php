<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Capture\Support\WhatsAppNumber;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;

/**
 * Los correos y teléfonos que el negocio ya les da a sus clientes (0.91.0): el contacto de sus datos y de la ficha del agente, y los números y
 * correos conectados. Cualquier otro que aparezca en una respuesta puede ser el de alguien del equipo, y los del equipo se conocen por nombre.
 */
final class OwnContacts
{
    /**
     * @param  list<string>  $emails  en minúsculas
     * @param  list<string>  $phones  solo dígitos, con el indicativo
     * @param  list<string>  $team  los correos con los que entra el equipo, en minúsculas
     */
    public function __construct(
        public readonly array $emails = [],
        public readonly array $phones = [],
        public readonly array $team = [],
        public readonly string $country = 'CO',
    ) {}

    /** Corre dentro del contexto del espacio de trabajo. */
    public static function of(Workspace $workspace): self
    {
        $country = strtoupper((string) ($workspace->country ?: 'CO'));
        $profile = BusinessProfile::for($workspace);
        $texts = [$profile['contact'], $profile['whatsapp'], AgentSettings::current($workspace->id)->profileTexts()['contact'] ?? ''];
        foreach (ChannelAccount::query()->whereIn('channel', [Channel::WhatsApp->value, Channel::Email->value])->pluck('identity') as $identity) {
            $texts[] = (string) $identity;
        }
        $texts[] = (string) WhatsAppNumber::digits($workspace, WhatsAppNumber::account(null));
        $emails = $phones = [];
        foreach ($texts as $text) {
            array_push($emails, ...InternalContent::emails($text));
            array_push($phones, ...array_filter(array_map(fn (string $raw): ?string => self::phone($raw, $country), [...InternalContent::numbers($text), $text])));
        }

        return new self(array_values(array_unique($emails)), array_values(array_unique($phones)),
            array_values($workspace->users()->pluck('email')->map(fn ($email): string => mb_strtolower((string) $email))->all()), $country);
    }

    /** Los dígitos con el indicativo, o null si no es un teléfono. */
    public static function phone(string $raw, string $country): ?string
    {
        $e164 = Phone::toE164($raw, $country) ?? (preg_match('/^\d{11,13}$/', $raw) === 1 ? Phone::toE164('+'.$raw, $country) : null);

        return $e164 !== null ? ltrim($e164, '+') : null;
    }
}
