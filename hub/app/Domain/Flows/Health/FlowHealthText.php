<?php

declare(strict_types=1);

namespace App\Domain\Flows\Health;

use App\Domain\Flows\Graph\Durations;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Says\FlowPhrases;
use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\Flows\Watches\WatchRule;
use App\Support\Money\NumberStyle;
use Carbon\CarbonImmutable;

/**
 * El estado de una automatización en palabras (0.89.0): qué pasa, qué revisar y el botón que lleva al lugar exacto donde se arregla. Solo
 * dice lo que encontró la revisión (`flow_health.facts`): ni una cifra ni una causa que no haya salido de los datos.
 *
 * @phpstan-type Words array{message: string, hint: string|null, action: array{label: string, path: string}|null}
 */
final class FlowHealthText
{
    /** @param  array<string, mixed>  $facts */
    private function __construct(
        private readonly Flow $flow,
        private readonly array $facts,
        private readonly ?CarbonImmutable $since,
        private readonly string $timezone,
        private readonly CarbonImmutable $now,
        private readonly bool $kept = false,
    ) {}

    /**
     * Por qué no está enviando, funciona a medias o espera algo que se puede arreglar.
     *
     * @param  array<string, mixed>  $facts
     * @param  bool  $kept  el texto queda guardado (un aviso): se lee otro día, así que dice la fecha y no «el viernes»
     * @return Words
     */
    public static function cause(Flow $flow, string $cause, array $facts, ?CarbonImmutable $since, string $timezone, ?CarbonImmutable $now = null, bool $kept = false): array
    {
        $words = new self($flow, $facts, $since, $timezone, $now ?? CarbonImmutable::now(), $kept);

        return match ($cause) {
            FlowSilence::SITE => $words->site(),
            FlowSilence::SEGMENT_GONE => self::words(__('El grupo con el que empieza ya no existe.'), null, __('Elegir otro grupo'), $words->trigger()),
            FlowSilence::QUIET => self::words(__('Desde :when no ha entrado nada al negocio: ni pedidos, ni formularios, ni mensajes.', ['when' => $words->when($words->at('quiet_since') ?? $since)]),
                __('Si cerraste unos días, es normal. Si no, abre tu web y haz una prueba.'), ...$words->web()),
            FlowSilence::NO_EVENTS => $words->noEvents(),
            FlowSilence::NO_CONTACT => self::words(trans_choice('{1} Llegó :things desde :when, pero no dice de quién es: no dejó correo ni WhatsApp.|[2,*] Llegaron :things desde :when, pero nadie dejó su correo ni su WhatsApp.',
                $words->number('count'), $words->values()), __('Pídelos antes, con un formulario en tu web.'), __('Crear un formulario'), 'en-el-sitio'),
            FlowSilence::LATE => self::words(trans_choice('{1} Llegó :things con más de tres días de atraso y no empezó nada: ya no venía al caso.|[2,*] Llegaron :things con más de tres días de atraso y no empezó nada: ya no venía al caso.',
                $words->number('count'), $words->values()), __('Tu web está mandando los datos tarde.'), ...$words->web()),
            FlowSilence::CONDITIONS => self::words($words->conditions(), null, __('Ver las condiciones'), $words->trigger()),
            FlowSilence::UNCHECKED => self::words(trans_choice('{1} Llegó :things desde :when. Una de tus condiciones usa una respuesta que no queda guardada: no sabemos si la cumple.|[2,*] Llegaron :things desde :when. Una de tus condiciones usa una respuesta que no queda guardada: no sabemos si la cumplen.',
                $words->number('count'), $words->values()), null, __('Ver las condiciones'), $words->trigger()),
            FlowSilence::REENTRY => self::words($words->reentry(), null, __('Cambiar cada cuánto entra'), $words->trigger()),
            FlowSilence::EXCLUSION => self::words($words->who(__('de personas que iban por «:flow», y esta no entra al mismo tiempo.', ['flow' => $words->fact('flow')])), null, __('Cambiarlo'), $words->trigger()),
            FlowSilence::UNKNOWN => self::words(trans_choice('{1} Llegó :things que cumple lo que pide, y nadie entró.|[2,*] Llegaron :things que cumplen lo que pide, y nadie entró.',
                $words->number('count'), $words->values()).' '.__('No encontramos la causa.'), null, __('Hacer una prueba'), self::path($flow).'?probar=1'),
            FlowDelivery::NOT_REACHED => $words->notReached(),
            FlowDelivery::FAILING => self::words(trim(__(':failed de :total mensajes no llegaron en los últimos 30 días.', ['failed' => $words->count('failed'), 'total' => $words->count('messages')]).' '.$words->fact('why')),
                null, __('Ver los resultados'), self::path($flow).'?resultados=1'),
            default => self::words('', null),
        };
    }

