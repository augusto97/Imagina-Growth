<?php

declare(strict_types=1);

namespace App\Domain\Cases\Actions;

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Exceptions\CaseFormFull;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseInput;
use App\Domain\Cases\Support\CaseLimits;
use App\Domain\Cases\Support\CaseUploads;
use App\Domain\Cases\Support\OrderProof;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Actions\CaptureContact;
use App\Domain\Contacts\Data\CaptureInput;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\ClientIp;
use App\Support\Pii\BlindIndex;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Abre el caso de quien llenó el formulario público (0.91.0, docs/diseno/casos-pqr-ayuda.md §5).
 *
 * - **Lo que escribe no prueba quién es.** El caso queda con `known: false`, el contacto que ya existe no cambia y lo que escribió se guarda
 *   aparte (`sender`), para que el equipo vea a nombre de quién llegó. Por WhatsApp no se le escribe hasta que esa persona escriba.
 * - **Mandarlo dos veces es un solo caso:** dos toques (la misma página y lo mismo escrito) o volver atrás y mandar lo mismo ese día. Si la
 *   segunda vez trae fotos, se suman al que ya estaba.
 * - **El pedido** se une solo si es de ese contacto. A la persona no se le dice si se encontró: sería una forma de averiguarlo.
 * - **Con la firma de la tienda** (`OrderProof`, «Tengo un problema con este pedido») sí sabemos quién es: el caso queda unido a ese pedido y a su
 *   cuenta, con `known: true`, aunque escriba otro correo.
 *
 * Los topes al día (`igr-public.cases`) no cuentan los repetidos. Corre con el espacio de trabajo activo.
 *
 * @phpstan-import-type Upload from CaseUploads
 *
 * @phpstan-type Data array{kind: string, what: string, order: string|null, name: string, email: string|null, phone: string|null}
 */
final class OpenCaseFromForm
{
    public function __construct(private readonly CaseDesk $desk, private readonly CaptureContact $capture) {}

    /**
     * @param  Data  $data  ya revisados: el teléfono en formato internacional
     * @param  list<Upload>  $uploads
     * @param  string  $stamp  el sello de la página desde la que se envió
     * @param  string|null  $ip  para el tope; nunca se guarda
     * @param  OrderProof|null  $proof  el pedido que firmó la tienda con la cuenta abierta
     */
    public function handle(Workspace $workspace, ?Site $site, array $data, array $uploads, string $stamp, ?string $ip, ?OrderProof $proof = null): SupportCase
    {
        $clientId = 'f'.substr(hash('sha256', $stamp.'|'.json_encode($data)), 0, 40);
        $open = fn (): SupportCase => $this->open($workspace, $site, $data, $uploads, $clientId, $ip, $proof);
        try {
            return Cache::lock('igr-case-form:'.$workspace->id.':'.$clientId, 30)->block(12, $open);
        } catch (LockTimeoutException) {
            return $open(); // la clave única de `support_cases` sigue ahí
        }
    }

    /**
     * @param  Data  $data
     * @param  list<Upload>  $uploads
     */
    private function open(Workspace $workspace, ?Site $site, array $data, array $uploads, string $clientId, ?string $ip, ?OrderProof $proof): SupportCase
    {
        $made = SupportCase::query()->where('client_id', $clientId)->first();
        if ($made !== null) {
            return $made;
        }
        $same = $this->same($workspace, $data, $proof?->contact->id);
        if ($same !== null) {
            $case = $uploads !== [] ? $this->desk->add($same, 'customer', '', CaseUploads::files($uploads), $clientId) : $same;
        } else {
            $this->mustFit($workspace, $data, $ip);
            [$first, $last] = array_pad(preg_split('/\s+/u', $data['name'], 2) ?: [$data['name']], 2, null);
            $contact = $proof->contact ?? $this->capture->handle($workspace, $site, new CaptureInput(source: 'case_form', email: $data['email'], phone: $data['phone'], firstName: $first, lastName: $last))->contact;
            $orderId = $proof->orderId ?? ($data['order'] !== null ? self::order($contact, $data['order']) : null);
            $case = $this->desk->open(new CaseInput(
                kind: $data['kind'], what: $data['what'], contact: $contact, orderId: $orderId, reference: $orderId === null ? $data['order'] : null, known: $proof !== null,
                files: CaseUploads::files($uploads), sender: ['name' => $data['name'], 'email' => $data['email'], 'phone' => $data['phone']],
            ), 'form', null, $clientId);
        }
        CaseUploads::drop($uploads);

        return $case;
    }

    /** @param  Data  $data */
    private function mustFit(Workspace $workspace, array $data, ?string $ip): void
    {
        $fits = CaseLimits::allow('new:'.$workspace->id.':'.ClientIp::key($ip), CaseLimits::max('per_network_per_day'));
        foreach (self::indexes($workspace, $data) as $who) {
            $fits = $fits && CaseLimits::allow('who:'.$workspace->id.':'.substr($who, 0, 32), CaseLimits::max('per_person_per_day'));
        }
        if (! $fits || ! CaseLimits::allow('all:'.$workspace->id, CaseLimits::max('per_workspace_per_day'))) {
            throw new CaseFormFull;
        }
    }

    /**
     * El que ya mandó hoy, igual a este: volvió atrás y tocó «Enviar» otra vez.
     *
     * @param  Data  $data
     */
    private function same(Workspace $workspace, array $data, ?string $contactId): ?SupportCase
    {
        $who = ContactIdentity::query()->whereIn('type', ['email_hash', 'phone_hash'])->whereIn('value', self::indexes($workspace, $data))->pluck('contact_id')->push($contactId)->filter()->unique()->all();
        $flat = fn (?string $text): string => trim((string) preg_replace('/\s+/u', ' ', (string) $text));

        return $who === [] ? null : SupportCase::query()->whereIn('contact_id', $who)->where('created_via', 'form')->where('kind', $data['kind'])->whereIn('status', SupportCase::OPEN)
            ->where('created_at', '>', now()->subDay())->orderByDesc('id')->limit(10)->get()
            ->first(fn (SupportCase $case): bool => $flat($case->what) === $flat($data['what']) && ($case->sender['email'] ?? null) === $data['email'] && ($case->sender['phone'] ?? null) === $data['phone']);
    }

    /**
     * El correo y el teléfono que escribió, como se buscan.
     *
     * @param  Data  $data
     * @return list<string>
     */
    private static function indexes(Workspace $workspace, array $data): array
    {
        return array_values(array_filter([$data['email'] !== null ? BlindIndex::email($workspace->id, $data['email']) : null, $data['phone'] !== null ? BlindIndex::phone($workspace->id, $data['phone']) : null]));
    }

    /** El pedido de esa persona con ese número; null si no tiene ninguno así. */
    public static function order(Contact $contact, string $number): ?string
    {
        // Primero por el número que ve el cliente: con un plugin de numeración no es el ID de la tienda.
        $id = Order::query()->where('contact_id', $contact->id)->where(fn ($q) => $q->where('number', $number)->orWhere('external_id', $number))
            ->orderByRaw('number = ? desc', [$number])->orderByDesc('id')->value('id');

        return is_string($id) ? $id : null;
    }
}
