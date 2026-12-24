<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Facts;

use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Consent\Policy\LegalWindow;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Home\Support\Moment;
use App\Domain\Intelligence\Insights\Money;
use App\Support\Phone\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Lo que alguien aprueba, en palabras (0.94.0): a quién, cuándo, cuánto cuesta, el cupón y desde dónde sale; y qué cambió desde la última vez.
 * Las usan la página del enlace, el panel, los correos y la prueba de lo aprobado, para que todos digan lo mismo.
 */
final class SeenWords
{
    /** Las ciudades de cada zona horaria que no se escriben igual en español. */
    private const CITIES = ['Bogota' => 'Bogotá', 'Mexico City' => 'Ciudad de México', 'Panama' => 'Panamá', 'Cancun' => 'Cancún', 'Merida' => 'Mérida', 'Mazatlan' => 'Mazatlán',
        'Ciudad Juarez' => 'Ciudad Juárez', 'New York' => 'Nueva York', 'Los Angeles' => 'Los Ángeles', 'Sao Paulo' => 'São Paulo', 'Asuncion' => 'Asunción', 'Santo Domingo' => 'Santo Domingo'];

    /** En diciembre, «jueves 7 de enero» se entiende sin el año; medio año después ya no. */
    private const YEAR_AFTER_DAYS = 150;

    /**
     * @param  array<string, mixed>  $seen  `SeenCopy`
     * @param  CarbonImmutable|null  $now  si todavía se puede aprobar: con «apenas la apruebes», cuándo saldría de verdad
     * @return list<array{key: string, label: string, value: string, notes: list<string>}>
     */
    public static function facts(array $seen, ?CarbonImmutable $now = null): array
    {
        $facts = [self::people($seen), self::when($seen, $now), self::cost($seen)];
        if (is_array($seen['coupon'] ?? null)) {
            $facts[] = self::coupon($seen);
        }
        if (is_array($seen['sender'] ?? null) && ($from = self::sender($seen)) !== '') {
            $facts[] = self::fact('sender', __('Sale desde'), $from);
        }
        if (is_array($seen['test'] ?? null)) {
            $facts[] = self::fact('versions', __('Dos versiones'), self::versions($seen));
        }

        return $facts;
    }

    /**
     * Una línea para reconocerla: «WhatsApp · unas 1.240 personas · sábado 2 de enero a las 10:00 a. m.».
     *
     * @param  array<string, mixed>  $seen
     */
    public static function line(array $seen): string
    {
        return implode(' · ', array_filter([self::channel((string) $seen['channel']), Str::lcfirst(self::count($seen)), self::leaves($seen)]));
    }

    /**
     * Con qué se reconoce entre varias: «WhatsApp · jueves 7 de enero».
     *
     * @param  array<string, mixed>  $seen
     */
    public static function name(array $seen): string
    {
        $when = (array) $seen['when'];

        return self::channel((string) $seen['channel']).' · '.($when['mode'] === 'now' ? __('sin fecha') : self::day((string) ($when['leaves_at'] ?? $when['at']), (string) $when['timezone']));
    }

    public static function channel(string $channel): string
    {
        return match ($channel) {
            'whatsapp' => 'WhatsApp',
            'email' => __('Correo'),
            default => 'SMS',
        };
    }

    /**
     * Cómo se llama cada mensaje cuando hay varios: «Versión A», «Sin cupón»; null si es el único.
     *
     * @param  array<string, mixed>  $seen
     */
    public static function version(array $seen, string $key): ?string
    {
        $keys = array_column((array) $seen['versions'], 'key');
        $plain = in_array(CampaignFacts::PLAIN, $keys, true);

        return match (true) {
            count($keys) < 2 => null,
            $key === CampaignFacts::PLAIN => (string) __('Sin cupón'),
            $plain && count($keys) === 2 => (string) __('Con cupón'),
            $plain => (string) __('Versión :key, con cupón', ['key' => $key]),
            default => (string) __('Versión :key', ['key' => $key]),
        };
    }

