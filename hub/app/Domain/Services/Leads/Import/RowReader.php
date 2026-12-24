<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Contacts\Support\ImportCountry;
use App\Support\Phone\Phone;
use App\Support\Pii\BlindIndex;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

/**
 * Entiende una fila del archivo de otro programa (0.92.0): qué valor es, en qué moneda, qué fecha, qué teléfono y quién es la persona.
 * No guarda ni busca nada: con lo mismo se revisa «cómo queda» y se trae.
 */
final class RowReader
{
    private const TAGS = 20;

    /** @var array<string, string|null> un país escrito igual en miles de filas se busca una sola vez */
    private array $countries = [];

    /**
     * @param  list<string>  $headers
     * @param  string  $order  si primero va el día o el mes
     * @param  string  $written  la moneda de los valores que no la dicen
     * @param  string  $country  de dónde son los teléfonos sin indicativo
     * @param  string|null  $decimal  con qué signo separa los decimales la columna del valor
     */
    public function __construct(
        private readonly Mapping $mapping,
        private readonly array $headers,
        private readonly string $order,
        private readonly string $timezone,
        private readonly string $written,
        private readonly string $country,
        private readonly ?string $decimal,
    ) {}

    /** @param  array<int, string>  $cells */
    public function deal(int $line, array $cells): DealRow
    {
        $problems = [];
        $row = new DealRow($line, $this->person($cells, $problems));
        $m = $this->mapping;
        $row->id = self::text($m->one($cells, 'deal_id'), 120);
        $row->title = self::text($m->one($cells, 'title'), 160);
        $row->pipeline = self::text($m->one($cells, 'pipeline'), 120) ?? '';
        $row->stage = self::text($m->one($cells, 'stage'), 120) ?? '';
        $row->status = self::text($m->one($cells, 'status'), 120) ?? '';
        $row->owner = self::text($m->one($cells, 'owner'), 120) ?? '';
        $row->service = self::text($m->one($cells, 'service'), 160);
        $row->source = self::text($m->one($cells, 'source'), 120) ?? '';
        $row->reason = self::text($m->one($cells, 'lost_reason'), 300) ?? '';
        $row->next = self::text($m->one($cells, 'next_step'), 160);
        $row->notes = $m->all($cells, 'notes');
        foreach ($m->columns(Fields::NOTE) as $i) {
            if (isset($cells[$i])) {
                $row->extra[] = [$this->headers[$i], $cells[$i]];
            }
        }
        foreach (['created' => __('la fecha de creación'), 'updated' => __('la última modificación'), 'closed' => __('la fecha de cierre'), 'won_at' => __('la fecha en que se ganó'),
            'lost_at' => __('la fecha en que se perdió'), 'next_step_at' => __('la fecha del próximo paso')] as $field => $label) {
            $raw = $m->one($cells, $field);
            if ($raw === '' || preg_match('/[1-9]/', $raw) !== 1) {
                continue; // «0000-00-00», «-» y «N/A» son un vacío
            }
            $moment = Moments::parse($raw, $this->order, $this->timezone);
            if ($moment === null) {
                $problems[] = (string) __('No entendimos :field.', ['field' => $label]);

                continue;
            }
            $at = $moment['at'];
            if ($field === 'next_step_at') {
                // Solo el día: a las 9 de la mañana del negocio, como cualquier próximo paso.
                $row->nextAt = $moment['time'] ? $at : $at->setTimezone($this->timezone)->setTime(9, 0)->utc();

                continue;
            }
            match ($field) {
                'created' => $row->created = $at, 'updated' => $row->updated = $at, 'closed' => $row->closed = $at, 'won_at' => $row->won = $at, default => $row->lost = $at,
            };
        }
        $this->value($row, $cells, $problems);
        $row->problems = $problems;

        return $row;
    }

