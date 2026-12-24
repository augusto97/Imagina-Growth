<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\Intelligence\Ai\Support\UntrustedText;
use Illuminate\Support\Str;

/**
 * Los nombres que ponen las apps, en palabras de aquí (0.90.0, docs/diseno/conexiones-abiertas.md §4): «create_invoice» es «Crear factura» y
 * «customer_email», «Correo del cliente». Es una propuesta que la persona cambia si quiere.
 *
 * No usa IA ni la descripción de la app: solo traduce lo que conoce entero. Con una palabra que no conoce, deja el nombre como lo puso la app,
 * en vez de una mezcla. Lo que el agente lee para saber cuándo usarla lo escribe la persona; de aquí solo sale la frase para partir.
 */
final class ToolWords
{
    /** verbo => [cómo se dice, qué clase es]: `ask` consulta, `make` agrega, `edit` cambia, `send` manda, `drop` quita. */
    private const VERBS = [
        'get' => ['Consultar', 'ask'], 'fetch' => ['Consultar', 'ask'], 'read' => ['Leer', 'ask'], 'retrieve' => ['Consultar', 'ask'], 'view' => ['Ver', 'ask'], 'show' => ['Ver', 'ask'],
        'list' => ['Ver', 'ask'], 'search' => ['Buscar', 'ask'], 'find' => ['Buscar', 'ask'], 'query' => ['Consultar', 'ask'], 'lookup' => ['Buscar', 'ask'], 'check' => ['Revisar', 'ask'],
        'count' => ['Contar', 'ask'], 'track' => ['Rastrear', 'ask'], 'calculate' => ['Calcular', 'ask'], 'download' => ['Descargar', 'ask'], 'export' => ['Exportar', 'ask'],
        'create' => ['Crear', 'make'], 'add' => ['Agregar', 'make'], 'new' => ['Crear', 'make'], 'insert' => ['Agregar', 'make'], 'append' => ['Agregar', 'make'], 'register' => ['Registrar', 'make'],
        'generate' => ['Generar', 'make'], 'book' => ['Reservar', 'make'], 'schedule' => ['Agendar', 'make'], 'log' => ['Anotar', 'make'], 'submit' => ['Enviar', 'make'], 'upload' => ['Subir', 'make'],
        'copy' => ['Copiar', 'make'], 'duplicate' => ['Duplicar', 'make'], 'import' => ['Importar', 'make'], 'save' => ['Guardar', 'make'], 'open' => ['Abrir', 'make'],
        'update' => ['Actualizar', 'edit'], 'edit' => ['Cambiar', 'edit'], 'modify' => ['Cambiar', 'edit'], 'change' => ['Cambiar', 'edit'], 'set' => ['Cambiar', 'edit'], 'move' => ['Mover', 'edit'],
        'assign' => ['Asignar', 'edit'], 'reschedule' => ['Mover', 'edit'], 'rename' => ['Cambiar el nombre de', 'edit'], 'complete' => ['Completar', 'edit'], 'close' => ['Cerrar', 'edit'],
        'approve' => ['Aprobar', 'edit'], 'confirm' => ['Confirmar', 'edit'], 'mark' => ['Marcar', 'edit'], 'pay' => ['Pagar', 'edit'], 'refund' => ['Devolver', 'edit'], 'pause' => ['Pausar', 'edit'],
        'send' => ['Enviar', 'send'], 'reply' => ['Responder', 'send'], 'post' => ['Publicar', 'send'], 'publish' => ['Publicar', 'send'], 'share' => ['Compartir', 'send'], 'notify' => ['Avisar', 'send'],
        'invite' => ['Invitar', 'send'], 'forward' => ['Reenviar', 'send'],
        'delete' => ['Borrar', 'drop'], 'remove' => ['Quitar', 'drop'], 'cancel' => ['Cancelar', 'drop'], 'archive' => ['Archivar', 'drop'], 'clear' => ['Vaciar', 'drop'],
    ];

