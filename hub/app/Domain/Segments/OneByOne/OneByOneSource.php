<?php

declare(strict_types=1);

namespace App\Domain\Segments\OneByOne;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Segments\Models\Segment;
use Illuminate\Database\Eloquent\Builder;

/**
 * De dónde sale la lista de «Escribirles uno por uno» (0.27.0, K4): un grupo (`seg_…`, sus miembros). Solo personas
 * sin fusionar y a las que se les puede escribir algo comercial por su relación (familia, equipo y proveedores, no).
 * Corre con el espacio de trabajo activo: el grupo se busca con su alcance.
 */
final class OneByOneSource
{
    private function __construct(public readonly string $key, public readonly ?Segment $segment) {}

    /** La fuente por su clave, o null si no existe (o es de otro espacio de trabajo). */
    public static function find(string $key): ?self
    {
        if (str_starts_with($key, Segment::ID_PREFIX.'_')) {
            $segment = Segment::findByPublicId($key);

            return $segment !== null ? new self($key, $segment) : null;
        }

        return null;
    }

    /**
     * Las personas de la fuente, en un orden estable para las páginas.
     *
     * @return Builder<Contact>
     */
    public function contacts(): Builder
    {
        $query = Contact::query()->whereNull('merged_into_id')
            ->where(fn ($q) => $q->whereNull('relationship')->orWhereNotIn('relationship', ContactRelationship::keysWithout('marketing')));
        $segment = $this->segment;
        if ($segment !== null) {
            $query->whereIn('id', fn ($q) => $q->from('segment_memberships')->select('contact_id')
                ->where('workspace_id', $segment->workspace_id)->where('segment_id', $segment->id))
                ->orderByDesc('last_seen_at');
        }

        return $query->orderBy('id');
    }

    /** ¿Esta persona está en la lista? (así no se le escribe a cualquiera con la clave de un grupo). */
    public function has(Contact $contact): bool
    {
        return $this->contacts()->reorder()->whereKey($contact->id)->exists();
    }

    public function label(): string
    {
        return $this->segment !== null ? (string) $this->segment->name : $this->key;
    }
}
