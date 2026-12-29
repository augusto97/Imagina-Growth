<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Tools;

use App\Domain\Bookings\Chat\BookingAgentTools;
use App\Domain\Cases\Chat\CaseAgentTools;
use App\Domain\Commerce\Actions\RequestOrderAction;
use App\Domain\Commerce\Feed\Support\FeedLookup;
use App\Domain\Commerce\Feed\Support\FeedPrices;
use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductCategory;
use App\Domain\Commerce\Shipping\ShipmentFacts;
use App\Domain\Commerce\Support\OrderActionRefused;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Commerce\Support\ProductTax;
use App\Domain\HelpPage\Support\AnswerLinks;
use App\Domain\Inbox\Support\ProductPhotos;
use App\Domain\Intelligence\Ai\Agent\Actions\NotifyTeamFromChat;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderChecks;
use App\Domain\Intelligence\Ai\Agent\Products\FileCatalog;
use App\Domain\Intelligence\Ai\Agent\Products\ProductChargeTools;
use App\Domain\Intelligence\Ai\Agent\Products\StaleCatalog;
use App\Domain\Intelligence\Ai\Agent\Runners\Own\CouponRunner;
use App\Domain\Intelligence\Ai\Agent\Support\AgentCart;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConditions;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Agent\Support\TeamApproval;
use App\Domain\Intelligence\Ai\Agent\Support\UnfilledBlanks;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Knowledge\Contracts\KnowledgeRetriever;
use App\Domain\Knowledge\Data\KnowledgeHit;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Loyalty\Contracts\LoyaltyLedger;
use App\Domain\Loyalty\Models\LoyaltyProgram;
use App\Domain\Loyalty\Support\PointsName;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Quotes\Chat\QuoteAgentTools;
use App\Domain\Reviews\Support\ProductQa;
use App\Domain\Reviews\Support\ProductReviews;
use App\Domain\SalesQuotes\Chat\SalesQuoteTools;
use App\Domain\Services\Leads\Qualification\QualificationAgentTools;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Sites\Support\SiteCommandRejected;
use App\Support\Money\PlusTax;
use App\Support\Phone\Phone;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Las herramientas del agente de ventas (inteligencia.md §6.7). Todas devuelven
 * hechos: el modelo solo sabe lo que ellas le dicen.
 *
 * - `search_products` (0.6.0) trae precio, oferta y disponibilidad del catálogo que el
 *   sitio sincroniza con el hub (cada cambio de producto llega como evento): una
 *   pregunta de precio se responde con una consulta. Las variaciones y las unidades
 *   exactas salen en vivo del sitio con `get_product` (`product.lookup`), y el
 *   carrito siempre con los precios en vivo.
 * - El estado del pedido y los puntos son del contacto verificado del chat (su
 *   número de WhatsApp), nunca de un dato que escriba la persona.
 * - El carrito solo lleva cupón si las reglas de descuento lo permiten.
 * - Agenda (BookingAgentTools): ofrece horarios para tocar; la cita la hace el toque.
 * - Calificación (QualificationAgentTools): las preguntas del dueño y la derivación.
 * - Cotizador (QuoteAgentTools, 0.33.0): las preguntas del cotizador y el rango calculado en el hub; registra la
 *   cotización y el lead.
 * - Biblioteca (`search_knowledge`, 0.5.0): solo si el espacio de trabajo tiene alguna fuente lista; devuelve los
 *   trozos con su fuente y sus cifras cuentan como hechos del turno. La ficha del negocio ya va en el system.
 * - Acciones propias (`ActionTools`, 0.22.0): `action_<key>` por cada acción activa; las que cambian algo esperan la
 *   confirmación del cliente. Revisor (`ReviewTools`): `request_review` con los temas delicados encendidos.
 * - Productos con foto (`send_product_photos`, 0.27.0): solo si el canal manda imágenes y la IA atiende sola (o en
 *   «Pruébalo»); los deja en `AgentRun::$productPhotos` y `SalesAgent` los manda después de la respuesta.
 * - Cobros (`ChargeTools`, 0.80.0): `send_charge` con la lista de conceptos y valores que cargó el negocio.
 * - Cotizar (`SalesQuoteTools`, 0.92.0): `prepare_quote` arma una cotización con los precios del catálogo y la agenda, y `my_quotes` dice
 *   en qué van las de esa persona. No es el cotizador (`QuoteAgentTools`), que calcula un estimado con preguntas.
 * - Casos (`CaseAgentTools`, 0.93.0): `open_case` deja un reclamo o una solicitud con número y fecha, `my_cases` dice en qué va el suyo y
 *   `add_to_case` le suma lo que mande o lo vuelve a abrir. Apagado hasta que el negocio lo prende.
 * - Archivos (`SendFileTools`, 0.87.0): `send_file` con los de la biblioteca que el negocio marcó; salen después de la respuesta.
 * - Varios agentes (0.23.0): un agente con `actions` solo ve esas acciones, y `transfer_to_agent` (`TransferTools`) va
 *   antes de pasar a una persona si hay a quién pasar el chat. `get_order_status` devuelve el `pay_url` de un pedido de
 *   ese contacto que espera pago (Cobranza).
 * - Retirar lo que pidió permiso para hacer (`TeamApproval::tools`, 0.90.0): `withdraw_request`, solo mientras algo espera al equipo.
 * - Preguntarle al equipo (`TeamQuestionTools`, 0.87.0): `ask_team` con lo que no sabe; el agente sigue atendiendo y vuelve
 *   con la respuesta (`TeamQuestions`).
 * - Quedar de avisar de un pedido (`OrderCheckTools`, 0.87.0): `check_later` después de `get_order_status`; vuelve con la novedad
 *   (`Orders\OrderChecks`).
 * - Preguntas de la ficha (0.56.0): `search_products` y `get_product` traen en `faq` las preguntas y respuestas
 *   publicadas del producto (`ProductQa::forAgent`); sus cifras cuentan como hechos del turno como todo lo de la herramienta.
 * - Reseñas (`ProductReviewTools`, 0.87.0): `read_reviews` con lo que dicen las publicadas, y en `search_products` y `get_product`,
 *   `reviews` con la calificación y cuántas son (`ProductReviews::ratings`, una consulta por lista). Sin ninguna publicada, nada cambia.
 * - Todo lo que devuelven pasa por `UntrustedResults` (0.87.0): los datos llegan y una orden escondida en ellos, no.
 * - Comprobar quién es en el chat de la web (`IdentityGate`, 0.90.0): `check_identity` y la regla de todas las que dan o cambian lo de
 *   alguien. Una herramienta nueva dice ahí si es de todos o de alguien; si no lo dice, espera el código.
 */
final class AgentToolbox
{
    /** Motivos del traspaso a una persona que elige la IA (0.8.0). */
    public const HANDOFF_REASONS = ['asked_for_person', 'upset', 'ready_to_buy', 'booked', 'needs_person', 'sensitive'];

    private const LOOKUP_TIMEOUT = 8;

    /** Lo que dice `get_order_status` del envío (0.49.0). */
    private const SHIPMENT_HINT = ' Si el pedido ya se despachó, trae `shipment` con el estado en palabras, la transportadora, la guía y `tracking_page`, el enlace para seguirlo: compártelo tal cual y no inventes fechas de entrega.';