    /** Los verbos de una app que ya habla español, para la frase para partir. */
    private const SPANISH = [
        'consultar' => 'ask', 'buscar' => 'ask', 'ver' => 'ask', 'listar' => 'ask', 'leer' => 'ask', 'revisar' => 'ask', 'obtener' => 'ask', 'traer' => 'ask', 'rastrear' => 'ask', 'calcular' => 'ask', 'cotizar' => 'ask',
        'crear' => 'make', 'agregar' => 'make', 'registrar' => 'make', 'generar' => 'make', 'agendar' => 'make', 'reservar' => 'make', 'anotar' => 'make', 'guardar' => 'make', 'programar' => 'make',
        'actualizar' => 'edit', 'cambiar' => 'edit', 'editar' => 'edit', 'mover' => 'edit', 'confirmar' => 'edit', 'asignar' => 'edit', 'cerrar' => 'edit',
        'enviar' => 'send', 'mandar' => 'send', 'publicar' => 'send', 'avisar' => 'send', 'borrar' => 'drop', 'eliminar' => 'drop', 'cancelar' => 'drop', 'quitar' => 'drop',
    ];

    private const NOUNS = [
        'account' => 'cuenta', 'activity' => 'actividad', 'address' => 'dirección', 'agenda' => 'agenda', 'agent' => 'agente', 'amount' => 'valor', 'answer' => 'respuesta', 'appointment' => 'cita', 'article' => 'artículo',
        'assignee' => 'responsable', 'attendee' => 'asistente', 'author' => 'autor', 'availability' => 'disponibilidad', 'balance' => 'saldo', 'board' => 'tablero', 'body' => 'contenido', 'booking' => 'reserva', 'branch' => 'sede', 'brand' => 'marca', 'budget' => 'presupuesto',
        'calendar' => 'calendario', 'call' => 'llamada', 'campaign' => 'campaña', 'card' => 'tarjeta', 'cart' => 'carrito', 'case' => 'caso', 'catalog' => 'catálogo', 'category' => 'categoría', 'channel' => 'canal', 'charge' => 'cobro', 'city' => 'ciudad', 'client' => 'cliente',
        'code' => 'código', 'color' => 'color', 'column' => 'columna', 'comment' => 'comentario', 'company' => 'empresa', 'contact' => 'contacto', 'content' => 'contenido', 'conversation' => 'conversación', 'country' => 'país', 'coupon' => 'cupón', 'course' => 'curso', 'currency' => 'moneda', 'customer' => 'cliente',
        'data' => 'datos', 'database' => 'base de datos', 'date' => 'fecha', 'day' => 'día', 'deal' => 'negocio', 'delivery' => 'entrega', 'department' => 'departamento', 'description' => 'descripción', 'details' => 'detalles', 'discount' => 'descuento', 'document' => 'documento', 'draft' => 'borrador', 'due' => 'vencimiento', 'duration' => 'duración',
        'email' => 'correo', 'employee' => 'empleado', 'end' => 'fin', 'entry' => 'registro', 'estimate' => 'cotización', 'event' => 'evento', 'expense' => 'gasto', 'field' => 'campo', 'file' => 'archivo', 'folder' => 'carpeta', 'form' => 'formulario', 'group' => 'grupo', 'guest' => 'invitado', 'history' => 'historial', 'hour' => 'hora', 'hours' => 'horario',
        'id' => 'código', 'image' => 'imagen', 'info' => 'información', 'information' => 'información', 'inventory' => 'inventario', 'invoice' => 'factura', 'issue' => 'caso', 'item' => 'artículo', 'job' => 'trabajo', 'label' => 'etiqueta', 'language' => 'idioma', 'lead' => 'posible cliente', 'limit' => 'límite', 'line' => 'renglón', 'link' => 'enlace', 'list' => 'lista', 'location' => 'lugar',
        'mail' => 'correo', 'meeting' => 'reunión', 'member' => 'integrante', 'menu' => 'menú', 'message' => 'mensaje', 'method' => 'método', 'mobile' => 'celular', 'month' => 'mes', 'name' => 'nombre', 'note' => 'nota', 'notes' => 'notas', 'number' => 'número', 'offer' => 'oferta', 'opportunity' => 'oportunidad', 'option' => 'opción', 'order' => 'pedido', 'owner' => 'dueño',
        'page' => 'página', 'parent' => 'lugar', 'password' => 'clave', 'patient' => 'paciente', 'payment' => 'pago', 'person' => 'persona', 'phone' => 'teléfono', 'photo' => 'foto', 'pipeline' => 'embudo', 'plan' => 'plan', 'post' => 'publicación', 'price' => 'precio', 'priority' => 'prioridad', 'product' => 'producto', 'project' => 'proyecto', 'property' => 'dato', 'purchase' => 'compra',
        'quantity' => 'cantidad', 'query' => 'búsqueda', 'question' => 'pregunta', 'quote' => 'cotización', 'reason' => 'motivo', 'receipt' => 'recibo', 'recipient' => 'destinatario', 'record' => 'registro', 'reference' => 'referencia', 'refund' => 'devolución', 'reminder' => 'recordatorio', 'report' => 'informe', 'request' => 'solicitud', 'reservation' => 'reserva', 'result' => 'resultado', 'review' => 'reseña', 'room' => 'sala', 'row' => 'fila',
        'sale' => 'venta', 'sender' => 'remitente', 'service' => 'servicio', 'sheet' => 'hoja', 'shipment' => 'envío', 'shipping' => 'envío', 'size' => 'talla', 'sku' => 'referencia', 'slot' => 'hora libre', 'space' => 'espacio', 'spreadsheet' => 'hoja de cálculo', 'stage' => 'etapa', 'start' => 'inicio', 'state' => 'estado', 'status' => 'estado', 'stock' => 'existencias', 'store' => 'tienda', 'subject' => 'asunto', 'subscriber' => 'suscriptor', 'subscription' => 'suscripción', 'summary' => 'resumen', 'supplier' => 'proveedor', 'survey' => 'encuesta',
        'table' => 'tabla', 'tag' => 'etiqueta', 'task' => 'tarea', 'tax' => 'impuesto', 'team' => 'equipo', 'template' => 'plantilla', 'text' => 'texto', 'thread' => 'conversación', 'ticket' => 'caso', 'time' => 'hora', 'timezone' => 'zona horaria', 'title' => 'título', 'total' => 'total', 'tracking' => 'rastreo', 'transaction' => 'transacción', 'type' => 'tipo', 'unit' => 'unidad', 'url' => 'enlace', 'user' => 'usuario', 'value' => 'valor', 'vehicle' => 'vehículo', 'vendor' => 'proveedor', 'video' => 'video', 'visit' => 'visita', 'warehouse' => 'bodega', 'week' => 'semana', 'year' => 'año',
    ];