    /**
     * Todo va bien: cuánta gente ha entrado o qué espera.
     *
     * @param  array<string, mixed>  $facts
     * @param  int  $week  personas de los últimos 7 días
     * @param  int  $month  personas de los últimos 30
     * @return Words
     */
    public static function calm(Flow $flow, array $facts, int $week, int $month, string $timezone, ?CarbonImmutable $now = null): array
    {
        if ($week > 0) {
            return self::words(trans_choice('{1} Una persona en los últimos 7 días|[2,*] :n personas en los últimos 7 días', $week, ['n' => NumberStyle::format($week)]), null);
        }
        if ($month > 0) {
            return self::words(trans_choice('{1} Una persona en los últimos 30 días|[2,*] :n personas en los últimos 30 días', $month, ['n' => NumberStyle::format($month)]), null);
        }
        $words = new self($flow, $facts, null, $timezone, $now ?? CarbonImmutable::now());
        $last = $words->at('last');
        if ($last !== null && ($flow->trigger['type'] ?? null) !== 'date') {
            return self::words(__('La última persona entró :when.', ['when' => $words->when($last)]).match (true) {
                ($facts['season'] ?? false) === true => ' '.__('El año pasado también paró por estas fechas.'),
                ($facts['normal'] ?? false) === true => ' '.__('Quedó marcado que es normal.'),
                default => '',
            }, null);
        }

        return self::words($words->waiting(), null);
    }

    /** Qué espera la que todavía no ha empezado con nadie. */
    private function waiting(): string
    {
        $event = (string) $this->flow->triggerEvent();

        return match ($this->flow->trigger['type'] ?? null) {
            'date' => $this->nextDate(),
            'threshold' => __('Espera a que alguien llegue a ese valor.'),
            'manual' => __('Empieza cuando agregas a alguien.'),
            WatchRule::TYPE => $this->watched(),
            FlowPhrases::TYPE => __('Todavía nadie lo ha dicho: «:phrase».', ['phrase' => (string) ($this->flow->trigger['phrase'] ?? '')]),
            'webhook' => __('Espera a la primera persona que mande el otro sistema.'),
            'segment' => is_array($this->facts['segment'] ?? null)
                ? ($event === 'segment.exited' ? __('Espera a que alguien salga del grupo «:name».', ['name' => $this->facts['segment']['name']]) : __('Espera a que alguien nuevo entre al grupo «:name».', ['name' => $this->facts['segment']['name']]))
                : __('Todavía no ha entrado nadie.'),
            default => self::known($event) ? (self::noun($event)[0] === 'f' ? __('Espera la primera :one.', ['one' => self::noun($event)[1]]) : __('Espera el primer :one.', ['one' => self::noun($event)[1]])) : __('Todavía no ha entrado nadie.'),
        };
    }

    /** «Cuando algo no pasa» (0.93.0): que nadie haya entrado es buena noticia. */
    private function watched(): string
    {
        $moment = app(WatchedMoments::class)->get((string) ($this->flow->trigger['moment'] ?? ''));

        return $moment === null ? __('Todavía no ha entrado nadie.') : __('Espera a que :moment.', ['moment' => $moment->words(Durations::words($this->flow->trigger['for'] ?? null))]);
    }