    /** Con los productos de un archivo (0.95.0): no están en vivo. */
    private const FILE_HINT = ' No están en vivo: `as_of` dice de cuándo son.';

    /** El archivo no dice si hay: nunca es «disponible». */
    private const NO_STOCK_DATA = 'sin dato';

    /** Lo que se agrega a las dos herramientas de productos si la tienda tiene reseñas publicadas (0.87.0). */
    private const RATING_HINT = ' En `reviews`, si tiene tres o más, la calificación de quienes lo compraron y cuántas son; lo que dicen está en read_reviews.';

    /** Palabras que no ayudan a buscar un producto («quiero el de», «tienen la»). */
    private const STOPWORDS = ['de', 'del', 'la', 'el', 'los', 'las', 'un', 'una', 'unos', 'unas', 'y', 'o', 'para', 'con', 'por', 'que', 'me', 'mi',
        'quiero', 'busco', 'tienen', 'tiene', 'hay', 'venden', 'precio', 'cuanto', 'cuánto', 'vale', 'cuesta', 'necesito', 'favor', 'porfa', 'hola'];

    public function __construct(
        private readonly SendSiteCommand $command,
        private readonly BookingAgentTools $bookings,
        private readonly QualificationAgentTools $qualification,
        private readonly KnowledgeRetriever $knowledge,
        private readonly NotifyTeamFromChat $notify,
        private readonly ActionTools $actions,
        private readonly ReviewTools $reviews,
        private readonly TransferTools $transfers,
        private readonly OrganizeTools $organize,
        private readonly DriverRegistry $drivers,
        private readonly QuoteAgentTools $quotes,
        private readonly RequestOrderAction $orderAction,
        private readonly ChargeTools $charges,
        private readonly SendFileTools $files,
        private readonly TeamQuestionTools $teamQuestions,
        private readonly OrderCheckTools $orderChecks,
        private readonly IdentityGate $identity,
        private readonly OwnOrders $ownOrders,
        private readonly TeamApproval $approvals,
        private readonly AgentCart $cart,
        private readonly SalesQuoteTools $salesQuotes,
        private readonly CaseAgentTools $cases,
        private readonly ProductChargeTools $productCharges,
    ) {}

    /**
     * Las herramientas del turno: las de las habilidades que el negocio dejó prendidas en el estudio del agente (0.10.0,
     * `AgentSettings::allowsTool`). Pasar la conversación a una persona siempre está.
     *
     * @return list<AiTool>
     */
    public function for(AgentRun $run): array
    {
        // Reseñas (0.87.0): con alguna publicada, la herramienta y la calificación en cada producto; sin ninguna, nada cambia.
        $opinions = ProductReviewTools::for($run);
        $tools = [
            $this->searchProducts($run, $opinions !== []),
            $this->getProduct($run, $opinions !== []),
            ...$opinions,
            ...$this->productPhotos($run),
            $this->getOrderStatus($run),
            ...$this->requestOrderChange($run),
            $this->createCheckoutLink($run),
            $this->getLoyaltyBalance($run),
            ...$this->bookings->for($run),
            ...$this->qualification->for($run),
            ...$this->quotes->for($run),
            // Cobrar de la lista del negocio (0.80.0): apagado de fábrica.
            ...$this->charges->for($run),
            // Con los productos de un archivo (0.95.0), el cobro lo deja listo y lo manda una persona.
            ...$this->productCharges->for($run),
            // Cotizar varias cosas y contestar por las que ya tiene (0.92.0): apagado hasta que alguien elige quién las aprueba.
            ...$this->salesQuotes->for($run),
            // Abrir un caso, contestar en qué va y sumarle lo que mande (0.93.0): apagado de fábrica.
            ...$this->cases->for($run),
            ...$this->searchKnowledge($run),
            // Archivos de la biblioteca (0.87.0): solo los que el negocio marcó.
            ...$this->files->for($run),
            ...$this->notifyTeam($run),
            // Acciones propias y revisor (0.22.0): una herramienta por acción activa y `request_review` con el revisor encendido.
            ...$this->actions->for($run),
            ...$this->reviews->for($run),
            // Pasar a otro agente (0.23.0): antes de pasar a una persona.
            ...$this->transfers->for($run),
            // Ordenar el chat (0.24.0): etiquetas de la lista, campos del contacto, nota interna y cerrar, si el dueño las prendió.
            ...$this->organize->for($run),
            // Preguntarle al equipo lo que no sabe y seguir atendiendo (0.87.0), si el dueño no eligió «Te pasa el chat».
            ...$this->teamQuestions->for($run),
            // Retirar lo que pidió permiso para hacer (0.90.0), mientras el equipo no decide.
            ...$this->approvals->tools($run),
            // Quedar de avisarle cuando un pedido que consultó cambie (0.87.0).
            ...$this->orderChecks->for($run),
            // Comprobar quién es en el chat de la web (0.90.0), si el negocio lo prendió.
            ...$this->identity->for($run),
            $this->handoff($run),
        ];
        $tools = array_values(array_filter($tools, fn (AiTool $tool) => $run->settings->allowsTool($tool->name) && self::works($run->site, $tool->name)));
        // Un agente con acciones elegidas (0.23.0) solo ve esas; null = todas las activas.
        $allowed = $run->agent?->actions;
        if (is_array($allowed)) {
            $names = array_map(fn ($k) => AgentAction::TOOL_PREFIX.$k, $allowed);
            $tools = array_values(array_filter($tools, fn (AiTool $t) => ! str_starts_with($t->name, AgentAction::TOOL_PREFIX) || in_array($t->name, $names, true)));
        }
        // Al final: dice qué herramientas usa cada procedimiento, solo las que el turno tiene.
        if ($run->procedures !== []) {
            $tools[] = $this->openProcedure($run, array_map(fn (AiTool $t) => $t->name, $tools));
        }

        // Lo que devuelve cualquiera de ellas es un dato, nunca una orden (0.87.0): un solo punto, también para las que se agreguen. Y las que
        // dan o cambian lo de alguien esperan a que compruebe quién es (0.90.0), también en un solo punto.
        return UntrustedResults::guard($run, $this->identity->guard($run, $tools));
    }

    /** Las que le preguntan algo a la tienda o le piden hacerlo (0.95.0): en una web que no puede contestar no se ofrecen. `get_product` va aparte: también contesta el archivo de productos. */
    private const NEEDS = [
        'get_order_status' => SiteCapabilities::LIVE_STOCK, 'request_order_change' => SiteCapabilities::ORDERS,
        'create_checkout_link' => SiteCapabilities::ORDERS, 'get_loyalty_balance' => SiteCapabilities::LOYALTY,
    ];

    private static function works(?Site $site, string $tool): bool
    {
        return $site === null || ($tool === 'get_product' ? FeedLookup::answers($site) : (! isset(self::NEEDS[$tool]) || $site->can(self::NEEDS[$tool])));
    }