    /** Los que se dicen distinto juntos que palabra por palabra. */
    private const TOGETHER = [
        'line items' => 'artículos', 'due date' => 'fecha de vencimiento', 'amount due' => 'valor por pagar', 'full name' => 'nombre completo', 'first name' => 'nombre', 'last name' => 'apellido',
        'q' => 'qué buscar', 'query' => 'qué buscar', 'search query' => 'qué buscar', 'search' => 'qué buscar', 'limit' => 'cuántos traer', 'page size' => 'cuántos traer', 'max results' => 'cuántos traer',
        'postal code' => 'código postal', 'zip code' => 'código postal', 'zip' => 'código postal', 'phone number' => 'teléfono', 'mobile phone' => 'celular', 'start date' => 'fecha de inicio', 'end date' => 'fecha de fin',
        'start time' => 'hora de inicio', 'end time' => 'hora de fin', 'instructions' => 'indicaciones', 'to' => 'para', 'cc' => 'con copia a', 'bcc' => 'con copia oculta a', 'from' => 'desde',
    ];

    /** Los plurales que no siguen la regla de `plural`. */
    private const MANY = ['imagen' => 'imágenes', 'menú' => 'menús', 'mes' => 'meses', 'país' => 'países', 'resumen' => 'resúmenes'];

    private const LINKS = ['by' => 'por', 'for' => 'para', 'with' => 'con', 'to' => 'a', 'from' => 'de', 'in' => 'en', 'of' => 'de', 'on' => 'en', 'and' => 'y', 'or' => 'o'];

    /** No dicen nada que haga falta. */
    private const FILLER = ['a', 'an', 'the', 'all', 'any', 'new', 'existing', 'available', 'your', 'my', 'multiple', 'single', 'simple'];