    /** Las que empiezan en una fecha de cada persona (`NextDate`). */
    private function nextDate(): string
    {
        $attribute = $this->flow->trigger['attribute'] ?? null;
        $next = $this->fact('next');
        if (is_string($next)) {
            $day = CarbonImmutable::parse($next, $this->timezone);
            if ($day->gte($this->now->setTimezone($this->timezone)->startOfDay())) {
                $when = self::date($day, $this->timezone, $this->now);

                return $attribute === 'birthday' ? __('El próximo cumpleaños es :when.', ['when' => $when]) : __('La próxima fecha es :when.', ['when' => $when]);
            }
        }

        return array_key_exists('next', $this->facts) && $next === null ? match ($attribute) {
            'birthday' => __('Ningún cliente tiene guardado su cumpleaños: se guarda en su ficha o al importar tu lista.'),
            'points_expiring_at' => __('Nadie tiene puntos por vencer.'),
            'renewal_at' => __('Ningún cliente tiene una renovación por venir.'),
            'expected_next_order_at' => __('Todavía no hay una próxima compra calculada para nadie.'),
            'first_order_anniversary' => __('Todavía no hay compras que cumplan años.'),
            'second_purchase_due' => __('Nadie está por llegar al momento de su segunda compra.'),
            default => __('Todavía no ha entrado nadie.'),
        } : __('Espera a que llegue la fecha de alguien.');
    }

    /** @return Words */
    private function site(): array
    {
        $values = ['host' => $this->fact('host'), 'when' => $this->when($this->at('silent_since') ?? $this->since), 'address' => $this->fact('address')];
        $path = is_string($this->fact('site')) ? 'sitios/'.$this->fact('site') : 'sitios';

        return match ($this->fact('key')) {
            'none' => self::words(($this->facts['never'] ?? false) !== true ? __('Empieza con lo que pasa en tu web, y ya no hay ninguna conectada.') : __('Empieza con lo que pasa en tu web, y todavía no hay ninguna conectada.'),
                null, __('Conectar tu web'), $path),
            'disconnected' => self::words(__('Tu web :host está desconectada.', $values), null, __('Reconectar'), $path),
            'pending' => self::words(__('Tu web :host quedó a medio conectar.', $values), null, __('Terminar de conectarla'), $path),
            'never_received' => self::words(__('Tu web :host está conectada, pero no ha mandado datos.', $values), __('Revisa que el plugin Imagina Growth siga activo.'), __('Revisar tu web'), $path),
            'address_instead' => self::words(__('Los datos de :host llegan desde otra dirección: :address.', $values), __('Dinos si es la tuya.'), __('Revisar tu web'), $path),
            // Una web sin el plugin (0.95.0).
            'line_off' => self::words(__('Tu web :host está desconectada.', $values), null, __('Reconectar'), $path),
            'line_missing' => self::words(__('En tu web :host falta pegar el código.', $values), null, __('Ver los pasos'), $path),
            'line_gone' => self::words(__('Tu web :host ya no tiene el código.', $values), __('Sin él no llega nada de ahí.'), __('Ver los pasos'), $path),
            'line_blocked' => self::words(__('Tu web :host no deja cargar nuestro código.', $values), null, __('Ver qué permitir'), $path),
            'browser_missing', 'browser_late' => self::words(__('No llegan visitas de tu web :host desde :when.', $values), __('El código que las cuenta no está cargando.'), __('Revisar tu web'), $path),
            default => self::words(__('Tu web :host no manda datos desde :when.', $values), __('Revisa que la web abra y que el plugin Imagina Growth siga activo.'), __('Revisar tu web'), $path),
        };
    }