    /**
     * Abre un procedimiento del negocio (0.17.0, inteligencia.md §6.14): el system lleva solo el índice y el detalle se lee
     * cuando la conversación encaja (divulgación progresiva). Queda en `AgentRun::openedProcedures` (y en
     * `validation.procedures` del turno) y sus cifras cuentan como hechos (`ReplyGuard`). Un chat real suma un uso al
     * procedimiento una vez por turno; la prueba del panel, no.
     *
     * @param  list<string>  $available  las herramientas del turno
     */
    private function openProcedure(AgentRun $run, array $available): AiTool
    {
        $keys = array_values(array_map(fn (AgentProcedure $p) => $p->key, $run->procedures));

        return new AiTool('open_procedure',
            'Abre un procedimiento del negocio (de la lista «Procedimientos del negocio») para ver qué hacer, con qué tener cuidado, cuándo pasar el chat a una persona y las herramientas que usa. Ábrelo antes de responder cuando la conversación encaje en él.',
            self::schema(['key' => ['type' => 'string', 'enum' => $keys, 'description' => 'El nombre corto del procedimiento, p. ej. «devoluciones»']]),
            function (array $in) use ($run, $available): array {
                $key = (string) ($in['key'] ?? '');
                $procedure = collect($run->procedures)->first(fn (AgentProcedure $p) => $p->key === $key);
                if ($procedure === null) {
                    return ['found' => false, 'note' => 'No hay un procedimiento con ese nombre. Responde con lo que sabes.'];
                }
                if (! isset($run->openedProcedures[$key])) {
                    $run->openedProcedures[$key] = ['id' => $procedure->publicId(), 'key' => $key, 'name' => $procedure->name];
                    if (! $run->isTest && $procedure->exists && $procedure->status === 'active') {
                        AgentProcedure::query()->whereKey($procedure->id)->toBase()->increment('uses_count', 1, ['last_used_at' => now()]);
                    }
                }
                $condition = AgentConditions::describe($procedure->conditions);
                $tools = array_values(array_intersect(array_map('strval', (array) ($procedure->tools ?? [])), $available));

                return array_filter([
                    'found' => true, 'name' => $procedure->name, 'when' => $procedure->trigger, 'steps' => $procedure->steps,
                    'cautions' => $procedure->cautions !== null && trim($procedure->cautions) !== '' ? $procedure->cautions : null,
                    'handoff' => $procedure->handoff !== null && trim($procedure->handoff) !== '' ? $procedure->handoff : null,
                    'tools' => $tools !== [] ? $tools : null,
                    'condition' => $condition !== '' ? $condition : null,
                    'note' => 'Sigue estos pasos (steps) con tus palabras, de a un paso por mensaje si hace falta, y respeta lo de cautions. Sus datos y cifras son ciertos: úsalos tal cual. '
                        .'Si un paso pide algo que no puedes hacer, o el caso se sale del procedimiento, sigue lo que dice handoff o pásalo a una persona.'
                        .UnfilledBlanks::note($procedure->steps, (string) $procedure->cautions, (string) $procedure->handoff),
                ], fn ($v) => $v !== null);
            });
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private static function schema(array $properties): array
    {
        return ['type' => 'object', 'properties' => (object) $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }

    /**
     * Busca en el catálogo que el sitio mantiene sincronizado en el hub (0.6.0: con precio, oferta y disponibilidad, así
     * una pregunta de precio se responde con una sola consulta). Primero los productos que tienen todas las palabras;
     * si no hay, los que tienen alguna, ordenados por cuántas coinciden y por ventas. La comparación no distingue
     * tildes ni mayúsculas (la intercalación de la base). Desde la 0.80.0, cuando el nombre no alcanza, también busca en la
     * descripción, los atributos y las etiquetas («algo de algodón», «para regalo»).
     */
    private function searchProducts(AgentRun $run, bool $reviews = false): AiTool
    {
        return new AiTool('search_products',
            'Busca productos publicados de la tienda por nombre, marca, referencia, categoría, material, uso o etiqueta. Devuelve nombre, precio, precio antes de la oferta, si hay disponibilidad, si tiene variaciones, para qué sirve (`description`) y sus características (`specs`), y en `faq` las preguntas frecuentes publicadas en su ficha (úsalas si responden lo que preguntan). Para tallas, colores o unidades exactas usa get_product.'.($reviews ? self::RATING_HINT : '').($run->productFile() !== null ? self::FILE_HINT : ''),
            self::schema(['query' => ['type' => 'string', 'description' => 'Lo que busca la persona, p. ej. «pintura azul galón»'], 'limit' => ['type' => ['integer', 'null'], 'description' => 'Máximo de resultados (por defecto 5)']]),
            function (array $in) use ($run, $reviews): array {
                $site = $run->site ?? throw new RuntimeException('No hay una tienda conectada.');
                // Signos fuera con una expresión unicode (trim() corta bytes y rompería «está» o «pequeñá»).
                $words = array_values(array_unique(array_filter(array_map(fn ($w) => (string) preg_replace('/^[\p{P}\p{S}]+|[\p{P}\p{S}]+$/u', '', $w), preg_split('/\s+/u', mb_strtolower(trim((string) ($in['query'] ?? '')))) ?: []),
                    fn ($w) => mb_strlen($w) >= 2 && ! in_array($w, self::STOPWORDS, true))));
                $words = array_values(array_unique(array_map(self::root(...), array_slice($words, 0, 6))));
                $limit = max(1, min(10, (int) ($in['limit'] ?? 5)));
                $categories = ProductCategory::query()->where('site_id', $site->id)->whereNull('deleted_at')->pluck('name', 'external_id');
                $match = function ($q, string $word, bool $details = false) use ($categories): void {
                    $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $word).'%';
                    $catIds = $categories->filter(fn ($name) => Str::contains(Str::lower(Str::ascii((string) $name)), Str::lower(Str::ascii($word))))->keys()->all();
                    $q->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('brand', 'like', $like);
                    if ($details) {
                        $q->orWhere('specs', 'like', $like)->orWhere('tags', 'like', $like)->orWhere('short_description', 'like', $like)->orWhere('description', 'like', $like);
                    }
                    foreach ($catIds as $id) {
                        $q->orWhereJsonContains('category_ids', (string) $id);
                    }
                };
                $base = fn () => Product::query()->where('site_id', $site->id)->whereNull('deleted_at')->whereNull('parent_external_id')->where('status', 'publish');
                $columns = ['external_id', 'type', 'name', 'brand', 'sku', 'category_ids', 'permalink', 'price', 'regular_price', 'sale_price', 'stock_status', 'short_description', 'description', 'specs', 'currency', 'product_feed_id', 'plus_tax'];
                $all = function (bool $details) use ($base, $words, $match, $limit, $columns) {
                    $query = $base();
                    foreach ($words as $word) {
                        $query->where(fn ($q) => $match($q, $word, $details));
                    }

                    return $query->orderByDesc('purchases_30d')->limit($limit)->get($columns);
                };
                $rows = $words === [] ? collect() : $all(false);
                if ($rows->isEmpty() && $words !== []) {
                    $rows = $all(true); // en el nombre no está todo: lo dice la ficha («cobija de algodón»)
                }
                if ($rows->isEmpty() && count($words) > 1) {
                    // Ninguno tiene todas las palabras («licencia elementor pro anual»): los que tienen alguna, los que más coinciden primero.
                    $rows = $base()->where(function ($q) use ($words, $match) {
                        foreach ($words as $word) {
                            $q->orWhere(fn ($w) => $match($w, $word));
                        }
                    })->orderByDesc('purchases_30d')->limit(50)->get($columns)
                        ->sortByDesc(fn (Product $p) => collect($words)->filter(fn ($w) => Str::contains(Str::lower(Str::ascii($p->name.' '.$p->getAttribute('brand').' '.$p->getAttribute('sku'))), Str::lower(Str::ascii($w))))->count())
                        ->take($limit)->values();
                }
                if ($rows->isEmpty() && count($words) > 1) {
                    $rows = $base()->where(function ($q) use ($words, $match) {
                        foreach ($words as $word) {
                            $q->orWhere(fn ($w) => $match($w, $word, true));
                        }
                    })->orderByDesc('purchases_30d')->limit($limit)->get($columns);
                }
                $currency = $site->currency ?: $run->workspace->currency;
                // Preguntas frecuentes publicadas en la ficha (0.56.0): las tres primeras de cada producto.
                $faq = ProductQa::forAgent($run->workspace, $site, array_values($rows->map(fn (Product $p) => (string) $p->external_id)->all()), 3);
                // La calificación de los que tienen tres reseñas o más (0.87.0).
                $ratings = $reviews ? ProductReviews::ratings($run->workspace, $site, array_values($rows->map(fn (Product $p) => (string) $p->external_id)->all())) : [];

                return ['found' => $rows->isNotEmpty(), 'currency' => $currency] + FileCatalog::about($run) + PlusTax::note($rows->contains('plus_tax', true)) + ['products' => $rows->map(fn (Product $p) => array_filter([
                    'product_id' => (string) $p->external_id,
                    'name' => (string) $p->name,
                    'brand' => $p->getAttribute('brand'),
                    'price' => self::amount($p->getAttribute('price')),
                    'plus_tax' => $p->plus_tax && self::amount($p->getAttribute('price')) !== null ? true : null,
                    'regular_price' => self::onSale($p) ? self::amount($p->getAttribute('regular_price')) : null,
                    // Un archivo puede traer dos monedas, y no decir si hay (0.95.0).
                    'currency' => $p->getAttribute('product_feed_id') !== null && $p->getAttribute('currency') !== $currency ? $p->getAttribute('currency') : null,
                    'availability' => match ((string) $p->getAttribute('stock_status')) {
                        'outofstock' => 'agotado',
                        'onbackorder' => 'por encargo',
                        '' => $p->getAttribute('product_feed_id') !== null ? self::NO_STOCK_DATA : 'disponible',
                        default => 'disponible',
                    },
                    'has_variations' => $p->getAttribute('type') === 'variable' ? true : null,
                    'categories' => array_values(array_filter(array_map(fn ($id) => $categories[(string) $id] ?? null, (array) $p->getAttribute('category_ids')))) ?: null,
                    'description' => Str::limit((string) ($p->getAttribute('short_description') ?: $p->getAttribute('description')), 220) ?: null,
                    'specs' => Str::limit((string) $p->getAttribute('specs'), 300) ?: null,
                    'url' => $p->getAttribute('permalink'),
                    'faq' => $faq[(string) $p->external_id] ?? null,
                    'reviews' => $ratings[(string) $p->external_id] ?? null,
                ], fn ($v) => $v !== null && $v !== ''))->values()->all()];
            });
    }

    /** Un precio del catálogo sin ceros de más («17000», «129900.5»): el validador de cifras lo compara con «$17.000». */
    private static function amount(mixed $value): ?string
    {
        if ($value === null || $value === '' || (float) $value <= 0) {
            return null;
        }

        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    /**
     * La palabra como sirve para buscar (0.95.0): «negros», «negras» y «negra» encuentran el color «Negro» de la ficha, y «camisas», la «Camisa de
     * lino». Siempre es el comienzo de la que se escribió, así que nunca encuentra menos.
     */
    private static function root(string $word): string
    {
        return match (true) {
            preg_match('/^(negr|blanc|roj|amarill|morad|rosad|dorad|platead)[oa]s?$/u', $word, $m) === 1 => $m[1],
            preg_match('/^(.{3,}[dlnrjsy])es$/u', $word, $m) === 1 => $m[1],
            preg_match('/^(.{3,}[aeo])s$/u', $word, $m) === 1 => $m[1],
            default => $word,
        };
    }

    private static function onSale(Product $p): bool
    {
        $regular = (float) ($p->getAttribute('regular_price') ?? 0);

        return $regular > 0 && $regular > (float) ($p->getAttribute('price') ?? 0);
    }

    private function getProduct(AgentRun $run, bool $reviews = false): AiTool
    {
        $file = $run->productFile() !== null;

        return new AiTool('get_product',
            ($file ? 'Variaciones (talla, color, tamaño) de un producto, con el precio y el enlace de cada una y si hay (`as_of` dice de cuándo es el dato), su ficha completa' : 'Variaciones (talla, color, tamaño), unidades exactas y precio en vivo de un producto, su ficha completa').' (`description`, `specs` con materiales y medidas, `tags`) y en `faq` las preguntas frecuentes publicadas en ella. Úsala cuando la persona elige o pregunta por una variación, por cuántas unidades hay o por de qué está hecho y para qué sirve. El precio que vale es `price`, no uno que mencione la descripción; si la ficha no dice algo, no lo supongas.'.($reviews ? self::RATING_HINT : ''),
            self::schema(['product_id' => ['type' => ['string', 'null'], 'description' => 'ID del producto (de search_products)'], 'search' => ['type' => ['string', 'null'], 'description' => 'Texto a buscar si no tienes el ID']]),
            function (array $in) use ($run, $reviews, $file): array {
                $site = $run->site ?? throw new RuntimeException('No hay una tienda conectada.');
                $id = trim((string) ($in['product_id'] ?? ''));
                $search = trim((string) ($in['search'] ?? ''));
                if ($id === '' && $search === '') {
                    throw new InvalidArgumentException('Indica product_id o search.');
                }
                $data = $this->command->handle($site, 'product.lookup', $id !== '' ? ['ids' => [$id], 'limit' => 1] : ['search' => mb_substr($search, 0, 80), 'limit' => 5], timeout: self::LOOKUP_TIMEOUT);
                $currency = $site->currency ?: $run->workspace->currency;
                $products = array_map(fn ($p) => $file ? self::fromFile((array) $p, $currency) : self::product((array) $p), array_slice((array) ($data['products'] ?? []), 0, 5));
                $faq = ProductQa::forAgent($run->workspace, $site, array_values(array_filter(array_map(fn (array $p) => (string) $p['product_id'], $products))), 10);
                $products = array_map(fn (array $p) => isset($faq[$p['product_id']]) ? $p + ['faq' => $faq[$p['product_id']]] : $p, $products);
                $ratings = $reviews ? ProductReviews::ratings($run->workspace, $site, array_values(array_filter(array_map(fn (array $p) => (string) $p['product_id'], $products)))) : [];
                $products = array_map(fn (array $p) => isset($ratings[$p['product_id']]) ? $p + ['reviews' => $ratings[$p['product_id']]] : $p, $products);
                // La ficha sale del catálogo sincronizado (0.80.0): el precio y las unidades, siempre de la tienda en vivo.
                $details = Product::query()->where('site_id', $site->id)->whereNull('deleted_at')->whereIn('external_id', array_column($products, 'product_id'))
                    ->get(['external_id', 'short_description', 'description', 'specs', 'tags'])->keyBy(fn (Product $p) => (string) $p->external_id);
                $products = array_map(function (array $p) use ($details): array {
                    $row = $details->get($p['product_id']);

                    return $row === null ? $p : $p + array_filter([
                        'description' => trim($row->getAttribute('short_description')."\n".$row->getAttribute('description')),
                        'specs' => $row->getAttribute('specs'),
                        'tags' => $row->getAttribute('tags'),
                    ]);
                }, $products);

                // Tampoco sabe la tienda cuáles llevan «+ IVA» (0.98.0).
                $taxed = ProductTax::among($run->workspace->id, $site->id, array_column($products, 'product_id'));
                $products = array_map(fn (array $p) => isset($taxed[$p['product_id']]) ? $p + ['plus_tax' => true] : $p, $products);

                return ['products' => $products, 'currency' => $currency, 'found' => $products !== []] + PlusTax::note($taxed !== []) + FileCatalog::about($run);
            });
    }

    /**
     * Productos con foto (0.27.0, revisión de módulos C3): hasta 3 por respuesta, del catálogo sincronizado. Solo si hay
     * tienda, la IA atiende sola (`AgentRun::$organizing`: no en una sugerencia ni en un seguimiento) y el canal manda
     * imágenes (`ChannelCapabilities::sends('image')`); sin eso, el agente escribe el producto con su enlace como antes.
     * La herramienta no envía: deja los productos en `AgentRun::$productPhotos` y `SalesAgent` los manda después de la
     * respuesta, cada uno con su foto y su pie (`ProductPhotos`).
     *
     * @return list<AiTool>
     */
    private function productPhotos(AgentRun $run): array
    {
        // Por correo no (0.96.0): cada foto sería un correo más. Ahí va el producto con su enlace.
        if ($run->site === null || ! $run->organizing || $run->channel() === Channel::Email) {
            return [];
        }
        if ($run->conversation !== null) {
            $account = ChannelAccount::query()->find($run->conversation->channel_account_id);
            if ($account === null || ! $this->drivers->capabilitiesOf($account)->sends('image')) {
                return [];
            }
        }

        return [new AiTool('send_product_photos',
            'Manda hasta 3 productos como foto, cada uno con su nombre, precio y enlace, justo después de tu respuesta. Úsala cuando la persona quiere ver un producto o elegir entre pocos. En tu respuesta no repitas los enlaces: basta con algo breve como «Te mando las fotos».',
            self::schema(['product_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Los product_id de search_products, hasta 3']]),
            function (array $in) use ($run): array {
                $site = $run->site ?? throw new RuntimeException('No hay una tienda conectada.');
                $ids = array_values(array_unique(array_filter(array_map(fn ($id) => trim((string) $id), (array) ($in['product_ids'] ?? [])), fn ($id) => $id !== '')));
                if ($ids === []) {
                    throw new InvalidArgumentException('Indica los product_id.');
                }
                $already = array_map(fn (array $p) => (string) ($p['id'] ?? ''), $run->productPhotos);
                $room = ProductPhotos::MAX - count($already);
                $wanted = array_slice(array_values(array_diff($ids, $already)), 0, max(0, $room));
                $rows = $wanted === [] ? collect() : Product::query()->where('site_id', $site->id)->whereNull('deleted_at')->where('status', 'publish')
                    ->whereIn('external_id', $wanted)->get(['external_id', 'name', 'price', 'regular_price', 'sale_price', 'stock_status', 'permalink', 'image_url', 'currency', 'product_feed_id', 'plus_tax'])
                    ->keyBy(fn (Product $p) => (string) $p->external_id);
                // Con un catálogo de más de tres días (0.95.0), la foto va sin el precio ni si hay: con su fecha, lo dice el agente.
                $unsure = StaleCatalog::unsure($run);
                $queued = [];
                foreach ($wanted as $id) {
                    $product = $rows->get($id);
                    if ($product instanceof Product) {
                        $photo = ($unsure ? FeedPrices::UNSURE : []) + ProductPhotos::fromCatalog($product);
                        $run->productPhotos[] = $photo;
                        $queued[] = ['product_id' => $id, 'name' => (string) $photo['name'], 'with_photo' => ProductPhotos::image($photo) !== null];
                    }
                }

                return array_filter([
                    'queued' => $queued,
                    'not_found' => array_values(array_diff($wanted, array_column($queued, 'product_id'))) ?: null,
                    'skipped' => count($ids) > count($wanted) ? 'Solo van 3 fotos por respuesta.' : null,
                    'note' => $queued !== [] ? 'Las fotos salen después de tu respuesta, cada una con su nombre'.($unsure ? ' y enlace, sin el precio, que puede haber cambiado.' : ', precio y enlace.') : null,
                ], fn ($v) => $v !== null);
            })];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private static function product(array $p): array
    {
        return [
            'product_id' => (string) ($p['id'] ?? ''),
            'name' => (string) ($p['name'] ?? ''),
            'price' => $p['price'] ?? null,
            'regular_price' => $p['regular_price'] ?? null,
            'sale_price' => ($p['sale_price'] ?? '') !== '' ? $p['sale_price'] : null,
            'stock_status' => $p['stock_status'] ?? null,
            'stock_qty' => $p['stock_qty'] ?? null,
            'url' => $p['url'] ?? null,
            'variations' => array_map(fn ($v) => array_intersect_key((array) $v, array_flip(['id', 'name', 'attributes', 'price', 'stock_status', 'stock_qty'])),
                array_slice((array) ($p['variations'] ?? []), 0, 20)),
        ];
    }

    /**
     * El mismo producto cuando sale de un archivo (0.95.0, `FeedLookup`): cada talla con su enlace, la moneda si no es la de la tienda y, sin dato de
     * existencias, dicho con todas las letras.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private static function fromFile(array $p, string $currency): array
    {
        $stock = fn (array $row): array => array_replace($row, ['stock_status' => $row['stock_status'] ?? self::NO_STOCK_DATA]);

        return $stock(array_replace(self::product($p), ['variations' => array_map(fn ($v): array => $stock((array) $v), (array) ($p['variations'] ?? []))]))
            + (($p['currency'] ?? $currency) !== $currency ? ['currency' => $p['currency']] : []);
    }

    private function getOrderStatus(AgentRun $run): AiTool
    {
        // Con «Comprobar quién es» (0.90.0), los pedidos de quien lo comprobó: ni el número ni el correo bastan. Por correo (0.96.0), igual.
        if ($run->channel() === Channel::Email || ($run->channel() === Channel::Web && $run->identity() !== null)) {
            return $this->ownOrders->tool($run, self::SHIPMENT_HINT);
        }
        // Chat de la web (0.21.0): el visitante no tiene un número verificado; el pedido se busca con el número del pedido
        // y el correo o el teléfono con que se hizo, y la tienda compara como siempre (api-connector.md §6).
        if ($run->channel() === Channel::Web) {
            return new AiTool('get_order_status',
                'Estado de un pedido, por su número y el correo o el teléfono con que se hizo (pídeselos a la persona). Si no coinciden, responde como si el pedido no existiera.'.self::SHIPMENT_HINT,
                self::schema([
                    'order_number' => ['type' => 'string', 'description' => 'Número del pedido, p. ej. 10683'],
                    'email' => ['type' => ['string', 'null'], 'description' => 'Correo con que se hizo el pedido'],
                    'phone' => ['type' => ['string', 'null'], 'description' => 'Teléfono con que se hizo el pedido'],
                ]),
                function (array $in) use ($run): array {
                    $site = $run->site ?? throw new RuntimeException('No hay una tienda conectada.');
                    $number = preg_replace('/[^0-9A-Za-z\-]/', '', (string) ($in['order_number'] ?? '')) ?? '';
                    $email = is_string($in['email'] ?? null) && filter_var(trim($in['email']), FILTER_VALIDATE_EMAIL) !== false ? mb_strtolower(trim($in['email'])) : null;
                    $phone = is_string($in['phone'] ?? null) ? Phone::toE164($in['phone'], strtoupper((string) ($run->workspace->country ?: 'CO'))) : null;
                    if ($number === '' || ($email === null && $phone === null)) {
                        throw new InvalidArgumentException('Pide el número del pedido y el correo o el teléfono con que se hizo.');
                    }
                    try {
                        $data = $this->command->handle($site, 'order.status', array_filter(['number' => $number, 'email' => $email, 'phone' => $phone]), timeout: self::LOOKUP_TIMEOUT);
                    } catch (RuntimeException $e) {
                        return self::orderNotRead($run, $number, $e, 'No encontré ese pedido con esos datos.');
                    }

                    return ['found' => true, 'order_number' => $number] + array_intersect_key($data, array_flip(['status', 'status_label', 'total', 'currency', 'created_at', 'tracking']))
                        + self::payUrl($run, $site->id, $number) + self::shipment($run, $site->id, $number);
                });
        }

        return new AiTool('get_order_status',
            'Estado de un pedido de la persona del chat, por su número. Solo funciona con los pedidos hechos con el número de WhatsApp de este chat.'.self::SHIPMENT_HINT,
            self::schema(['order_number' => ['type' => 'string', 'description' => 'Número del pedido, p. ej. 10683']]),
            function (array $in) use ($run): array {
                $site = $run->site ?? throw new RuntimeException('No hay una tienda conectada.');
                $phone = $run->contact?->phone;
                if ($phone === null || $phone === '') {
                    return ['found' => false, 'message' => 'No puedo verificar pedidos desde este chat.'];
                }
                $number = preg_replace('/[^0-9A-Za-z\-]/', '', (string) ($in['order_number'] ?? '')) ?? '';
                if ($number === '') {
                    throw new InvalidArgumentException('Indica el número del pedido.');
                }
                try {
                    $data = $this->command->handle($site, 'order.status', ['number' => $number, 'phone' => $phone], timeout: self::LOOKUP_TIMEOUT);
                } catch (RuntimeException $e) {
                    return self::orderNotRead($run, $number, $e, 'No encontré ese pedido con el número de este chat.');
                }

                $shipment = self::shipment($run, $site->id, $number);
                OrderChecks::saw($run, $site, $number, $data, $shipment['shipment'] ?? null); // para saber si puede quedar de avisar (0.87.0)

                return ['found' => true, 'order_number' => $number] + array_intersect_key($data, array_flip(['status', 'status_label', 'total', 'currency', 'created_at', 'tracking']))
                    + self::payUrl($run, $site->id, $number) + $shipment;
            });
    }

    /**
     * El pedido no llegó. Solo la tienda puede decir que no existe (`not_found`: también si el teléfono o el correo no
     * coinciden, api-connector.md §6). Si no contestó o falló (0.78.0), decirle eso a quien ya pagó sería falso: no se pudo
     * revisar y sigue una persona.
     *
     * @return array<string, mixed>
     */
    public static function orderNotRead(AgentRun $run, string $number, RuntimeException $e, string $notFound): array
    {
        if ($e instanceof SiteCommandRejected && $e->errorCode === 'not_found') {
            return ['found' => false, 'order_number' => $number, 'message' => $notFound];
        }
        $run->handoffReason ??= 'needs_person';
        $run->handoffSummary ??= __('Pregunta por su pedido :number. La tienda no respondió y la IA no pudo revisarlo.', ['number' => $number]);

        return ['checked' => false, 'order_number' => $number, 'message' => 'La tienda no respondió: no se sabe si el pedido existe ni cómo va. Nunca digas que no lo encontraste. Di que en este momento no pudiste revisar el pedido y que una persona del equipo sigue con la conversación.'];
    }

    /**
     * Pedir que se cancele un pedido o se cambie su dirección de envío (0.48.0, `OrderActions`): al cliente le llega una
     * pregunta con dos botones y la tienda lo hace solo cuando toca «Sí». Solo con los pedidos de la persona del chat (en el chat de
     * la web, si el negocio pide comprobar quién es, 0.90.0) y nunca el pago anticipado, que es del negocio.
     *
     * @return list<AiTool>
     */
    private function requestOrderChange(AgentRun $run): array
    {
        if ($run->channel() === Channel::Web && $run->identity() === null) {
            return [];
        }

        return [new AiTool('request_order_change',
            'Pide cancelar un pedido o cambiar su dirección de envío. Al cliente le llega una pregunta con dos botones y la tienda lo hace solo si toca «Sí»: no le escribas la pregunta otra vez, di en una frase que le enviaste la confirmación. Solo pedidos de la persona de este chat que no se hayan despachado; si la herramienta dice que no se puede, explícale el motivo y ofrece pasar con el equipo.',
            self::schema([
                'order_number' => ['type' => 'string', 'description' => 'Número del pedido, p. ej. 10683'],
                'change' => ['type' => 'string', 'enum' => ['cancel', 'address'], 'description' => 'cancel = cancelar el pedido; address = cambiar la dirección de envío'],
                'address_1' => ['type' => ['string', 'null'], 'description' => 'Con address: calle y número'],
                'address_2' => ['type' => ['string', 'null'], 'description' => 'Con address: apartamento, barrio o referencia'],
                'city' => ['type' => ['string', 'null'], 'description' => 'Con address: ciudad'],
                'state' => ['type' => ['string', 'null'], 'description' => 'Con address: departamento o estado'],
            ]),
            function (array $in) use ($run): array {
                $number = preg_replace('/[^0-9A-Za-z\-]/', '', (string) ($in['order_number'] ?? '')) ?? '';
                $change = (string) ($in['change'] ?? '');
                if ($number === '' || ! in_array($change, ['cancel', 'address'], true)) {
                    throw new InvalidArgumentException('Indica el número del pedido y si es cancelar (cancel) o cambiar la dirección (address).');
                }
                if ($run->contact === null || $run->conversation === null) {
                    return ['asked' => false, 'message' => OrderActions::blockedMessage('no_chat')];
                }
                $order = Order::query()->whereIn('contact_id', ExportContactData::contactIds($run->contact))->where('status', '<>', 'trash')
                    ->where(fn ($q) => $q->where('number', $number)->orWhere('external_id', $number))
                    ->latest('created_at')->first();
                if ($order === null) {
                    return ['asked' => false, 'order_number' => $number, 'message' => 'No encontré ese pedido entre los de esta persona.'];
                }
                $address = $change === 'address' ? array_intersect_key($in, array_flip(['address_1', 'address_2', 'city', 'state'])) : null;
                if ($run->isTest) {
                    $blocked = OrderActions::blocked($order, $run->site, $change);
                    if ($change === 'address' && OrderActions::address((array) $address) === null) {
                        return ['asked' => false, 'message' => 'Pide la dirección completa y la ciudad.'];
                    }

                    return $blocked !== null
                        ? ['asked' => false, 'order_number' => $number, 'message' => OrderActions::blockedMessage($blocked, $run->site)]
                        : ['asked' => true, 'order_number' => $number, 'note' => 'En la prueba no se envía la pregunta al cliente.'];
                }
                try {
                    $this->orderAction->handle($run->conversation, $order, $change, $address, 'ai');
                } catch (OrderActionRefused $e) {
                    return ['asked' => false, 'order_number' => $number, 'message' => $e->getMessage()];
                }

                return ['asked' => true, 'order_number' => $number, 'note' => 'Ya le llegó la pregunta con los botones. La tienda lo hace cuando toque «Sí».'];
            })];
    }

    /**
     * El envío del pedido (0.49.0, `Commerce\Shipping\ShipmentFacts`): solo después de que la tienda confirmó que el pedido
     * es de esta persona.
     *
     * @return array{shipment?: array<string, mixed>}
     */
    public static function shipment(AgentRun $run, string $siteId, string $number): array
    {
        $facts = ShipmentFacts::forOrderNumber($run->workspace->id, $siteId, $number);

        return $facts !== null ? ['shipment' => $facts] : [];
    }

    /**
     * El enlace para pagar un pedido de ese contacto que espera pago (0.23.0, Cobranza; `orders.pay_url` de la 0.16.0):
     * solo del contacto del chat, nunca de otro. Primero por el número que ve el cliente (con un plugin de numeración no es
     * el ID de la tienda, 0.78.0).
     *
     * @return array{pay_url?: string}
     */
    public static function payUrl(AgentRun $run, string $siteId, string $number): array
    {
        if ($run->contact === null) {
            return [];
        }
        $order = Order::query()->where('site_id', $siteId)->where('contact_id', $run->contact->id)
            ->where(fn ($q) => $q->where('number', $number)->orWhere('external_id', $number))
            ->orderByRaw('number = ? desc', [$number])->first(['id', 'is_paid', 'pay_url']);

        return $order !== null && ! $order->is_paid && is_string($order->pay_url) && $order->pay_url !== '' ? ['pay_url' => $order->pay_url] : [];
    }

    /**
     * El enlace para comprar (0.16.0; antes `create_cart_link`): arma el carrito con precios en vivo y devuelve el enlace
     * que lo reconstruye en la tienda, listo para pagar (`CartRestoreLink::forItems`). El despachador lo envuelve en un
     * enlace rastreado y el mensaje queda marcado (`payload.sell`) para seguir si se abrió o se pagó.
     */
    private function createCheckoutLink(AgentRun $run): AiTool
    {
        $rules = (array) ($run->settings->discount_rules ?? []);
        // Dar el cupón tiene su permiso (0.90.0): apagado, el descuento lo está; si antes lo confirma alguien, se pide por `ActionTools::own`.
        $mode = OwnThings::mode($run->settings, OwnThings::COUPON);
        $discount = $mode === OwnThings::OFF ? ' No hay descuentos autorizados.'
            : ' Puede llevar el descuento autorizado: '.trim((string) ($rules['description'] ?? $rules['coupon_code'])).'.'.match ($mode) {
                'customer' => ' Con el descuento, la persona lo confirma con un botón antes de recibir el enlace.',
                'team' => ' Con el descuento, lo autoriza una persona del equipo antes de mandar el enlace: no lo prometas todavía.',
                default => '',
            };

        return new AiTool('create_checkout_link',
            'Arma el carrito con los productos y cantidades y devuelve el enlace para comprar y pagar en la tienda, con los precios en vivo y el subtotal.'.$discount,
            self::schema([
                'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => (object) [
                    'product_id' => ['type' => 'string'], 'variation_id' => ['type' => ['string', 'null']], 'qty' => ['type' => 'integer'],
                ], 'required' => ['product_id', 'variation_id', 'qty'], 'additionalProperties' => false]],
                'apply_discount' => ['type' => 'boolean', 'description' => 'Aplicar el descuento autorizado, si lo hay y la compra cumple sus condiciones'],
            ]),
            function (array $in) use ($run, $rules, $mode): array {
                $site = $run->site ?? throw new RuntimeException('No hay una tienda conectada.');
                $wanted = [];
                foreach (array_slice((array) ($in['items'] ?? []), 0, 20) as $item) {
                    $item = (array) $item;
                    $qty = max(1, min(99, (int) ($item['qty'] ?? 1)));
                    $wanted[] = ['product_id' => (string) ($item['product_id'] ?? ''), 'variation_id' => ($item['variation_id'] ?? null) !== null ? (string) $item['variation_id'] : null, 'qty' => $qty];
                }
                if ($wanted === []) {
                    throw new InvalidArgumentException('El carrito está vacío.');
                }
                $priced = $this->cart->price($site, $wanted);
                if (! $priced['ok']) {
                    return $priced;
                }
                ['lines' => $lines, 'subtotal' => $subtotal] = $priced;
                $coupon = null;
                if (! empty($in['apply_discount']) && ! empty($rules['enabled']) && trim((string) ($rules['coupon_code'] ?? '')) !== ''
                    && (float) $subtotal >= (float) ($rules['min_subtotal'] ?? 0)) {
                    $coupon = trim((string) $rules['coupon_code']);
                }
                $had = $coupon !== null && $mode !== 'alone' && ! $run->isTest ? $this->cart->had($site, $run->contact, $lines, $coupon) : null;
                if ($coupon !== null && $mode !== 'alone' && $had === null) {
                    return $this->actions->own($run, OwnThings::action(OwnThings::COUPON, $mode),
                        CouponRunner::data($site, $lines, $subtotal, $coupon, trim((string) ($rules['description'] ?? $coupon)) ?: $coupon, $site->currency ?: $run->workspace->currency));
                }
                [$cart, $url] = $had ?? $this->cart->create($run->workspace, $site, $run->contact, $lines, $subtotal, $coupon);
                $run->cartId = $cart->id;

                return array_filter(['ok' => true, 'url' => $url, 'items' => $lines, 'subtotal' => $subtotal, 'currency' => $cart->currency,
                    'coupon' => $coupon, 'discount' => $coupon !== null ? ($rules['description'] ?? null) : null,
                    'note' => $coupon !== null ? 'El descuento se aplica al abrir el enlace; el total final lo muestra la tienda.' : null], fn ($v) => $v !== null);
            });
    }

    /**
     * La biblioteca del negocio (M11 «Lo que sabe»). Sin fuentes listas no se ofrece: así el agente de quien no la usa
     * no paga sus instrucciones.
     *
     * @return list<AiTool>
     */
    private function searchKnowledge(AgentRun $run): array
    {
        if (! KnowledgeSource::query()->where('workspace_id', $run->workspace->id)->where('chunks_count', '>', 0)->exists()) {
            return [];
        }

        return [new AiTool('search_knowledge',
            'Busca en la biblioteca del negocio (documentos, preguntas frecuentes y páginas de su web) lo que pregunta la persona y que no está en la ficha. Devuelve los fragmentos más relevantes con su fuente. Si no encuentra, prueba una vez con otras palabras (sinónimos, menos detalles).',
            self::schema(['query' => ['type' => 'string', 'description' => 'Palabras clave de la pregunta, p. ej. «garantía instalación» o «parqueadero sede norte»']]),
            function (array $in) use ($run): array {
                $run->knowledgeSearches++;
                $hits = $this->knowledge->search($run->workspace->id, mb_substr(trim((string) ($in['query'] ?? '')), 0, 200), (int) config('igr-ai.knowledge.results', 4));
                if ($hits === []) {
                    return ['found' => false, 'results' => [],
                        'note' => 'No hay nada sobre esto en la biblioteca. Si no probaste otras palabras, hazlo una vez; si tampoco aparece, '
                            .($run->asksTeam !== null ? 'pregúntaselo al equipo con ask_team.' : 'di que no tienes ese dato y ofrece pasar con una persona.')];
                }
                $run->knowledgeFound = true;
                foreach ($hits as $hit) {
                    $run->knowledgeSources[$hit->sourceId] = $hit->sourceTitle;
                }

                // La página de ayuda (0.91.0): el enlace de lo que es largo y está a la vista.
                $links = array_intersect_key(AnswerLinks::all($run->workspace), array_flip(array_map(fn (KnowledgeHit $h): string => $h->sourceId, $hits)));

                return ['found' => true, 'results' => array_map(fn (KnowledgeHit $h) => ['source' => $h->sourceTitle, 'section' => $h->heading]
                        + (isset($links[$h->sourceId]) ? ['link' => $links[$h->sourceId]] : []) + ['text' => $h->text], $hits),
                    'note' => 'Responde solo con lo que dicen estos fragmentos (las cifras tal cual). Si no responden la pregunta, dilo.'
                        .UnfilledBlanks::note(...array_map(fn (KnowledgeHit $h): string => $h->text, $hits)).AnswerLinks::note($links !== [])];
            })];
    }

    private function getLoyaltyBalance(AgentRun $run): AiTool
    {
        return new AiTool('get_loyalty_balance', 'Puntos y saldo a favor de la persona de este chat (solo los suyos).',
            self::schema([]), function (array $in) use ($run): array {
                $ledger = app(LoyaltyLedger::class);
                if ($run->contact === null || ! $ledger->isActive()) {
                    return ['available' => false, 'message' => 'Este negocio no tiene programa de puntos activo.'];
                }

                $program = LoyaltyProgram::query()->first();
                $points = $ledger->pointsBalance($run->contact->id);

                // El nombre ya va con la cantidad: «1 punto» y no «1 Puntos» (0.59.0).
                return ['available' => true, 'points' => $points, 'wallet' => $ledger->walletBalance($run->contact->id),
                    'points_name' => $program !== null ? PointsName::of($program, $points) : ($points === 1 ? 'punto' : 'puntos'), 'currency' => $run->workspace->currency];
            });
    }

    /**
     * Te avisa y sigue atendiendo (0.14.0): solo con «avísame cuando concrete» encendido y sin «pásame el chat cuando
     * decida comprar». En «Pruébalo en vivo» no avisa a nadie: queda en el turno.
     *
     * @return list<AiTool>
     */
    private function notifyTeam(AgentRun $run): array
    {
        $rules = $run->settings->handoffRules();
        if (empty($rules['notify_sale']) || ! empty($rules['on_sale'])) {
            return [];
        }

        return [new AiTool('notify_team',
            'Avisa al equipo del negocio que el cliente concretó algo, sin dejar la conversación: tú sigues atendiendo. Úsala una vez cuando decida comprar o contratar, cuando deje los datos que hacen falta para el pedido o la entrega, o cuando pida que lo contacten después.',
            self::schema([
                'what' => ['type' => 'string', 'enum' => NotifyTeamFromChat::WHAT, 'description' => 'sale: decidió comprar o contratar; order_details: dejó los datos del pedido o la entrega; callback: pide que lo contacten; other: otra cosa que el equipo debe saber ya'],
                'summary' => ['type' => 'string', 'description' => 'Para el equipo, en 1 a 3 frases: qué quiere, cuánto y qué falta para cerrarlo. Sin correos ni teléfonos.'],
            ]),
            function (array $in) use ($run): array {
                $what = (string) ($in['what'] ?? 'other');
                $summary = trim((string) ($in['summary'] ?? ''));
                $run->teamNotified = in_array($what, NotifyTeamFromChat::WHAT, true) ? $what : 'other';
                if ($run->conversation !== null && ! $run->isTest) {
                    $this->notify->handle($run->workspace, $run->conversation, $run->teamNotified, $summary);
                }

                return ['ok' => true, 'next' => 'Sigue la conversación con normalidad; no digas que avisaste a nadie salvo que el cliente pregunte cuándo lo contactan.'];
            })];
    }

    /**
     * Pasa el chat a una persona (0.8.0): la IA lo decide leyendo la conversación y deja el motivo y un resumen para el
     * equipo (qué quiere el cliente, qué ya se resolvió y qué falta), que queda como nota del chat.
     */
    private function handoff(AgentRun $run): AiTool
    {
        return new AiTool('handoff_to_human',
            'Pasa la conversación a una persona del equipo cuando de verdad hace falta (ver «Cuándo pasas la conversación a una persona»). Deja un resumen para que la persona siga sin volver a preguntar.',
            self::schema([
                'reason' => ['type' => 'string', 'enum' => self::HANDOFF_REASONS, 'description' => 'asked_for_person: pide hablar con alguien; upset: está molesto o reclama; ready_to_buy: ya decidió comprar o contratar y falta cerrarlo con una persona; booked: ya agendó y una persona sigue; needs_person: necesita algo que no puedes resolver (cotización especial, caso particular, negociación); sensitive: tema legal, médico o de dinero delicado'],
                'summary' => ['type' => 'string', 'description' => 'Para el equipo, en 1 a 3 frases: qué quiere el cliente, qué ya le dijiste y qué falta. Sin datos que el cliente no haya escrito.'],
            ]),
            function (array $in) use ($run): array {
                if ($run->saidBye) {
                    $run->saidBye = false;

                    return ['ok' => false, 'note' => 'No se pasó: la persona solo se despidió o dio las gracias, y eso no necesita a nadie. Si en la conversación quedó algo que debe hacer el equipo '
                        .'y todavía no lo sabe, usa otra vez esta herramienta y dilo en summary; si no, termina sin pasarla.'];
                }
                $reason = (string) ($in['reason'] ?? '');
                $run->handoffReason = in_array($reason, self::HANDOFF_REASONS, true) ? $reason : 'needs_person';
                $summary = trim((string) ($in['summary'] ?? ''));
                $run->handoffSummary = $summary !== '' ? mb_substr($summary, 0, 600) : null;

                return ['ok' => true, 'next' => 'Avisa en una frase corta y natural que una persona del equipo sigue con la conversación.'];
            });
    }
}
