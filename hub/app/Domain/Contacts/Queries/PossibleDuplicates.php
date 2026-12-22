<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Queries;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactNotDuplicate;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;

/**
 * Personas que pueden ser la misma que un contacto (0.33.0, revisión de módulos K15).
 *
 * El correo y el teléfono ya unen solos (un mismo dato es una misma persona, `IdentityResolver`); lo que queda son
 * personas con el mismo nombre y otro dato: la que escribió por WhatsApp y la que compró con su correo. Los nombres van
 * cifrados, así que la base busca por el índice ciego de cada palabra (`name_prefix_bidx`, como el buscador) y aquí se
 * comparan en claro: el mismo nombre completo sin tildes ni mayúsculas, o el mismo primer nombre y el mismo último
 * apellido («Ana Ruiz» y «Ana María Ruiz»). Un nombre de una sola palabra no sugiere nada (hay demasiadas «Ana»). Nunca
 * sugiere un contacto ya fusionado ni un par que alguien marcó como «No es la misma persona».
 */
final class PossibleDuplicates
{
    public const LIMIT = 5;

    /** Cuántos candidatos por el índice se revisan en claro. */
    private const SCAN = 50;

    /** @return Collection<int, array{contact: Contact, same_city: bool}> */
    public static function for(Workspace $workspace, Contact $contact): Collection
    {
        $words = self::words($contact->first_name.' '.($contact->last_name ?? ''));
        if (count($words) < 2) {
            return collect();
        }
        $keys = ContactSearch::namePrefixes($workspace->id, implode(' ', $words));
        if ($keys === []) {
            return collect();
        }
        // Con lo que se dijo de los perfiles que ya se unieron en este (0.75.0).
        $ids = ExportContactData::contactIds($contact);
        $dismissed = ContactNotDuplicate::query()
            ->where(fn ($q) => $q->whereIn('contact_id', $ids)->orWhereIn('other_id', $ids))
            ->get(['contact_id', 'other_id'])
            ->flatMap(fn (ContactNotDuplicate $p) => [$p->contact_id, $p->other_id])
            ->all();

        $query = Contact::query()->whereKeyNot($contact->id)->whereNull('merged_into_id')->whereNotIn('id', $dismissed);
        foreach ($keys as $key) {
            $query->whereJsonContains('name_prefix_bidx', $key);
        }
        $city = self::normalize((string) $contact->getAttribute('city'));

        return $query->orderByDesc('last_seen_at')->limit(self::SCAN)->get()
            ->filter(fn (Contact $c) => self::sameName($words, self::words($c->first_name.' '.($c->last_name ?? ''))))
            ->map(fn (Contact $c) => ['contact' => $c, 'same_city' => $city !== '' && self::normalize((string) $c->getAttribute('city')) === $city])
            ->sortByDesc(fn (array $row) => $row['same_city'])
            ->take(self::LIMIT)
            ->values();
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    public static function sameName(array $a, array $b): bool
    {
        if (count($a) < 2 || count($b) < 2) {
            return false;
        }

        return $a === $b || ($a[0] === $b[0] && $a[count($a) - 1] === $b[count($b) - 1]);
    }

    /** @return list<string> las palabras del nombre sin tildes, mayúsculas ni signos */
    public static function words(string $name): array
    {
        return array_values(array_filter(explode(' ', self::normalize($name)), fn (string $w) => $w !== ''));
    }

    private static function normalize(string $text): string
    {
        $text = mb_strtolower(\Normalizer::normalize($text, \Normalizer::FORM_D) ?: $text);
        $text = (string) preg_replace('/\p{Mn}/u', '', $text);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text));
    }
}