    /** @return Words */
    private function noEvents(): array
    {
        $when = $this->when($this->since);
        if (($this->facts['webhook'] ?? false) === true) {
            return self::words(__('El otro sistema no ha mandado a nadie desde :when.', ['when' => $when]), __('Revisa que siga enviando a la dirección de esta automatización.'), __('Ver la dirección'), $this->trigger());
        }
        $event = (string) $this->fact('event');
        $segment = $this->facts['segment'] ?? null;
        if (is_array($segment)) {
            return self::words($event === 'segment.exited' ? __('Nadie ha salido del grupo «:name» desde :when.', ['name' => $segment['name'], 'when' => $when]) : __('Nadie nuevo ha entrado al grupo «:name» desde :when.', ['name' => $segment['name'], 'when' => $when]),
                __('Revisa si sus condiciones siguen sirviendo.'), __('Ver el grupo'), 'segmentos/'.$segment['id']);
        }
        if ($this->number('anonymous') > 0) {
            return self::words(trans_choice('{1} Hay un carrito sin terminar desde :when, pero nadie dejó su correo ni su WhatsApp.|[2,*] Hay :count carritos sin terminar desde :when, pero nadie dejó su correo ni su WhatsApp.',
                $this->number('anonymous'), ['count' => $this->count('anonymous'), 'when' => $when]), __('Pídelos antes, con un formulario en tu tienda.'), __('Crear un formulario'), 'en-el-sitio');
        }

        return self::words(__('No ha llegado :none desde :when.', ['none' => self::none($event), 'when' => $when]), self::check($event), ...$this->place($event));
    }

    private function conditions(): string
    {
        [$gender, , $many] = self::noun((string) $this->fact('event'));
        if (($this->facts['more'] ?? false) === true) {
            return $gender === 'f' ? __('De las últimas :count :many, ninguna cumple tus condiciones.', ['count' => $this->count('count'), 'many' => $many])
                : __('De los últimos :count :many, ninguno cumple tus condiciones.', ['count' => $this->count('count'), 'many' => $many]);
        }

        return trans_choice('{1} Llegó :things desde :when y no cumple tus condiciones.|[2,*] Llegaron :things desde :when y :nobody cumple tus condiciones.',
            $this->number('count'), $this->values() + ['nobody' => $gender === 'f' ? __('ninguna') : __('ninguno')]);
    }

    private function reentry(): string
    {
        $people = $this->number('people');
        $values = ['people' => $this->count('people'), 'days' => $this->number('days')];

        return $this->who(match ($this->fact('mode')) {
            'once' => trans_choice('{1} de una persona que ya la recibió, y entra una sola vez por persona.|[2,*] de :people personas que ya la recibieron, y entra una sola vez por persona.', $people, $values),
            'every_days' => trans_choice('{1} de una persona que ya la recibió en los últimos :days días.|[2,*] de :people personas que ya la recibieron en los últimos :days días.', $people, $values),
            default => trans_choice('{1} de una persona que todavía va por la mitad.|[2,*] de :people personas que todavía van por la mitad.', $people, $values),
        });
    }

    /** «Llegaron 34 carritos abandonados de 20 personas que…», o «Las últimas 300 visitas a productos son de…» si llegaron más de las que se revisan. */
    private function who(string $whose): string
    {
        [$gender, , $many] = self::noun((string) $this->fact('event'));
        if (($this->facts['more'] ?? false) === true) {
            return ($gender === 'f' ? __('Las últimas :count :many son', ['count' => $this->count('count'), 'many' => $many]) : __('Los últimos :count :many son', ['count' => $this->count('count'), 'many' => $many])).' '.$whose;
        }

        return trans_choice('{1} Llegó :things|[2,*] Llegaron :things', $this->number('count'), $this->values()).' '.$whose;
    }