    /**
     * Los mensajes que se ven, cada uno con su nombre.
     *
     * @param  array<string, mixed>  $seen
     * @return list<array{key: string, weight: int, message: array<string, mixed>|null, name: string|null}>
     */
    public static function messages(array $seen): array
    {
        return array_values(array_map(fn (array $v): array => ['key' => $v['key'], 'weight' => $v['weight'], 'message' => $v['message'], 'name' => self::version($seen, (string) $v['key'])], (array) $seen['versions']));
    }

    /**
     * Qué cambió entre lo que vio antes y lo que ve ahora.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<array{label: string, before: string|null, after: string|null}>
     */
    public static function changes(array $before, array $after): array
    {
        $changed = array_keys(array_diff_assoc((array) $after['parts'], (array) $before['parts']));
        $out = [];
        foreach ([CampaignFacts::SUBJECT, CampaignFacts::MESSAGE, CampaignFacts::VERSIONS, CampaignFacts::AUDIENCE, CampaignFacts::WHEN, CampaignFacts::COUPON, CampaignFacts::SENDER] as $part) {
            if (in_array($part, $changed, true)) {
                $out = [...$out, ...($part === CampaignFacts::MESSAGE ? self::messageChanges($before, $after) : [self::change($part, $before, $after)])];
            }
        }
        if (! in_array(CampaignFacts::AUDIENCE, $changed, true) && Growth::of(['people' => $before['people'] ?? null, 'cost' => null], ['people' => $after['people'] ?? null, 'cost' => null]) !== null) {
            $out[] = ['label' => __('Cuántas personas'), 'before' => self::count($before), 'after' => self::count($after)];
        }

        return $out;
    }

    /**
     * Las partes que cambiaron, dichas de corrido: «el mensaje y cuándo sale».
     *
     * @param  array<mixed>  $parts
     */
    public static function parts(array $parts): string
    {
        $words = array_values(array_map(fn (mixed $part): string => self::part((string) $part), $parts));
        $last = array_pop($words);

        return $words === [] ? (string) $last : implode(', ', $words).' '.__('y').' '.$last;
    }

    private static function part(string $part): string
    {
        return match ($part) {
            CampaignFacts::MESSAGE => __('el mensaje'),
            CampaignFacts::SUBJECT => __('el asunto'),
            CampaignFacts::VERSIONS => __('la prueba con dos versiones'),
            CampaignFacts::SENDER => __('desde dónde sale'),
            CampaignFacts::AUDIENCE => __('a quién va'),
            CampaignFacts::WHEN => __('cuándo sale'),
            default => __('el cupón'),
        };
    }

    /**
     * «Unas 1.240 personas»: un grupo cambia un poco cada día.
     *
     * @param  array<string, mixed>  $seen
     */
    public static function count(array $seen): string
    {
        $people = $seen['people'] ?? null;

        return $people === null ? '' : ($people === 1 ? __('1 persona') : __('Unas :count personas', ['count' => Money::number((int) $people)]));
    }

    /**
     * «Unos $248.000»
     *
     * @param  array<string, mixed>  $seen
     */
    public static function price(array $seen): string
    {
        $cost = $seen['cost'] ?? null;
        if (! is_array($cost)) {
            return '';
        }
        $say = fn (float|int $value): string => ($cost['currency'] === 'USD' ? 'US' : '').Money::format($value, (string) $cost['currency']);
        $amount = (float) $cost['amount'];

        return match (true) {
            (bool) $cost['unpriced'] => __('Según el plan de tu proveedor de correo'),
            (bool) $cost['missing'] && $amount <= 0 => __('No se pudo calcular'),
            $amount > 0 && $say($amount) === $say(0) => __('Menos de :amount', ['amount' => $say(0.01) !== $say(0) ? $say(0.01) : $say(1)]),
            default => __('Unos :amount', ['amount' => $say($amount)]),
        };
    }

    /**
     * Cuándo sale de verdad: «Sábado 2 de enero a las 10:00 a. m.».
     *
     * @param  array<string, mixed>  $seen
     */
    public static function date(array $seen): string
    {
        $when = (array) $seen['when'];
        if ($when['mode'] === 'now') {
            return __('Apenas se apruebe');
        }

        return Str::ucfirst($when['mode'] === 'best_time' ? self::day((string) $when['at'], (string) $when['timezone']) : self::moment((string) ($when['leaves_at'] ?? $when['at']), (string) $when['timezone']));
    }