    /** Los nombres de otras apps que algunas ponen adelante («gmail_send_email» en Zapier): se dicen al final. */
    private const APPS = [
        'gmail' => 'Gmail', 'google_sheets' => 'Google Sheets', 'google_calendar' => 'Google Calendar', 'google_drive' => 'Google Drive', 'google_docs' => 'Google Docs', 'google_contacts' => 'Google Contacts', 'outlook' => 'Outlook', 'microsoft_outlook' => 'Outlook',
        'microsoft_excel' => 'Excel', 'microsoft_teams' => 'Teams', 'slack' => 'Slack', 'hubspot' => 'HubSpot', 'salesforce' => 'Salesforce', 'pipedrive' => 'Pipedrive', 'zoho_crm' => 'Zoho CRM', 'zoho' => 'Zoho', 'notion' => 'Notion', 'trello' => 'Trello', 'asana' => 'Asana', 'clickup' => 'ClickUp',
        'monday' => 'monday', 'airtable' => 'Airtable', 'mailchimp' => 'Mailchimp', 'shopify' => 'Shopify', 'woocommerce' => 'WooCommerce', 'stripe' => 'Stripe', 'quickbooks' => 'QuickBooks', 'quickbooks_online' => 'QuickBooks', 'xero' => 'Xero', 'calendly' => 'Calendly', 'typeform' => 'Typeform',
        'jira' => 'Jira', 'zendesk' => 'Zendesk', 'freshdesk' => 'Freshdesk', 'intercom' => 'Intercom', 'dropbox' => 'Dropbox', 'telegram' => 'Telegram', 'whatsapp' => 'WhatsApp', 'zapier' => 'Zapier', 'siigo' => 'Siigo', 'alegra' => 'Alegra',
    ];

    /** Cómo se llama una herramienta para la persona. */
    public static function name(string $tool, ?string $title, int $max = 60): string
    {
        [$app, $rest] = self::withoutApp(self::words($tool));
        $verb = self::VERBS[$rest[0] ?? ''][0] ?? null;
        $thing = $verb !== null ? self::phrase(array_slice($rest, 1)) : null;
        if ($verb !== null && ($thing !== null || count($rest) === 1)) {
            return mb_substr(trim($verb.' '.$thing).($app !== null ? ' ('.$app.')' : ''), 0, $max);
        }

        return self::plain($title ?? '', $tool, $max);
    }

    /** Cómo se llama un dato: lo que se le muestra al equipo y, al confirmar, al cliente. */
    public static function label(string $key, ?string $title = null, int $max = 60): string
    {
        $words = self::words($key);
        $known = self::TOGETHER[implode(' ', $words)] ?? self::phrase($words, true);

        return $known !== null ? mb_substr(Str::ucfirst($known), 0, $max) : self::plain($title ?? '', $key, $max);
    }

    /** Una frase para partir en «Cuándo la usa», o null si no sabemos qué hace. Nunca lleva palabras de la app que no conocemos. */
    public static function when(string $tool): ?string
    {
        [, $rest] = self::withoutApp(self::words($tool));
        $first = $rest[0] ?? '';
        $class = self::VERBS[$first][1] ?? self::SPANISH[$first] ?? null;
        $thing = isset(self::SPANISH[$first]) ? self::own(array_slice($rest, 1)) : self::phrase(array_slice($rest, 1));
        $thing = $thing === '' && $class === 'ask' ? (string) __('algo') : $thing;
        if ($class === null || $thing === null || $thing === '') {
            return null;
        }
        $verb = isset(self::SPANISH[$first]) ? $first : mb_strtolower(self::VERBS[$first][0]);

        return match ($class) {
            'ask' => __('Cuando haga falta :verb :thing para contestarle al cliente.', ['verb' => $verb, 'thing' => $thing]),
            'make' => __('Cuando haga falta :verb :thing y ya tengas los datos.', ['verb' => $verb, 'thing' => $thing]),
            'send' => __('Cuando haya que :verb :thing y ya tengas los datos.', ['verb' => $verb, 'thing' => $thing]),
            default => __('Cuando el cliente pida :verb :thing.', ['verb' => $verb, 'thing' => $thing]),
        };
    }