    /** @return Words */
    private function notReached(): array
    {
        $reason = (string) $this->fact('reason');
        $channels = array_map(fn ($c): string => match ($c) {
            'whatsapp' => 'WhatsApp', 'sms' => 'SMS', 'push' => __('avisos del navegador'), default => __('correo')
        }, (array) ($this->facts['channels'] ?? []));
        $by = $channels === [] ? 'WhatsApp' : implode(' '.__('ni').' ', $channels);
        $why = (string) match ($reason) {
            'permission' => __('no dieron permiso para :channels', ['channels' => $by]),
            'address' => __('no tienen :channels', ['channels' => $by]),
            'left' => __('se dieron de baja'),
            'limit' => __('ya habían recibido otro mensaje comercial esos días'),
            'coupon' => __('se quedaron sin cupón porque tu tienda no lo creó'),
            'text' => __('tenían un mensaje que no se puede enviar'),
            'channel' => __('debían recibirlo por un canal que no estaba enviando'),
            'window' => __('no tenían un chat abierto'),
            'push' => __('no tienen activos los avisos del navegador'),
            default => '',
        };
        $missed = $this->number('missed');
        $same = $this->number('reason_people');
        $message = __(':missed de :people personas no recibieron nada en los últimos 30 días', ['missed' => $this->count('missed'), 'people' => $this->count('people')])
            .match (true) {
                $why === '' || $same === 1 => '.',
                $same === $missed => ': '.$why.'.',
                $same === 0 => '. '.__('La mayoría de ellas :why.', ['why' => $why]),
                default => '. '.__(':count de ellas :why.', ['count' => $this->count('reason_people'), 'why' => $why]),
            };
        [$hint, $label, $path] = match ($reason) {
            'permission' => [(string) __('Pide el permiso en tus formularios y en el pago.'), __('Pedir permiso'), 'en-el-sitio'],
            'address' => [(string) __('Pídelo en tus formularios.'), __('Crear un formulario'), 'en-el-sitio'],
            'limit' => [null, __('Ver el límite'), 'consentimiento?seccion=envios'],
            'coupon' => [null, ...$this->web()],
            'channel' => [null, __('Ver tus conexiones'), 'conexiones'],
            default => [null, __('Ver a quiénes'), self::path($this->flow).'?personas=1'],
        };

        return self::words($message, $hint, $label, $path);
    }

    /** Qué revisar cuando no llega lo que la inicia. */
    private static function check(string $event): string
    {
        return match (true) {
            $event === 'cart.abandoned' => __('Agrega un producto en tu tienda, deja tu correo al pagar y no compres. Si en una hora no llega aquí, revisa la conexión de tu web.'),
            in_array($event, ['appointment.completed', 'appointment.no_show'], true) => __('Marca en tu agenda quién asistió: empieza con eso.'),
            default => match (TriggerKind::of($event)) {
                TriggerKind::ORDERS, TriggerKind::CART => __('Si has vendido estos días, tus pedidos no están llegando: revisa la conexión de tu web.'),
                TriggerKind::FORMS => __('Llena un formulario de tu web. Si no llega en unos minutos, revisa la conexión.'),
                TriggerKind::VISITS => __('Abre tu web en el celular. Si la visita no llega en unos minutos, revisa la conexión.'),
                TriggerKind::AGENDA => __('Revisa que se sigan agendando citas.'),
                TriggerKind::LEADS => __('Revisa que sigan entrando solicitudes y que alguien las mueva.'),
                TriggerKind::CASES => __('Si nadie ha tenido un reclamo ni una petición, es normal.'),
                TriggerKind::CHATS => __('Revisa que tu canal esté conectado y que tus mensajes salgan.'),
                TriggerKind::LOYALTY => __('Revisa que tu programa de puntos siga encendido.'),
                TriggerKind::OPINIONS => __('Revisa que se sigan pidiendo reseñas.'),
                default => __('Revisa que eso siga pasando en tu negocio.'),
            },
        };
    }

    /**
     * El lugar donde se revisa.
     *
     * @return array{0: string, 1: string}
     */
    private function place(string $event): array
    {
        return match (TriggerKind::of($event)) {
            TriggerKind::AGENDA => [__('Abrir la agenda'), 'agenda'],
            TriggerKind::LEADS => [__('Abrir Leads'), 'leads'],
            TriggerKind::CHATS => [__('Ver tus conexiones'), 'conexiones'],
            TriggerKind::LOYALTY => [__('Abrir Fidelización'), 'fidelizacion'],
            TriggerKind::OPINIONS => [__('Abrir Reseñas'), 'resenas'],
            TriggerKind::CASES, TriggerKind::PEOPLE, TriggerKind::OTHER => [__('Ver cuándo empieza'), $this->trigger()],
            default => $this->web(),
        };
    }