    /**
     * El día que sale, dentro de una frase: «sábado 2 de enero a las 10:00 a. m.».
     *
     * @param  array<string, mixed>  $seen
     */
    public static function leaves(array $seen): string
    {
        return Str::lcfirst(self::date($seen));
    }

    /** «sábado 2 de enero a las 10:00 a. m.», con el año si no se entiende cuál es. */
    public static function moment(string|CarbonImmutable $at, string $timezone): string
    {
        $at = (is_string($at) ? CarbonImmutable::parse($at) : $at)->setTimezone($timezone);

        return __(':day a las :time', ['day' => self::day($at, $timezone), 'time' => Moment::time($at)]);
    }

    private static function day(string|CarbonImmutable $at, string $timezone): string
    {
        $at = (is_string($at) ? CarbonImmutable::parse($at) : $at)->setTimezone($timezone);
        $far = abs($at->diffInDays(CarbonImmutable::now($timezone))) > self::YEAR_AFTER_DAYS;

        return Moment::day($at).($far ? ' '.__('de :year', ['year' => $at->year]) : '');
    }

    /** «hora de Bogotá» */
    public static function zone(string $timezone): string
    {
        $city = str_replace('_', ' ', (string) preg_replace('#^.*/#', '', $timezone));

        return __('hora de :city', ['city' => self::CITIES[$city] ?? $city]);
    }

    /** Una frase que termina en una hora no lleva dos puntos seguidos: «a las 10:00 a. m.». */
    public static function sentence(string $text): string
    {
        return (string) preg_replace('/m\.\.(?=\s|$)/u', 'm.', $text);
    }

