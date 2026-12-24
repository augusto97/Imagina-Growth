<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Contacts\Queries\ProfileQuery;
use App\Domain\Contacts\Support\ContactName;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadImportRow;
use App\Support\Pii\BlindIndex;

/**
 * Lo que ya hay aquí de las personas de un lote de filas (0.92.0): quién es cada una, su venta abierta y qué ventas ya se habían traído.
 * Se busca todo junto, no fila por fila.
 */
final class Here
{
    /** @var array<int, Contact> persona del archivo → la de aquí */
    private array $contacts = [];

    /** @var array<string, string> correo o teléfono (índice ciego) → de quién es */
    private array $owners = [];

    /** @var array<string, Lead> persona de aquí → su venta abierta */
    private array $open = [];

    /** @var array<string, true> */
    private array $brought = [];

    /**
     * @param  list<int>  $who  las personas del lote
     * @param  list<string>  $refs  las huellas de sus ventas
     */
    public function __construct(private readonly string $workspaceId, Ledger $ledger, array $who, array $refs)
    {
        $who = array_values(array_unique($who));
        $values = [];
        foreach ($who as $person) {
            [, $phones, $emails] = $ledger->reach($person);
            array_push($values, ...array_map($this->phoneIndex(...), $phones), ...array_map($this->emailIndex(...), $emails));
        }
        $this->owners = self::owners($values);
        $people = [];
        foreach (Contact::query()->whereIn('id', array_values(array_unique($this->owners)))->get() as $contact) {
            $people[$contact->id] = $contact->getAttribute('merged_into_id') !== null ? (ProfileQuery::survivor($contact) ?? $contact) : $contact;
        }
        // Un correo o un teléfono de alguien que ya no está no es de nadie.
        $this->owners = array_map(fn (string $id) => $people[$id]->id, array_filter($this->owners, fn (string $id) => isset($people[$id])));
        $byId = [];
        foreach ($people as $contact) {
            $byId[$contact->id] = $contact;
        }
        foreach ($who as $person) {
            $found = $this->match($byId, ...$ledger->reach($person));
            if ($found !== null) {
                $this->contacts[$person] = $found;
            }
        }
        $ids = array_values(array_unique(array_map(fn (Contact $c) => $c->id, $this->contacts)));
        foreach ($ids === [] ? [] : Lead::query()->whereIn('contact_id', $ids)->whereNull('won_at')->whereNull('lost_at')->orderBy('created_at')->get() as $lead) {
            $this->open[$lead->contact_id] = $lead;
        }
        foreach ($refs === [] ? [] : LeadImportRow::query()->whereIn('ref', array_values(array_unique($refs)))->pluck('ref') as $ref) {
            $this->brought[(string) $ref] = true;
        }
    }

    public function contact(int $who): ?Contact
    {
        return $this->contacts[$who] ?? null;
    }

    /** Su venta abierta, si ya tiene una aquí. */
    public function open(Contact $contact): ?Lead
    {
        return $this->open[$contact->id] ?? null;
    }

    public function brought(string $ref): bool
    {
        return isset($this->brought[$ref]);
    }

    /** ¿Ese correo o ese teléfono ya es de otra persona de aquí? */
    public function takenBy(string $index, ?Contact $contact): bool
    {
        return isset($this->owners[$index]) && $this->owners[$index] !== $contact?->id;
    }

    /** Lo que se acaba de guardar, para las filas que siguen en el mismo lote. */
    public function remember(int $who, Contact $contact, ?Lead $open = null): void
    {
        $this->contacts[$who] = $contact;
        if ($open !== null) {
            $this->open[$contact->id] = $open;
        }
    }

    /** @param  list<string>  $indexes */
    public function own(array $indexes, Contact $contact): void
    {
        foreach ($indexes as $index) {
            $this->owners[$index] ??= $contact->id;
        }
    }

    public function phoneIndex(string $phone): string
    {
        return BlindIndex::phone($this->workspaceId, $phone);
    }

    public function emailIndex(string $email): string
    {
        return BlindIndex::email($this->workspaceId, $email);
    }

    /**
     * Quién es aquí: por cualquiera de sus teléfonos y, si no, de sus correos (`Person::same`). El nombre que alguien se puso en
     * WhatsApp no sirve para decir que es otra persona.
     *
     * @param  array<string, Contact>  $people
     * @param  list<string>  $phones
     * @param  list<string>  $emails
     */
    private function match(array $people, string $name, array $phones, array $emails): ?Contact
    {
        foreach ([[$phones, $this->phoneIndex(...), $emails, 'email'], [$emails, $this->emailIndex(...), $phones, 'phone']] as [$values, $index, $mine, $other]) {
            foreach ($values as $value) {
                $contact = $people[$this->owners[$index($value)] ?? ''] ?? null;
                if ($contact === null) {
                    continue;
                }
                $theirs = $contact->getAttribute($other);
                if (Person::same($name, $mine, ContactName::hasRealName($contact) ? $contact->displayName() : '', is_string($theirs) && $theirs !== '' ? [$theirs] : [])) {
                    return $contact;
                }
            }
        }

        return null;
    }

    /**
     * De quién es cada correo o teléfono, por sus identidades y, si faltan, por el índice del contacto (como en la importación de
     * contactos).
     *
     * @param  list<string>  $values
     * @return array<string, string>
     */
    private static function owners(array $values): array
    {
        if ($values === []) {
            return [];
        }
        $owners = ContactIdentity::query()->whereIn('value', $values)->pluck('contact_id', 'value')->map(fn ($id) => (string) $id)->all();
        foreach (['email_bidx', 'phone_bidx'] as $column) {
            $missing = array_values(array_diff($values, array_keys($owners)));
            $owners += $missing === [] ? [] : Contact::query()->whereIn($column, $missing)->whereNull('merged_into_id')->pluck('id', $column)->map(fn ($id) => (string) $id)->all();
        }

        return $owners;
    }
}
