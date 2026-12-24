<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports\Sources;

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Contacts\Support\ContactFieldValues;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Sheets\Data\SheetDate;
use App\Domain\Sheets\Exports\ExportColumn;
use App\Domain\Sheets\Exports\ExportRecord;
use App\Domain\Sheets\Exports\ExportScope;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Los clientes nuevos: quien quedó en Clientes desde esa fecha y no es de la familia, del equipo ni un proveedor. La fecha es la de la
 * primera vez que se vio: un cliente de hace años que llega al importar la tienda no es nuevo.
 */
final class ContactsSource extends ExportSource
{
    /** Un campo propio del negocio va con esta marca y su clave. */
    private const OWN = 'field:';

    public function columns(ExportScope $scope): array
    {
        $store = Order::query()->exists();

        return [
            self::column('created_at', 'datetime', true, title: 'arrived_at'),
            ...array_values(self::personColumns(city: true)),
            self::column('origin', 'text', true),
            self::column('lifecycle', 'text', true),
            self::column('orders_count', 'number', $store),
            self::column('revenue', 'money', $store, self::decimals($scope->currency())),
            self::column('last_order_at', 'date', $store),
            self::column('tags', 'text', true),
            self::column('accepts_whatsapp'),
            self::column('accepts_email'),
            self::column('birthday', 'date'),
            ...ContactField::query()->orderBy('position')->orderBy('id')->get(['key', 'label'])
                ->map(fn (ContactField $f): ExportColumn => new ExportColumn(self::OWN.$f->key, (string) $f->label))->all(),
            self::column('url'),
        ];
    }

    public function values(ExportScope $scope, array $ids): array
    {
        $contacts = Contact::query()->whereNull('merged_into_id')->whereIn('id', $ids['contact'] ?? [])->get();
        $consents = [];
        foreach (DB::table('contact_consents')->where('workspace_id', $scope->workspace->id)->whereIn('contact_id', $contacts->modelKeys())->where('purpose', 'marketing')
            ->where('status', 'granted')->whereIn('channel', ['whatsapp', 'email'])->get(['contact_id', 'channel']) as $row) {
            $consents[(string) $row->contact_id][(string) $row->channel] = true;
        }
        $outside = ContactRelationship::keysWithout('business');
        $out = [];
        foreach ($contacts as $contact) {
            $at = $contact->first_seen_at ?? $contact->created_at;
            $own = (array) $contact->getAttribute('custom_attributes');
            $birthday = $contact->getAttribute('birthday');
            $last = $contact->getAttribute('last_order_at');
            $record = [
                'created_at' => self::time($scope, $at),
                ...self::person($contact),
                'origin' => self::channel(((array) $contact->getAttribute('first_source'))['channel'] ?? null),
                'lifecycle' => self::word('imagina_base.lifecycle', (string) $contact->getAttribute('lifecycle_stage')),
                'orders_count' => (int) $contact->getAttribute('orders_count'),
                'revenue' => self::money($contact->getAttribute('revenue_total_ws')),
                'last_order_at' => $last instanceof CarbonInterface ? self::day($scope, $last) : null,
                'tags' => implode(', ', array_filter(array_map('strval', (array) $contact->getAttribute('tags')))) ?: null,
                'accepts_whatsapp' => (string) __(isset($consents[$contact->id]['whatsapp']) ? 'Sí' : 'No'),
                'accepts_email' => (string) __(isset($consents[$contact->id]['email']) ? 'Sí' : 'No'),
                'birthday' => $birthday instanceof CarbonInterface ? SheetDate::day($birthday) : null,
                'url' => $scope->url('contactos/'.$contact->publicId()),
            ];
            foreach ($own as $key => $value) {
                $record[self::OWN.$key] = ContactFieldValues::display($value) ?: null;
            }
            $known = $contact->email_bidx !== null || $contact->phone_bidx !== null || $contact->displayName() !== '';
            $out[$contact->id] = new ExportRecord($record, $contact->id, $known && $scope->reaches($at) && ! in_array($contact->getAttribute('relationship'), $outside, true));
        }

        return $out;
    }

    protected function parts(ExportScope $scope): array
    {
        $outside = ContactRelationship::keysWithout('business');
        $query = DB::table('contacts')->where('contacts.workspace_id', $scope->workspace->id)->whereNull('contacts.merged_into_id')->whereNull('contacts.deleted_at')
            ->where(fn (Builder $q) => $q->whereNotNull('contacts.email_bidx')->orWhereNotNull('contacts.phone_bidx')->orWhereNotNull('contacts.first_name'))
            ->when($outside !== [], fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereNull('contacts.relationship')->orWhereNotIn('contacts.relationship', $outside)));

        return [['record' => 'contact', 'query' => $query, 'id' => 'contacts.id', 'at' => 'COALESCE(contacts.first_seen_at, contacts.created_at)', 'contact' => 'contacts.id']];
    }
}