    /**
     * @param  mixed  ...$notes  las que no van (null) se saltan
     * @return array{key: string, label: string, value: string, notes: list<string>}
     */
    private static function fact(string $key, string $label, string $value, mixed ...$notes): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value, 'notes' => array_values(array_map(self::sentence(...), array_filter($notes, fn (mixed $n): bool => is_string($n) && $n !== '')))];
    }

    /**
     * @param  array<string, mixed>  $seen
     * @return array{key: string, label: string, value: string, notes: list<string>}
     */
    private static function people(array $seen): array
    {
        $control = (int) ($seen['control'] ?? 0);

        return self::fact('people', __('A quién'), self::count($seen) ?: __('Todavía sin calcular'), ...[
            ...self::groups((array) $seen['audience']),
            $control > 0 ? trans_choice('Otra persona no la recibe, para comparar cuánto se vende sin el mensaje.|Otras :count no la reciben, para comparar cuánto se vende sin el mensaje.', $control, ['count' => Money::number($control)]) : null,
        ]);
    }

    /**
     * A quién va, con las palabras del negocio.
     *
     * @param  array<string, mixed>  $audience
     * @return list<string>
     */
    private static function groups(array $audience): array
    {
        $out = [];
        if ($audience['all'] ?? false) {
            $out[] = __('Todos los contactos a los que se les puede escribir.');
        }
        foreach ((array) ($audience['include'] ?? []) as $group) {
            $out[] = __('Grupo «:name»', ['name' => $group['name']]).($group['about'] !== null ? ': '.Str::lcfirst(rtrim((string) $group['about'], '.')).'.' : '.');
        }
        foreach ((array) ($audience['only'] ?? []) as $rule) {
            $out[] = __('Solo quienes :rule.', ['rule' => self::rule((array) $rule)]);
        }
        foreach ((array) ($audience['exclude'] ?? []) as $group) {
            $out[] = __('Menos quienes están en «:name».', ['name' => $group['name']]);
        }
        foreach ((array) ($audience['without'] ?? []) as $rule) {
            $out[] = __('Menos quienes :rule.', ['rule' => self::rule((array) $rule)]);
        }

        return $out;
    }

    /** @param array<string, mixed> $rule */
    private static function rule(array $rule): string
    {
        $days = (int) ($rule['days'] ?? 0);
        $by = isset($rule['channel']) ? ' '.self::by((string) $rule['channel']) : '';

        return match ($rule['type'] ?? '') {
            'purchased_within_days' => trans_choice('compraron en el último día|compraron en los últimos :count días', $days, ['count' => $days]),
            'messaged_within_days' => trans_choice('recibieron un mensaje:by en el último día|recibieron un mensaje:by en los últimos :count días', $days, ['count' => $days, 'by' => $by]),
            'has_consent' => __('aceptaron recibir promociones:by', ['by' => $by]),
            default => __('nunca han comprado'),
        };
    }

    /** «por WhatsApp» */
    public static function by(string $channel): string
    {
        return match ($channel) {
            'whatsapp' => __('por WhatsApp'),
            'email' => __('por correo'),
            default => __('por SMS'),
        };
    }

    /**
     * @param  array<string, mixed>  $seen
     * @return array{key: string, label: string, value: string, notes: list<string>}
     */
    private static function when(array $seen, ?CarbonImmutable $now): array
    {
        $when = (array) $seen['when'];
        $zone = (string) $when['timezone'];
        $spread = [
            is_array($when['pace'] ?? null) ? self::pace($when['pace']) : null,
            $when['daily_cap'] !== null ? __('Sale repartida: a :count personas por día como máximo.', ['count' => Money::number((int) $when['daily_cap'])]) : null,
            ($when['ends_at'] ?? null) !== null ? __('Termina más o menos el :moment.', ['moment' => self::moment((string) $when['ends_at'], $zone)]) : null,
            $when['days'] !== null ? trans_choice('Termina de salir en un día.|Termina de salir en unos :count días.', (int) $when['days'], ['count' => $when['days']]) : null,
            $when['until'] !== null ? __('No le llega a nadie después del :moment.', ['moment' => self::moment((string) $when['until'], $zone)]) : null,
        ];
        if ($when['mode'] === 'now') {
            $wait = $now === null ? null : LegalWindow::closedReason((string) $when['country'], $now, $zone);

            return self::fact('when', __('Cuándo'), $now === null ? __('Apenas se aprobó') : __('Apenas la apruebes'), ...[
                $wait === null || $now === null ? null : __('Ahora no se pueden mandar promociones: si la apruebas ya, sale el :moment (:zone).', ['moment' => self::moment(LegalWindow::nextOpen((string) $when['country'], $now, $zone), $zone), 'zone' => self::zone($zone)]),
                ...$spread]);
        }
        $times = $when['first_at'] !== null && $when['last_at'] !== null && $when['first_at'] !== $when['last_at']
            ? __('La primera sale el :first y la última, el :last (:zone).', ['first' => self::moment((string) $when['first_at'], $zone), 'last' => self::moment((string) $when['last_at'], $zone), 'zone' => self::zone($zone)]) : null;

        return self::fact('when', __('Cuándo'), self::date($seen).($when['mode'] === 'best_time' ? '' : ' ('.self::zone($zone).')'), ...[
            $when['why'] !== null && $when['mode'] === 'scheduled' ? __('Se pidió para el :moment, pero :why.', ['moment' => self::moment((string) $when['at'], $zone), 'why' => self::why((string) $when['why'], $when['holiday'])]) : null,
            match ($when['mode']) {
                'contact_timezone' => __('A esa hora en el lugar donde vive cada persona.'),
                'best_time' => __('A la hora en que cada persona suele responder.'),
                default => null,
            },
            $times, ...$spread]);
    }

    /**
     * «Sale por tandas: 50 personas cada 10 minutos, en el horario de atención del equipo.»
     *
     * @param  array<string, mixed>  $pace  `CampaignFacts::pace`
     */
    private static function pace(array $pace): string
    {
        $every = (int) $pace['every'];
        $hours = $pace['hours'];
        $time = fn (mixed $at): string => Moment::time(CarbonImmutable::parse((string) $at));

        return __('Sale por tandas: :size personas :every:hours.', [
            'size' => Money::number((int) $pace['size']),
            'every' => match (true) {
                $every >= 1440 => __('cada día'),
                $every >= 60 => trans_choice('cada hora|cada :count horas', intdiv($every, 60), ['count' => intdiv($every, 60)]),
                default => __('cada :count minutos', ['count' => $every]),
            },
            'hours' => match (true) {
                is_array($hours) => ', '.__('entre las :from y las :to', ['from' => $time($hours['from'] ?? '8:00'), 'to' => $time($hours['to'] ?? '18:00')]),
                $hours === 'team' => ', '.__('en el horario de atención del equipo'),
                default => '',
            },
        ]);
    }

    private static function why(string $reason, ?string $holiday): string
    {
        return match ($reason) {
            PolicyDecision::SUNDAY => __('los domingos la ley no deja mandar promociones'),
            PolicyDecision::HOLIDAY => $holiday !== null ? __('ese día es festivo (:holiday) y la ley no deja mandar promociones', ['holiday' => $holiday]) : __('ese día es festivo y la ley no deja mandar promociones'),
            default => __('a esa hora la ley no deja mandar promociones'),
        };
    }

    /**
     * @param  array<string, mixed>  $seen
     * @return array{key: string, label: string, value: string, notes: list<string>}
     */
    private static function cost(array $seen): array
    {
        $cost = (array) ($seen['cost'] ?? []);

        return self::fact('cost', __('Cuánto cuesta'), self::price($seen) ?: __('Todavía sin calcular'), ...[
            ($cost['unpriced'] ?? true) ? null : __('Es un estimado: depende de cuántas personas la reciban.'),
            ($cost['missing'] ?? false) ? __('Falta la tarifa de algún país, así que puede ser más.') : null,
            ($cost['unpriced'] ?? true) ? null : (string) $cost['note'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $seen
     * @return array{key: string, label: string, value: string, notes: list<string>}
     */
    private static function coupon(array $seen): array
    {
        $rules = (array) $seen['coupon'];
        $days = (int) ($rules['expires_in_days'] ?? CampaignCoupon::DEFAULT_DAYS);

        return self::fact('coupon', __('Cupón'), Str::ucfirst(self::discount($seen)), ...[
            trans_choice('Cada persona recibe su propio código y lo puede usar durante un día.|Cada persona recibe su propio código y lo puede usar durante :count días.', $days, ['count' => $days]),
            ($rules['minimum_amount'] ?? null) !== null ? __('En compras desde :amount.', ['amount' => Money::format((string) $rules['minimum_amount'], (string) $seen['currency'])]) : null,
            isset($rules['need']) ? __('Quienes suelen comprar sin descuento reciben el mensaje sin cupón.') : null,
        ]);
    }

    /** @param array<string, mixed> $seen */
    private static function discount(array $seen): string
    {
        $rules = $seen['coupon'] ?? null;
        if (! is_array($rules)) {
            return __('sin cupón');
        }
        $value = CampaignCoupon::discount((string) ($rules['kind'] ?? 'percent'), (string) ($rules['amount'] ?? '0'), (string) $seen['currency']);

        return ($rules['kind'] ?? '') === 'free_shipping' ? $value : __(':amount de descuento', ['amount' => $value]);
    }

    /** @param array<string, mixed> $seen */
    private static function sender(array $seen): string
    {
        $sender = (array) $seen['sender'];
        $address = (string) ($sender['address'] ?? '');

        return match (true) {
            $seen['channel'] === 'email' && $address !== '' => __(':name, con el correo :address', ['name' => $sender['from'] ?? $sender['name'], 'address' => $address]),
            str_starts_with($address, '+') => self::channel((string) $seen['channel']).' '.Phone::display($address),
            default => self::called($seen, $address !== '' ? $address : (string) $sender['name']),
        };
    }

    /**
     * «WhatsApp · Ventas»; nada si la cuenta se llama igual que el canal.
     *
     * @param  array<string, mixed>  $seen
     */
    private static function called(array $seen, string $name): string
    {
        $channel = self::channel((string) $seen['channel']);

        return $name === '' || mb_strtolower($name) === mb_strtolower($channel) ? '' : $channel.' · '.$name;
    }

    /** @param array<string, mixed> $seen */
    private static function versions(array $seen): string
    {
        $test = $seen['test'] ?? null;
        if (! is_array($test)) {
            return __('una sola versión');
        }

        return $test['sample_pct'] >= 100 ? __('Cada persona recibe una de las dos.') : __('Primero le llegan al :pct % de las personas. La que tenga :metric después de :hours horas le llega al resto.', [
            'pct' => $test['sample_pct'], 'metric' => $test['metric'] === 'revenue' ? __('más ventas') : __('más clics'), 'hours' => $test['wait_hours']]);
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{label: string, before: string|null, after: string|null}
     */
    private static function change(string $part, array $before, array $after): array
    {
        [$label, $say] = match ($part) {
            CampaignFacts::SUBJECT => [__('El asunto'), fn (array $s): string => implode(' / ', array_map(fn (array $v): string => (string) ($v['message']['subject'] ?? ''), (array) $s['versions']))],
            CampaignFacts::VERSIONS => [__('Las versiones'), self::versions(...)],
            CampaignFacts::AUDIENCE => [__('A quién va'), fn (array $s): string => trim(self::count($s).'. '.implode(' ', self::groups((array) $s['audience'])))],
            CampaignFacts::WHEN => [__('Cuándo sale'), fn (array $s): string => self::spoken(self::when($s, null))],
            CampaignFacts::COUPON => [__('El cupón'), fn (array $s): string => is_array($s['coupon'] ?? null) ? self::spoken(self::coupon($s)) : __('Sin cupón')],
            default => [__('Desde dónde sale'), fn (array $s): string => is_array($s['sender'] ?? null) ? self::sender($s) : __('Sin conectar')],
        };
        [$was, $is] = [$say($before), $say($after)];
        if ($was === $is) {
            // Las palabras no alcanzan a decirlo (las condiciones de un grupo con el mismo nombre): al menos, dónde fue.
            return ['label' => $label, 'before' => null, 'after' => $part === CampaignFacts::AUDIENCE ? __('Cambiaron las condiciones de un grupo.') : $is];
        }

        return ['label' => $label, 'before' => $was, 'after' => $is];
    }

    /** @param array{value: string, notes: list<string>, ...} $fact */
    private static function spoken(array $fact): string
    {
        return self::sentence(trim($fact['value'].'. '.implode(' ', $fact['notes'])));
    }

    /**
     * El mensaje, pedazo por pedazo: así se ve qué tocar con la vista en vez de volver a leerlo todo.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<array{label: string, before: string|null, after: string|null}>
     */
    private static function messageChanges(array $before, array $after): array
    {
        $was = array_column((array) $before['versions'], 'message', 'key');
        $out = [];
        foreach ((array) $after['versions'] as $version) {
            $new = (array) ($version['message'] ?? []);
            $old = (array) ($was[$version['key']] ?? []);
            $name = self::version($after, (string) $version['key']);
            $of = $name === null ? '' : ' ('.Str::lcfirst($name).')';
            if ($old === []) {
                $out[] = ['label' => __('Un mensaje nuevo').$of, 'before' => null, 'after' => null];

                continue;
            }
            foreach (self::pieces() as [$label, $say]) {
                [$a, $b] = [$say($old), $say($new)];
                if ($a !== $b) {
                    $out[] = ['label' => $label.$of, 'before' => $a !== '' ? $a : __('Sin nada'), 'after' => $b !== '' ? $b : __('Sin nada')];
                }
            }
            if (($old['html'] ?? null) !== ($new['html'] ?? null)) {
                $out[] = ['label' => __('El contenido del correo').$of, 'before' => null, 'after' => null];
            }
        }

        return $out !== [] ? $out : [['label' => __('El mensaje'), 'before' => null, 'after' => null]];
    }

    /** @return list<array{0: string, 1: callable(array<string, mixed>): string}> */
    private static function pieces(): array
    {
        $header = fn (array $m): string => is_array($m['header'] ?? null) ? trim(match ($m['header']['type']) {
            'text' => '',
            'image' => __('Imagen'),
            'video' => __('Video'),
            default => __('Archivo'),
        }.' '.$m['header']['value']) : '';

        return [
            [__('El texto'), fn (array $m): string => ($m['kind'] ?? '') === 'email' ? '' : (string) ($m['text'] ?? '')],
            [__('El encabezado'), $header],
            [__('El pie'), fn (array $m): string => (string) ($m['footer'] ?? '')],
            [__('Los botones'), fn (array $m): string => implode(' · ', array_map(fn (array $b): string => trim($b['text'].(($b['to'] ?? null) !== null && $b['to'] !== '' ? ' ('.$b['to'].')' : '')), (array) ($m['buttons'] ?? [])))],
            [__('El texto junto al asunto'), fn (array $m): string => (string) ($m['preheader'] ?? '')],
        ];
    }
}