    /**
     * El título de la app o su nombre sin guiones ni mayúsculas raras, limpio.
     */
    private static function plain(string $title, string $name, int $max): string
    {
        $text = UntrustedText::line($title, $max);
        if ($text === '') {
            $text = Str::ucfirst(implode(' ', self::words($name)));
        }

        return UntrustedText::line($text, $max) ?: mb_substr(__('Sin nombre'), 0, $max);
    }

    /** @return list<string> «createInvoice», «create-invoice» y «create invoice» son lo mismo */
    private static function words(string $name): array
    {
        $name = (string) preg_replace(['/(\p{Ll}|\d)(\p{Lu})/u', '/(\p{Lu})(\p{Lu}\p{Ll})/u'], '$1 $2', mb_substr($name, 0, 200));

        return array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($name)) ?: [], fn (string $w): bool => $w !== ''));
    }

    /**
     * @param  list<string>  $words
     * @return array{0: string|null, 1: list<string>}
     */
    private static function withoutApp(array $words): array
    {
        foreach ([2, 1] as $size) {
            $app = self::APPS[implode('_', array_slice($words, 0, $size))] ?? null;
            if ($app !== null && count($words) > $size) {
                return [$app, array_slice($words, $size)];
            }
        }

        return [null, $words];
    }

    /**
     * «order status» → «estado de pedido»; null si hay una palabra que no conocemos.
     *
     * @param  list<string>  $words
     */
    private static function phrase(array $words, bool $label = false): ?string
    {
        $groups = [[]];
        $links = [];
        foreach ($words as $word) {
            if (isset(self::LINKS[$word]) && end($groups) !== []) {
                $links[] = self::LINKS[$word];
                $groups[] = [];
            } elseif (($noun = self::noun($word)) !== null) {
                // Dos palabras que dicen lo mismo («order orders») no se repiten.
                if (! in_array($noun, end($groups), true)) {
                    $groups[array_key_last($groups)][] = $noun;
                }
            } elseif (! in_array($word, self::FILLER, true)) {
                return null;
            }
        }
        $out = '';
        foreach ($groups as $i => $group) {
            if ($group === [] || count($group) > 3) {
                return $words === [] ? '' : null;
            }
            $out .= ($i > 0 ? ' '.$links[$i - 1].' ' : '').implode(' de ', array_reverse($group));
        }

        return $label ? str_replace([' de cliente', ' de el '], [' del cliente', ' del '], $out) : $out;
    }

    private static function noun(string $word): ?string
    {
        if (isset(self::NOUNS[$word])) {
            return self::NOUNS[$word];
        }
        $one = match (true) {
            str_ends_with($word, 'ies') => substr($word, 0, -3).'y',
            str_ends_with($word, 'ses'), str_ends_with($word, 'xes'), str_ends_with($word, 'ches') => substr($word, 0, -2),
            str_ends_with($word, 's') => substr($word, 0, -1),
            default => '',
        };
        $noun = self::NOUNS[$one] ?? null;

        return $noun === null ? null : self::plural($noun);
    }

    /** «hoja de cálculo» → «hojas de cálculo»; «hora libre» → «horas libres». */
    private static function plural(string $noun): string
    {
        [$first, $rest] = [...explode(' ', $noun, 2), ''];
        $many = self::MANY[$first] ?? match (true) {
            str_ends_with($first, 's') => $first,
            preg_match('/[aeiouáéó]$/u', $first) === 1 => $first.'s',
            str_ends_with($first, 'z') => substr($first, 0, -1).'ces',
            default => strtr($first, ['ión' => 'ion', 'ón' => 'on']).'es',
        };

        return $many.($rest === '' ? '' : ' '.(str_starts_with($rest, 'de ') ? $rest : $rest.'s'));
    }

    /**
     * Las palabras de una app que ya habla español, tal cual y limpias.
     *
     * @param  list<string>  $words
     */
    private static function own(array $words): ?string
    {
        $text = UntrustedText::line(implode(' ', $words), 60);

        return $text !== '' ? $text : null;
    }
}