    /**
     * La persona de una fila, del archivo de los negocios o del de los contactos.
     *
     * @param  array<int, string>  $cells
     * @param  list<string>  $problems
     * @param  bool  $brief  solo con qué se reconoce (su ID, su correo y su nombre), sin entender lo demás
     */
    public function person(array $cells, array &$problems = [], bool $brief = false): Person
    {
        $m = $this->mapping;
        $person = new Person;
        // Un negocio puede traer varias personas en la misma celda: la primera es la suya y las demás van a la nota.
        $person->ids = array_slice(array_values(array_filter(array_map(trim(...), preg_split('/[;,|\s]+/', $m->one($cells, 'contact_id')) ?: []), fn (string $id) => $id !== '')), 0, 20);
        $names = array_values(array_filter(array_map(trim(...), preg_split('/[;|\n]+/', $m->one($cells, 'contact_name')) ?: []), fn (string $name) => $name !== ''));
        $emails = $m->all($cells, 'email');
        $name = $names[0] ?? '';
        if (preg_match('/[^\s@()<>\[\]]+@[^\s@()<>\[\]]+\.[a-z]{2,}/i', $name, $found) === 1) {
            // «Ana Ruiz (ana@ejemplo.co)».
            $emails[] = $found[0];
            $name = trim((string) preg_replace('/[(<\[]?\s*'.preg_quote($found[0], '/').'\s*[)>\]]?/i', '', $name));
        }
        $person->others = array_map(fn (string $other) => mb_substr($other, 0, 120), array_slice($names, 1, 10));
        [$person->first, $person->last] = self::name($name, $m->one($cells, 'first_name'), $m->one($cells, 'last_name'));
        foreach ($emails as $cell) {
            foreach (preg_split('/[\s;,|\/]+/', $cell) ?: [] as $email) {
                $email = trim($email, '<>()"\'.');
                if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                    $person->emails[] = BlindIndex::normalizeEmail($email);
                }
            }
        }
        $person->emails = array_values(array_unique($person->emails));
        if ($person->emails === [] && $m->all($cells, 'email') !== []) {
            $problems[] = (string) __('El correo no es válido.');
        }
        if ($brief) {
            return $person;
        }
        $country = $m->one($cells, 'country');
        $person->country = $country === '' ? null : ($this->countries[$country] ??= ImportCountry::code($country));
        if ($country !== '' && $person->country === null) {
            $problems[] = (string) __('No reconocimos el país.');
        }
        $this->phones($person, $m->all($cells, 'phone'), $problems);
        $person->company = self::text($m->one($cells, 'company'), 120);
        $person->city = self::text($m->one($cells, 'city'), 120);
        foreach ($m->all($cells, 'tags') as $cell) {
            foreach (preg_split('/[;,|\n]+/', $cell) ?: [] as $tag) {
                $tag = self::text($tag, 60);
                if ($tag !== null && count($person->tags) < self::TAGS && ! in_array($tag, $person->tags, true)) {
                    $person->tags[] = $tag;
                }
            }
        }
        if ($person->first === null && $person->company !== null) {
            [$person->first, $person->isCompany] = [$person->company, true]; // entre empresas, a veces solo dice la empresa
        }

