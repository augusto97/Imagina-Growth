<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Premium;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Ids\PrefixedId;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Datos del contacto que se proponen desde el chat y las notas de voz (0.19.0, función `contact_fields`, económica;
 * competencia-experiencia.md §3 #26, inteligencia.md §6.16): nombre, correo, ciudad, cumpleaños y empresa, **solo los
 * que faltan** en el perfil. Nada se guarda sin «Guardar»; «Descartar» no lo vuelve a proponer (180 días).
 *
 * - El correo sale sin IA (expresión regular sobre lo que escribió el cliente). Los demás, con la IA y solo si lo que
 *   escribió tiene una pista («me llamo», «vivo en», «cumplo»…: `CUES`); la IA lee lo del cliente sin correos ni
 *   teléfonos (`PiiScrubber`).
 * - Cada dato va amarrado a la frase del cliente que lo dice (`quote`): la frase está en un mensaje del cliente y el
 *   valor está en la frase. Si no, se descarta. Nunca cédula, NIT ni otros números de documento (se descarta todo valor
 *   con 6 dígitos o más y toda frase que hable de documentos), ni teléfonos ni direcciones.
 * - El cumpleaños solo con día, mes y año (la fecha del perfil lleva año); sin año no se propone.
 * - El correo queda cifrado con su índice ciego (`BlindIndex`) y su identidad `email_hash`; si ya es de otro contacto
 *   no se propone ni se guarda.
 * - En caché por el último mensaje del cliente: un mensaje nuevo vuelve a leer. Nada de esto va a los registros.
 */
final class ContactFieldSuggestions
{
    public const FEATURE = 'contact_fields';

    public const FIELDS = ['name', 'email', 'city', 'birthday', 'company'];

    /** La empresa va en los atributos propios del contacto con esta clave. */
    public const COMPANY_ATTRIBUTE = 'empresa';

    /** Mensajes del cliente que lee (los últimos). */
    private const HISTORY = 40;

    /** Pistas de que el cliente dijo un dato suyo: sin ninguna, no se llama a la IA. */
    private const CUES = '/\b(me llamo|mi nombre|soy|habla|hablas con|le escribe|te escribe|vivo|estoy en|desde|ciudad|cumplo|cumpleanos|naci|nacimiento|empresa|trabajo en|trabajo para|compania|negocio|de parte de)\b/u';

    /** Una frase que habla de documentos nunca se usa. */
    private const DOCUMENTS = '/\b(cedula|c\.?c\.?|nit|rut|rfc|curp|pasaporte|documento|identificacion|dni|tarjeta)\b/u';

    public function __construct(private readonly AiGateway $ai, private readonly RecordAuditLog $audit) {}

    /**
     * Lo que se propone ahora para el contacto del chat.
     *
     * @return list<array{field: string, value: string, quote: string, source: 'chat'|'voice', message_id: string}>
     */
    public function for(Conversation $conversation): array
    {
        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        if ($contact === null) {
            return [];
        }
        $missing = self::missing($contact);
        if ($missing === []) {
            return [];
        }
        $messages = self::customerMessages($conversation);
        if ($messages === []) {
            return [];
        }
        $last = (string) array_key_last($messages);
        // Por el último mensaje del cliente: guardar un dato no vuelve a leer (lo guardado sale de la lista solo).
        $key = RedisKey::for($conversation->workspace_id, 'inbox:fields:'.$conversation->id.':'.$last);
        /** @var list<array{field: string, value: string, quote: string, source: 'chat'|'voice', message_id: string}>|null $found */
        $found = Cache::get($key);
        if ($found === null) {
            [$found, $retry] = $this->extract($conversation, $missing, $messages);
            Cache::put($key, $found, $retry ? now()->addMinutes(10) : now()->addDays(7));
        }
        $dismissed = self::dismissed($contact);

        return array_values(array_filter($found, fn (array $s) => in_array($s['field'], self::missing($contact), true)
            && ! in_array(self::hash($s['field'], $s['value']), $dismissed, true)
            && ($s['field'] !== 'email' || self::emailOwner($contact, $s['value']) === null)
            && ($s['field'] !== 'name' || self::nameUseful($contact, $s['value']))));
    }

    /**
     * «Guardar»: solo un dato que se está proponiendo ahora; nunca pisa un dato que ya tiene el perfil.
     *
     * @throws InvalidArgumentException si ya no se propone o el correo es de otro contacto
     */
    public function apply(Conversation $conversation, string $field, string $value, string $actor): Contact
    {
        $match = $this->current($conversation, $field, $value);
        /** @var Contact $contact */
        $contact = Contact::query()->findOrFail($conversation->contact_id);
        DB::transaction(function () use ($contact, $match, $actor): void {
            $value = $match['value'];
            switch ($match['field']) {
                case 'name':
                    [$first, $last] = self::splitName($value);
                    $contact->forceFill(['first_name' => $first, 'last_name' => $last ?? $contact->last_name]);
                    $contact->setAttribute('name_prefix_bidx', IdentityResolver::namePrefixes($contact->workspace_id, ($contact->first_name ?? '').' '.($contact->last_name ?? '')));
                    break;
                case 'email':
                    if (self::emailOwner($contact, $value) !== null) {
                        throw new InvalidArgumentException(__('Ese correo ya es de otro contacto.'));
                    }
                    $bidx = BlindIndex::email($contact->workspace_id, $value);
                    $contact->forceFill(['email' => BlindIndex::normalizeEmail($value), 'email_bidx' => $bidx]);
                    ContactIdentity::query()->firstOrCreate(
                        ['workspace_id' => $contact->workspace_id, 'type' => 'email_hash', 'value' => $bidx],
                        ['contact_id' => $contact->id, 'first_seen_at' => now(), 'last_seen_at' => now()],
                    );
                    break;
                case 'city':
                    $contact->forceFill(['city' => $value]);
                    break;
                case 'birthday':
                    $contact->forceFill(['birthday' => $value]);
                    break;
                case 'company':
                    $attributes = (array) ($contact->custom_attributes ?? []);
                    $attributes[self::COMPANY_ATTRIBUTE] = $value;
                    $contact->forceFill(['custom_attributes' => $attributes]);
                    break;
            }
            $contact->save();
            $this->audit->handle('contact.updated', $contact, ['fields' => [$match['field']], 'via' => 'inbox_suggestion', 'source' => $match['source']], $contact->workspace_id, null, $actor);
        });
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'contact', $conversation->assignee_id));

        return $contact;
    }

    /**
     * «Descartar»: no se vuelve a proponer ese valor para ese campo.
     *
     * @throws InvalidArgumentException si ya no se propone
     */
    public function dismiss(Conversation $conversation, string $field, string $value): void
    {
        $match = $this->current($conversation, $field, $value);
        /** @var Contact $contact */
        $contact = Contact::query()->findOrFail($conversation->contact_id);
        $key = self::dismissedKey($contact);
        $list = self::dismissed($contact);
        $list[] = self::hash($match['field'], $match['value']);
        Cache::put($key, array_values(array_unique(array_slice($list, -200))), now()->addDays(180));
    }

    /** @return array{field: string, value: string, quote: string, source: 'chat'|'voice', message_id: string} */
    private function current(Conversation $conversation, string $field, string $value): array
    {
        foreach ($this->for($conversation) as $s) {
            if ($s['field'] === $field && $s['value'] === $value) {
                return $s;
            }
        }
        throw new InvalidArgumentException(__('Ese dato ya no está propuesto.'));
    }

    /**
     * Los campos que faltan en el perfil.
     *
     * @return list<string>
     */
    public static function missing(Contact $contact): array
    {
        $empty = fn (mixed $v): bool => $v === null || (is_string($v) && trim($v) === '');
        $company = ((array) ($contact->custom_attributes ?? []))[self::COMPANY_ATTRIBUTE] ?? null;

        return array_values(array_filter([
            $empty($contact->first_name) || $empty($contact->last_name) ? 'name' : null,
            $empty($contact->email) ? 'email' : null,
            $empty($contact->getAttribute('city')) ? 'city' : null,
            $contact->getAttribute('birthday') === null ? 'birthday' : null,
            $empty($company) ? 'company' : null,
        ]));
    }

    /**
     * Lo que escribió (o dijo en una nota de voz) el cliente, del más viejo al más nuevo, por id de mensaje.
     *
     * @return array<string, array{text: string, voice: bool}>
     */
    private static function customerMessages(Conversation $conversation): array
    {
        $rows = Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::HISTORY)->get()->reverse();
        $out = [];
        foreach ($rows as $m) {
            $payload = (array) $m->payload;
            $text = trim(SharedContent::describe($payload));
            if ($text === '') {
                continue;
            }
            $heard = SharedContent::heard($payload);
            $out[(string) $m->id] = ['text' => $heard ?? $text, 'voice' => $heard !== null];
        }

        return $out;
    }

    /**
     * @param  list<string>  $missing
     * @param  array<string, array{text: string, voice: bool}>  $messages
     * @return array{0: list<array{field: string, value: string, quote: string, source: 'chat'|'voice', message_id: string}>, 1: bool}
     */
    private function extract(Conversation $conversation, array $missing, array $messages): array
    {
        $out = [];
        if (in_array('email', $missing, true)) {
            foreach (array_reverse($messages, true) as $id => $m) {
                if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', $m['text'], $hit) === 1 && filter_var($hit[0], FILTER_VALIDATE_EMAIL) !== false) {
                    $out[] = ['field' => 'email', 'value' => BlindIndex::normalizeEmail($hit[0]), 'quote' => self::sentence($m['text'], $hit[0]),
                        'source' => $m['voice'] ? 'voice' : 'chat', 'message_id' => PrefixedId::encode(Message::ID_PREFIX, (string) $id)];
                    break;
                }
            }
        }
        $ask = array_values(array_diff($missing, ['email']));
        $scrubbed = array_map(fn (array $m) => ['text' => (string) PiiScrubber::scrub($m['text']), 'voice' => $m['voice']], $messages);
        $hasCue = (bool) array_filter($scrubbed, fn (array $m) => preg_match(self::CUES, self::norm($m['text'])) === 1);
        if ($ask === [] || ! $hasCue || ! $this->ai->available($conversation->workspace_id)) {
            return [$out, false];
        }
        $lines = [];
        foreach (array_values($scrubbed) as $i => $m) {
            $lines[] = '['.($i + 1).'] '.($m['voice'] ? '(nota de voz) ' : '').mb_substr($m['text'], 0, 600);
        }
        try {
            $result = $this->ai->generate(AiRequest::ask($conversation->workspace_id, self::FEATURE, self::system(),
                'Datos que faltan: '.implode(', ', array_map(fn (string $f) => self::label($f), $ask))."\n\nLo que escribió el cliente:\n".mb_substr(implode("\n", $lines), -9000),
                self::schema($ask)));
        } catch (AiUnavailable) {
            return [$out, true];
        }
        if ($result->refused()) {
            return [$out, false];
        }
        $seen = [];
        foreach ((array) ($result->json['datos'] ?? []) as $d) {
            if (! is_array($d)) {
                continue;
            }
            $field = self::field((string) ($d['campo'] ?? ''));
            if ($field === null || ! in_array($field, $ask, true) || isset($seen[$field])) {
                continue;
            }
            $ok = self::grounded($field, trim((string) ($d['valor'] ?? '')), trim((string) ($d['frase'] ?? '')), $scrubbed);
            if ($ok !== null) {
                $seen[$field] = true;
                $out[] = ['field' => $field, 'value' => $ok['value'], 'quote' => $ok['quote'], 'source' => $ok['voice'] ? 'voice' : 'chat', 'message_id' => PrefixedId::encode(Message::ID_PREFIX, $ok['id'])];
            }
        }

        return [$out, false];
    }

    /**
     * Un dato de la IA solo vale amarrado a lo que escribió el cliente.
     *
     * @param  array<string, array{text: string, voice: bool}>  $messages
     * @return array{value: string, quote: string, id: string, voice: bool}|null
     */
    public static function grounded(string $field, string $value, string $quote, array $messages): ?array
    {
        if ($value === '' || $quote === '' || mb_strlen($value) > 120 || mb_strlen($quote) > 300) {
            return null;
        }
        $q = self::norm($quote);
        if (preg_match(self::DOCUMENTS, $q) === 1 || ($field !== 'birthday' && preg_match('/\d{6,}/', (string) preg_replace('/[\s.\-]/', '', $value)) === 1)) {
            return null;
        }
        $from = null;
        foreach ($messages as $id => $m) {
            if (str_contains(self::norm($m['text']), $q)) {
                $from = ['id' => (string) $id, 'voice' => $m['voice']];
            }
        }
        if ($from === null) {
            return null;
        }
        if ($field === 'birthday') {
            $date = self::date($value);
            if ($date === null || ! str_contains($q, (string) $date->day) || ! str_contains($q, (string) $date->year)) {
                return null;
            }
            $value = $date->toDateString();
        } else {
            if (PiiScrubber::scrub($value) !== $value || ! str_contains($q, self::norm($value))) {
                return null;
            }
            if ($field === 'name' && (preg_match("/^[\p{L}][\p{L}'\- ]*$/u", $value) !== 1 || count(preg_split('/\s+/u', $value) ?: []) > 4)) {
                return null;
            }
            $value = in_array($field, ['name', 'city'], true) ? mb_convert_case(mb_strtolower($value), MB_CASE_TITLE) : $value;
        }

        return ['value' => $value, 'quote' => $quote, 'id' => $from['id'], 'voice' => $from['voice']];
    }

    private static function date(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (Throwable) {
            return null;
        }
        if (! $date instanceof CarbonImmutable || $date->toDateString() !== $value || $date->year < 1900 || ! $date->isPast()) {
            return null;
        }

        return $date;
    }

    /** @return array{0: string, 1: string|null} nombre y apellido; si ya tenía nombre, el apellido es lo que sigue */
    private static function splitName(string $value): array
    {
        $words = preg_split('/\s+/u', trim($value)) ?: [];
        $first = (string) array_shift($words);
        $rest = $words !== [] ? implode(' ', $words) : null;

        return [$first, $rest];
    }

    /** Un nombre solo sirve si agrega algo: distinto del que tiene y, si ya tiene nombre, con apellido. */
    private static function nameUseful(Contact $contact, string $value): bool
    {
        $current = self::norm(trim(($contact->first_name ?? '').' '.($contact->last_name ?? '')));
        $words = preg_split('/\s+/u', trim($value)) ?: [];

        return self::norm($value) !== $current && ($current === '' || count($words) >= 2);
    }

    private static function emailOwner(Contact $contact, string $email): ?string
    {
        $bidx = BlindIndex::email($contact->workspace_id, $email);
        $owner = Contact::query()->where('email_bidx', $bidx)->whereKeyNot($contact->id)->value('id')
            ?? ContactIdentity::query()->where('type', 'email_hash')->where('value', $bidx)->where('contact_id', '!=', $contact->id)->value('contact_id');

        return is_string($owner) ? $owner : null;
    }

    /** @return list<string> */
    private static function dismissed(Contact $contact): array
    {
        $list = Cache::get(self::dismissedKey($contact));

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    private static function dismissedKey(Contact $contact): string
    {
        return RedisKey::for($contact->workspace_id, 'contact-fields:dismissed:'.$contact->id);
    }

    private static function hash(string $field, string $value): string
    {
        return substr(hash('sha256', $field.'|'.self::norm($value)), 0, 24);
    }

    private static function sentence(string $text, string $needle): string
    {
        foreach (preg_split('/(?<=[.!?\n])\s+/u', $text) ?: [] as $part) {
            if (str_contains($part, $needle)) {
                return mb_substr(trim($part), 0, 300);
            }
        }

        return mb_substr($needle, 0, 300);
    }

    public static function norm(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower(Str::ascii($text))));
    }

    private static function field(string $campo): ?string
    {
        return match (self::norm($campo)) {
            'nombre' => 'name',
            'ciudad' => 'city',
            'cumpleanos' => 'birthday',
            'empresa' => 'company',
            default => null,
        };
    }

    private static function label(string $field): string
    {
        return match ($field) {
            'name' => 'nombre',
            'city' => 'ciudad',
            'birthday' => 'cumpleaños',
            'company' => 'empresa',
            default => $field,
        };
    }

    public static function system(): string
    {
        return 'Lees lo que un cliente le escribió a un negocio por WhatsApp (algunas líneas son notas de voz transcritas) y sacas solo los datos suyos que dijo con claridad, '
            .'de esta lista: nombre (su nombre y apellido, no el de otra persona), ciudad (donde vive o desde donde escribe), cumpleaños (fecha de nacimiento con día, mes y año, en formato AAAA-MM-DD) y empresa (donde trabaja o su negocio). '
            .'Para cada dato copia en «frase» las palabras exactas del cliente que lo dicen, sin cambiarlas, y en «valor» el dato tal como lo escribió (el cumpleaños, en AAAA-MM-DD). '
            .'Nunca saques números de cédula, NIT, documentos, teléfonos, correos ni direcciones. Si no estás seguro o el dato es de otra persona, no lo incluyas. Si no hay datos, devuelve la lista vacía.';
    }

    /**
     * @param  list<string>  $ask
     * @return array<string, mixed>
     */
    private static function schema(array $ask): array
    {
        return ['type' => 'object', 'properties' => ['datos' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'campo' => ['type' => 'string', 'enum' => array_map(fn (string $f) => self::label($f), $ask)],
            'valor' => ['type' => 'string'],
            'frase' => ['type' => 'string'],
        ], 'required' => ['campo', 'valor', 'frase'], 'additionalProperties' => false]]], 'required' => ['datos'], 'additionalProperties' => false];
    }
}