    /** @return array{0: string, 1: string} */
    private function web(): array
    {
        $web = $this->fact('web');

        return is_string($web) ? [__('Revisar tu web'), $web] : [__('Ver tus conexiones'), 'conexiones'];
    }

    /** @return array{things: string, when: string} */
    private function values(): array
    {
        [$gender, $one, $many] = self::noun((string) $this->fact('event'));
        $n = $this->number('count');

        return ['things' => match (true) {
            ($this->facts['more'] ?? false) === true => __('más de :count :many', ['count' => $this->count('count'), 'many' => $many]),
            $n === 1 => ($gender === 'f' ? __('una') : __('un')).' '.$one,
            default => $this->count('count').' '.$many,
        }, 'when' => $this->when($this->since)];
    }

    /** «ningún carrito abandonado», «ninguna cita agendada». */
    public static function none(string $event): string
    {
        [$gender, $one] = self::noun($event);

        return ($gender === 'f' ? __('ninguna') : __('ningún')).' '.$one;
    }

    public static function known(string $event): bool
    {
        return is_array(trans(self::key($event)));
    }

    /** @return array{0: string, 1: string, 2: string} género, una y varias */
    private static function noun(string $event): array
    {
        $noun = trans(self::known($event) ? self::key($event) : 'flow_health.events.other');

        return is_array($noun) ? [(string) $noun[0], (string) $noun[1], (string) $noun[2]] : ['m', '', ''];
    }

    private static function key(string $event): string
    {
        return 'flow_health.events.'.str_replace('.', '_', $event);
    }

    /** «hoy», «ayer», «el martes», «el 12 de diciembre», «el 3 de noviembre de 2025»; `$kept`: siempre la fecha. */
    public static function date(CarbonImmutable $at, string $timezone, ?CarbonImmutable $now = null, bool $kept = false): string
    {
        $today = ($now ?? CarbonImmutable::now())->setTimezone($timezone)->startOfDay();
        $at = $at->setTimezone($timezone)->settings(['locale' => 'es']);
        $days = (int) round($at->startOfDay()->diffInDays($today));

        return match (true) {
            $days === 0 && ! $kept => __('hoy'),
            $days === 1 && ! $kept => __('ayer'),
            $days === -1 && ! $kept => __('mañana'),
            abs($days) < 7 && ! $kept => __('el :day', ['day' => $at->isoFormat('dddd')]),
            $at->year === $today->year || abs($days) < 180 => __('el :day', ['day' => $at->isoFormat('D [de] MMMM')]),
            default => __('el :day', ['day' => $at->isoFormat('D [de] MMMM [de] YYYY')]),
        };
    }

    private function when(?CarbonImmutable $at): string
    {
        return $at === null ? __('hace días') : self::date($at, $this->timezone, $this->now, $this->kept);
    }

    private function at(string $key): ?CarbonImmutable
    {
        $value = $this->facts[$key] ?? null;

        return is_string($value) ? CarbonImmutable::parse($value) : null;
    }

    private function trigger(): string
    {
        return self::path($this->flow).'?paso=trigger';
    }

    private static function path(Flow $flow): string
    {
        return 'flujos/'.$flow->publicId();
    }

    private function fact(string $key): string|int|null
    {
        $value = $this->facts[$key] ?? null;

        return is_string($value) || is_int($value) ? $value : null;
    }

    private function number(string $key): int
    {
        return (int) ($this->facts[$key] ?? 0);
    }

    private function count(string $key): string
    {
        return NumberStyle::format($this->number($key));
    }

    /** @return Words */
    private static function words(string $message, ?string $hint, ?string $label = null, ?string $path = null): array
    {
        return ['message' => $message, 'hint' => $hint, 'action' => $label !== null && $path !== null ? ['label' => $label, 'path' => $path] : null];
    }
}