        return $person;
    }

    /**
     * Los teléfonos de una o varias celdas («300 123 4567 / 606 880 1234», «+573001234567 +573109876543»), primero el celular: es por
     * donde se le puede escribir.
     *
     * @param  list<string>  $cells
     * @param  list<string>  $problems
     */
    private function phones(Person $person, array $cells, array &$problems): void
    {
        $region = $person->country ?? $this->country;
        $mobile = [];
        $fixed = [];
        foreach ($cells as $cell) {
            foreach (preg_split('~[/;,|\n]+|\s+(?:y|o|e|ó|or|and)\s+|(?<=\d)\s+(?=\+\d)~u', $cell) ?: [] as $raw) {
                $raw = trim((string) preg_replace('/\.0$/', '', trim($raw)));
                if ($raw === '' || preg_match('/\d/', $raw) !== 1) {
                    continue;
                }
                $phone = preg_match('/^\d(?:[.,]\d+)?e\+?\d+$/i', $raw) === 1 ? null : Phone::toE164($raw, $region);
                if ($phone === null) {
                    $person->oddPhones[] = mb_substr($raw, 0, 60);
                } elseif (self::isMobile($phone)) {
                    $mobile[] = $phone;
                } else {
                    $fixed[] = $phone;
                }
            }
        }
        $person->phones = array_values(array_unique([...$mobile, ...$fixed]));
        if ($person->phones === [] && $person->oddPhones !== []) {
            // Excel cambia un teléfono largo por «5,73E+11» y le borra los últimos números: no se puede recuperar.
            $problems[] = preg_match('/^\d(?:[.,]\d+)?e\+?\d+$/i', implode('', $cells)) === 1
                ? (string) __('Excel le borró números al teléfono (quedó como «5,73E+11»). Exporta otra vez el archivo y súbelo sin abrirlo.')
                : (string) __('El teléfono no es válido.');
        }
    }

    /** ¿Es un celular? Es por donde se le puede escribir. */
    public static function isMobile(string $e164): bool
    {
        $util = PhoneNumberUtil::getInstance();
        try {
            return in_array($util->getNumberType($util->parse($e164)), [PhoneNumberType::MOBILE, PhoneNumberType::FIXED_LINE_OR_MOBILE], true);
        } catch (NumberParseException) {
            return false;
        }
    }

    /**
     * Nombre y apellido. «Ruiz, Ana» es Ana Ruiz; «Sin nombre», «N/A» o un número no son un nombre.
     *
     * @return array{string|null, string|null}
     */
    private static function name(string $full, string $first, string $last): array
    {
        $real = function (string $name): string {
            $name = trim((string) preg_replace('/\s+/u', ' ', $name));

            return preg_match('/\p{L}{2,}|^\p{L}$/u', $name) !== 1 || preg_match('/^(sin nombre|sin contacto|n ?a|na|none|null|unknown|desconocido|no name|contacto|lead|cliente)( ?#?\d+)?$/', Words::key($name)) === 1 ? '' : $name;
        };
        [$full, $first, $last] = [$real($full), $real($first), $real($last)];
        if ($first === '') {
            if ($full === '' && $last === '') {
                return [null, null];
            }
            if ($last !== '' && $full === '') {
                return [mb_substr($last, 0, 120), null];
            }
            if (substr_count($full, ',') === 1 && preg_match('/^\p{L}[\p{L}\s.\'-]+, \p{L}[\p{L}\s.\'-]+$/u', $full) === 1) {
                [$surname, $given] = array_map(trim(...), explode(',', $full));
                $full = $given.' '.$surname;
            }
            // «Ana Ruiz» escrito entero: la primera palabra es el nombre, como en el resto de la app.
            [$first, $rest] = [...preg_split('/\s+/u', $full, 2) ?: [$full], ''];
            $last = $last !== '' ? $last : $rest;
        }

        return [mb_substr($first, 0, 120), $last !== '' ? mb_substr($last, 0, 120) : null];
    }

    /**
     * El valor, en la moneda en que venga. Lo que no es un precio no se guarda, y se dice.
     *
     * @param  array<int, string>  $cells
     * @param  list<string>  $problems
     */
    private function value(DealRow $row, array $cells, array &$problems): void
    {
        $raw = $this->mapping->one($cells, 'value');
        if ($raw === '' || preg_match('/\d/', $raw) !== 1) {
            return;
        }
        $amount = Amounts::parse($raw, $this->decimal);
        if ($amount === null) {
            $problems[] = (string) __('No entendimos el valor: entró sin él.');

            return;
        }
        if ((float) $amount === 0.0) {
            return; // cero es «sin valor»: así lo exporta quien no lo llenó
        }
        if ((float) $amount < 0) {
            $problems[] = (string) __('El valor es negativo: entró sin él.');

            return;
        }
        $said = $this->mapping->one($cells, 'currency');
        // La que venga junto al valor manda; «$» y «pesos» no dicen cuál es: es la que se eligió para el archivo.
        $currency = Currencies::beside($raw) ?? (Currencies::says($said) ? Currencies::code($said) : $this->written);
        if ($currency === null) {
            $problems[] = (string) __('No reconocimos la moneda: el valor quedó en :currency.', ['currency' => $this->written]);
        }
        $row->value = $amount;
        $row->currency = $currency ?? $this->written;
    }

    private static function text(string $value, int $max): ?string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
