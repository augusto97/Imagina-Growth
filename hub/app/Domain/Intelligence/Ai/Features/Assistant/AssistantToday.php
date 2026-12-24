<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Features\Assistant;

use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Morning\MorningNotice;
use App\Domain\Home\Morning\MorningNotices;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;
use Throwable;

/**
 * «¿Qué hago hoy?» en «Pregúntale a la IA» (0.89.0, docs/diseno/se-mantiene-solo.md §2.1): responde «Para hoy», la misma lista del Inicio y del
 * resumen de la mañana, con sus cifras, en su orden y con el botón de cada punto. Sale de los datos: no llama a la IA y funciona sin ella.
 *
 * - Las formas comunes de preguntarlo se reconocen aquí (`asks`); las demás las entiende el modelo, que pide la lista (`action.kind` = `today`)
 *   en lugar de escribir la suya.
 * - En cualquier otra pregunta, el modelo recibe los puntos como hechos (`facts`): lo que recomiende no se contradice con el Inicio.
 */
final class AssistantToday
{
    /** Sin una de estas (o «para hoy») no pregunta qué hacer. */
    private const ABOUT = 'hago|hacer|hacemos|atiendo|atender|arreglo|arreglar|reviso|revisar|empiezo|empezar|empezamos|comienzo|comenzar|arranco|toca|sigue|pendiente|pendientes|prioridad|prioridades|tareas';

    /** Lo que puede acompañarlas sin que la pregunta sea por algo en particular (un cliente, una campaña, una cifra). */
    private const SMALL = 'a|ahora|al|ayudame|bueno|buenos|buenas|conviene|cosas|cual|cuales|de|debemos|deberia|deberiamos|debo|del|dia|dias|dime|donde|el|en|entonces|es|esta|este|favor|gracias|hay|hola|hoy|importante|k|la|las|lo|los|manana|me|mi|mis'
        .'|mismo|muestrame|necesito|negocio|noches|nos|ok|oye|para|podemos|podria|por|porfa|primera|primero|puedes|puedo|q|que|quiero|recomiendas|saber|son|sugieres|tardes|tenemos|tengo|tienda|todo|tu|urgente|ver|y|yo';

    /** «…para vender más», «…para conseguir más clientes»: la meta de cualquiera, y con qué palabras se dice. */
    private const GOALS = 'vender|conseguir|ganar|traer|tener|atraer|facturar|crecer|mejorar';

    private const GOAL_WORDS = self::GOALS.'|citas|clientes|de|dinero|el|en|hoy|la|las|leads|los|mas|mejor|mi|mis|negocio|nuevos|nuevas|pedidos|plata|tienda|ventas';

    public function __construct(private readonly MorningNotices $notices) {}

    /** ¿Pregunta por el día en general? «¿Qué leads atiendo hoy?» o «¿qué hago hoy con Ana?» no: eso lo responde la IA. */
    public static function asks(string $question): bool
    {
        $text = implode(' ', preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($question)), flags: PREG_SPLIT_NO_EMPTY) ?: []);
        [$ask, $goal] = array_pad(preg_split('/ para (?=(?:'.self::GOALS.')\b)/', $text, 2) ?: [], 2, '');

        // Un pendiente es de hoy aunque no lo diga; «¿qué hago?» a secas suele seguir a otra pregunta.
        return preg_match('/\b(?:hoy|pendientes?)\b/', $text) === 1
            && preg_match('/\b(?:'.self::ABOUT.'|para hoy)\b/', $ask) === 1
            && preg_match('/^(?:(?:'.self::ABOUT.'|'.self::SMALL.')(?: |$))+$/', $ask) === 1
            && preg_match('/^(?:(?:'.self::GOAL_WORDS.')(?: |$))*$/', $goal) === 1;
    }

    /** Lo de hoy para esa persona, con el rol de la petición; null si no ve el Inicio. Corre con el espacio de trabajo activo. */
    public function notice(Workspace $workspace, User $user, ?WorkspaceRole $role): ?MorningNotice
    {
        if ($role?->can('viewDashboards') !== true) {
            return null;
        }
        try {
            return $this->notices->today($workspace, BriefContext::for($workspace, $role, (string) $user->id), $user);
        } catch (Throwable $e) {
            report($e); // sin la lista, el asistente responde igual

            return null;
        }
    }

    /** La respuesta en una o dos frases; los puntos van en `steps`. */
    public static function answer(MorningNotice $notice): string
    {
        $first = self::steps($notice) === [] ? __('home.ask.nothing') : __('home.ask.list');

        return trim($first.' '.($notice->points === [] && $notice->others === 0 ? $notice->happened : $notice->othersText()));
    }

    /** @return list<array{text: string, page: null, ref: null, path: string|null, why: string, action: string}> en el orden del Inicio: lo que grita en rojo, quién espera y los puntos */
    public static function steps(MorningNotice $notice): array
    {
        $step = fn (string $text, string $why, string $action, ?string $path): array => ['text' => $text, 'page' => null, 'ref' => null, 'path' => $path, 'why' => $why, 'action' => $action];

        return [
            ...array_map(fn (array $a) => $step($a['title'], $a['body'], __('home.daily.mail.fix'), $a['to']), $notice->alerts),
            ...($notice->waiting > 0 ? [$step($notice->waitingTitle(), '', __('home.daily.mail.chats'), 'bandeja')] : []),
            ...array_map(fn (array $p) => $step($p['title'], $p['why'], $p['action'], $p['to']), $notice->points),
        ];
    }

    /** Los puntos en palabras, para el mensaje al modelo. */
    public static function facts(MorningNotice $notice): string
    {
        return implode("\n", array_map(fn (array $s, int $i) => ($i + 1).'. '.$s['text'].($s['why'] !== '' ? ' — '.$s['why'] : ''), $steps = self::steps($notice), array_keys($steps)));
    }
}
