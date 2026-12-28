<?php

/*
 * IA de Imagina Growth (docs/inteligencia.md §6, hub/CLAUDE.md §12).
 *
 * Se llama a Claude con el SDK oficial de Anthropic para PHP (anthropic-ai/sdk).
 * La clave y la URL base son propias del hub (IGR_ANTHROPIC_*): nunca se toman
 * las variables ANTHROPIC_* del sistema, que pueden apuntar a otra cuenta o a un
 * proxy ajeno. Sin clave, la IA queda apagada y cada función usa su plantilla
 * sin IA.
 */
$config = [
    'enabled' => (bool) env('IGR_AI_ENABLED', true),
    'api_key' => env('IGR_ANTHROPIC_API_KEY'),
    'base_url' => env('IGR_ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),
    'timeout' => (float) env('IGR_AI_TIMEOUT', 60),
    'max_retries' => (int) env('IGR_AI_MAX_RETRIES', 2),
    // Cuántas peticiones del panel pueden esperar a la IA a la vez (0.84.0, `PanelAi`). Vacío: la mitad de los hilos del servidor web.
    'panel_requests' => env('IGR_AI_PANEL_REQUESTS'),

    // Reintento del lado del servidor en otro modelo si el pedido se rechaza por política.
    'server_fallbacks' => (bool) env('IGR_AI_SERVER_FALLBACKS', true),

    /*
     * Quién paga la IA de los negocios (0.70.0, Plataforma → Ajustes → IA; `Support\AiAccess`):
     * - `mixed`: la plataforma, con su clave y los modelos de estos ajustes; un negocio que quiera otro modelo, otro
     *   proveedor o más esfuerzo conecta su propia clave y ese consumo lo paga él.
     * - `platform`: solo la plataforma; los negocios no pueden conectar su clave.
     * - `own`: la plataforma no paga IA: cada negocio usa la IA con su propia clave.
     * `enabled` sigue siendo el interruptor de todo: apagado, no hay IA ni con la clave del negocio.
     */
    'billing' => env('IGR_AI_BILLING', 'mixed'),

    /*
     * Proveedores para la clave propia de un negocio (`Keys\AiProviders`). Anthropic va con el SDK oficial; OpenAI,
     * Google Gemini y OpenRouter, por su API compatible con Chat Completions. Las URL no se cambian desde el panel.
     */
    /*
     * Lista pública de precios de los modelos (0.71.0, `igr:ai:prices`): la de OpenRouter, sin clave. Con ella se estima
     * lo que gasta un negocio con su clave de OpenAI o Gemini (su API no dice cuánto costó) y funciona la calculadora de
     * Ajustes → IA. Vacía, se apaga: el negocio puede escribir el precio de cada modelo.
     */
    'prices' => ['url' => env('IGR_AI_PRICES_URL', 'https://openrouter.ai/api/v1/models')],

    'providers' => [
        'openai' => ['base_url' => env('IGR_AI_OPENAI_BASE_URL', 'https://api.openai.com/v1')],
        'gemini' => ['base_url' => env('IGR_AI_GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta/openai')],
        'openrouter' => ['base_url' => env('IGR_AI_OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1')],
    ],

    /*
     * Modelos que se pueden elegir en Plataforma → Ajustes → IA (familia Claude 5). Cada uno con los esfuerzos que
     * admite (`output_config.effort`), el que usa si no se dice (`default_effort`) y si tiene el respaldo del lado del
     * servidor cuando se niega por política (`fallbacks`: Claude Haiku 5.5 no lo tiene). Todos deben estar en `pricing`.
     */
    'catalog' => [
        'claude-fable-5-2' => ['efforts' => ['low', 'medium', 'high', 'xhigh', 'max'], 'default_effort' => 'high', 'fallbacks' => true],
        'claude-opus-5-5' => ['efforts' => ['low', 'medium', 'high', 'xhigh', 'max'], 'default_effort' => 'medium', 'fallbacks' => true],
        'claude-sonnet-5-5' => ['efforts' => ['low', 'medium', 'high', 'xhigh', 'max'], 'default_effort' => 'high', 'fallbacks' => true],
        'claude-haiku-5-5' => ['efforts' => ['low', 'medium', 'high', 'xhigh', 'max'], 'default_effort' => 'medium', 'fallbacks' => false],
    ],

    /*
     * Los dos grupos de funciones (inteligencia.md §6.1): el modelo «principal» escribe y razona (análisis, Pregúntale,
     * asistente, copiloto, contenido, agente de ventas, reporte mensual) y el «rápido» clasifica y resume (bandeja,
     * reseñas, resúmenes, leads). Vacíos, cada función usa lo suyo de `features`. Desde el panel (Ajustes → IA), en
     * caliente; `overrides` (solo desde el panel) cambia una función concreta y manda sobre su grupo.
     */
    'tiers' => [
        'main' => ['model' => env('IGR_AI_MODEL_MAIN'), 'effort' => env('IGR_AI_EFFORT_MAIN')],
        'fast' => ['model' => env('IGR_AI_MODEL_FAST'), 'effort' => env('IGR_AI_EFFORT_FAST')],
    ],
    // Se llena al final del archivo con una entrada por función (`IGR_AI_MODEL_<FUNCIÓN>`, `IGR_AI_EFFORT_<FUNCIÓN>`).
    'overrides' => [],

    /*
     * Modelo y esfuerzo por función (inteligencia.md §6.1): análisis, copiloto y agente
     * con Claude Sonnet 5.5; clasificación, moderación y resúmenes cortos con Claude Haiku 5.5.
     * `tier` dice a qué grupo pertenece (el modelo y el esfuerzo del grupo, si se eligieron, mandan).
     */
    'features' => [
        'weekly_analyst' => ['tier' => 'main', 'model' => 'claude-sonnet-5-5', 'effort' => 'medium', 'max_tokens' => 4000],
        'ask_data' => ['tier' => 'main', 'model' => 'claude-sonnet-5-5', 'effort' => 'medium', 'max_tokens' => 4000],
        // «Pregúntale a la IA» en toda la app: conversación con herramienta y salida JSON; esfuerzo bajo (es chat) y margen
        // de tokens para el pensamiento adaptativo (con 4.000 se cortaba y la respuesta quedaba vacía).
        // `cache_ttl` 1h (0.6.0): lo fijo (instrucciones, ficha y herramientas) queda en la caché una hora; las personas
        // escriben con minutos de diferencia y con 5 minutos se volvía a pagar entero.
        'assistant' => ['tier' => 'main', 'model' => 'claude-sonnet-5-5', 'effort' => 'low', 'max_tokens' => 12000, 'cache_ttl' => '1h'],
        'copilot' => ['tier' => 'main', 'model' => 'claude-sonnet-5-5', 'effort' => 'medium', 'max_tokens' => 8000],
        'content' => ['tier' => 'main', 'model' => 'claude-sonnet-5-5', 'effort' => 'low', 'max_tokens' => 4000],
        'sales_agent' => ['tier' => 'main', 'model' => 'claude-sonnet-5-5', 'effort' => 'low', 'max_tokens' => 2000, 'cache_ttl' => '1h'],
        'inbound_classifier' => ['tier' => 'fast', 'model' => 'claude-haiku-5-5', 'effort' => 'low', 'max_tokens' => 512],
        'review_moderator' => ['tier' => 'fast', 'model' => 'claude-haiku-5-5', 'effort' => 'low', 'max_tokens' => 512],
        'profile_summary' => ['tier' => 'fast', 'model' => 'claude-haiku-5-5', 'effort' => 'low', 'max_tokens' => 800],
        'review_summary' => ['tier' => 'fast', 'model' => 'claude-haiku-5-5', 'effort' => 'low', 'max_tokens' => 800],
        'monthly_report' => ['tier' => 'main', 'model' => 'claude-sonnet-5-5', 'effort' => 'low', 'max_tokens' => 2000], // M22
        'lead_qualifier' => ['tier' => 'fast', 'model' => 'claude-haiku-5-5', 'effort' => 'low', 'max_tokens' => 512], // M18, ±20 puntos con motivo
    ],

    // USD por millón de tokens: cache_write = 1,25 × entrada (TTL de 5 minutos), cache_write_1h = 2 × entrada.
    'pricing' => [
        'claude-fable-5-2' => ['input' => 8.00, 'output' => 40.00, 'cache_read' => 0.20, 'cache_write' => 10.00, 'cache_write_1h' => 16.00],
        'claude-opus-5-5' => ['input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00, 'cache_write_1h' => 8.00],
        'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50, 'cache_write_1h' => 4.00],
        'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write' => 0.125, 'cache_write_1h' => 0.20],
    ],

    // Tope mensual de gasto en IA por espacio de trabajo (USD). Los planes (M21) lo cambian en la Fase 5.
    'monthly_budget_usd' => (float) env('IGR_AI_MONTHLY_BUDGET_USD', 25),

    // Validación numérica (inteligencia.md §6.1): enteros sueltos que se permiten sin estar en los hechos.
    'validator' => [
        'free_integers' => [1, 2, 3],
    ],
];

/*
 * Bloque «ARM» de leads (M18): la ficha que se llena desde el chat, los mensajes de
 * seguimiento y sugeridos de «Hoy», y la conclusión del embudo semanal. Funciones
 * económicas: usan el mismo modelo que la calificación de leads.
 */
$economy = $config['features']['lead_qualifier']['model'];
$config['features'] += [
    'lead_brief' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 1500],    // qué necesita, cantidad, ciudad, cuándo, presupuesto y temperatura; y en qué quedó, por qué no compró y los datos de la etapa (0.92.0)
    'lead_followup' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 700],  // seguimiento con IA y mensaje sugerido de «Hoy»
    'lead_funnel' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 600],    // conclusión del embudo de leads del lunes
    'reactivation' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 700],   // nodo «Reactivar con IA»: retomar según la última conversación y las compras
];

/*
 * El agente recuerda y aprende (0.12.0, inteligencia.md §6.9): lo que dijo cada persona (`agent_memory`, después de que
 * la IA conversa) y lo que se aprende cuando el equipo responde en su lugar (`agent_learning`). Económicas: corren fuera
 * de la respuesta, en la cola `ai`.
 */
$config['features'] += [
    'agent_memory' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 900],   // lo que la persona ya dijo y lo pendiente
    'agent_learning' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 500], // una lección cuando el equipo responde distinto
];

/*
 * El agente te pregunta (0.13.0, inteligencia.md §6.10): una vez al día revisa sus conversaciones y le pregunta al dueño
 * lo que no sabe (`agent_questions`). Económica, en la cola `ai`.
 */
$config['features'] += [
    'agent_questions' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 1500], // hasta 3 preguntas para el dueño
];

/*
 * «Lo que más te frena» (0.89.0, docs/diseno/se-mantiene-solo.md §6): de madrugada junta los chats en los que no supo lo mismo y le pone un
 * nombre corto a cada asunto (`agent_frictions`). La cuenta de chats la hace el código. Económica, en la cola `ai`.
 */
$config['features'] += [
    'agent_frictions' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 3000],
];

/*
 * Con qué empieza una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.1): lee el chat y dice qué pidió y cuánto (`quote_items`), nunca un precio.
 * Económica, dentro de la petición del panel y solo cuando una persona abre «Cotizar».
 */
$config['features'] += [
    'quote_items' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 1500],
];

/*
 * El agente ordena lo que sabe (0.14.0, inteligencia.md §6.11): revisa todo su conocimiento junto (ficha, preguntas
 * frecuentes, textos, reglas, instrucciones y los trozos de documentos que tocan los mismos temas) y propone arreglar lo
 * que choca, se repite o está en el lugar equivocado (`agent_knowledge_review`, del grupo principal: razona sobre mucho
 * texto, una vez al día como mucho y solo si algo cambió). Al enseñarle algo, mira si choca con lo que ya sabe
 * (`agent_knowledge_check`, económica).
 */
$config['features'] += [
    'agent_knowledge_review' => ['tier' => 'main', 'model' => 'claude-sonnet-5-5', 'effort' => 'medium', 'max_tokens' => 6000],
    'agent_knowledge_check' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 600],
];

/*
 * «Tu agente aprende» (0.15.0, docs/diseno/enfoque-v3.md §5): en la primera vez lee la web conectada y los chats de
 * WhatsApp y propone la ficha y las preguntas frecuentes (`agent_setup`, del grupo principal: mucho texto, una vez).
 */
$config['features'] += [
    'agent_setup' => ['tier' => 'main', 'model' => 'claude-sonnet-5-5', 'effort' => 'medium', 'max_tokens' => 5000],
];

/*
 * Procedimientos del agente (0.17.0, inteligencia.md §6.14): la IA redacta un procedimiento desde un chat («Convertir en
 * procedimiento») o propone varios desde los chats de las últimas semanas («Sugerir procedimientos desde mis chats»).
 * Razona sobre conversaciones largas: grupo principal. Lo que propone llega en borrador y nunca se activa solo.
 */
$config['features'] += [
    'agent_procedure_draft' => ['tier' => 'main', 'model' => 'claude-sonnet-5-5', 'effort' => 'medium', 'max_tokens' => 4000],
];

/*
 * Topes de los procedimientos: el plan manda si define `agent_procedures` (Entitlements); si no, rigen estos. Los activos
 * van en el índice del system (nombre, cuándo aplica y la condición): `max_active` lo mantiene corto.
 */
$config['procedures'] = [
    'max' => (int) env('IGR_AGENT_PROCEDURES_MAX', 60),
    'max_active' => 30,
    'suggest_days' => 30,     // de qué tan atrás lee chats «Sugerir procedimientos desde mis chats»
    'suggest_chats' => 25,    // cuántos chats como mucho (los de más mensajes del equipo y la IA)
    'suggest_max' => 5,       // cuántas propuestas como mucho por vez
    'chat_messages' => 40,    // mensajes de un chat que lee «Convertir en procedimiento»
];

/*
 * Calidad medible (0.18.0, inteligencia.md §6.15):
 * - `agent_test_judge` juzga cada frase de éxito de un caso de prueba («Debe…» / «No debe…») con su motivo, y
 *   `agent_test_suggest` propone casos desde la ficha, los procedimientos y los temas frecuentes (sin datos de clientes).
 *   Grupo principal: razonan sobre la conversación entera.
 * - `conversation_quality` califica cada chat al cerrarse o al quedar en calma (nota, motivo, resolución, sentimiento,
 *   tema y el mensaje donde se torció) y `conversation_trends` redacta «Qué cambió esta semana» con los hechos ya
 *   calculados. Económicas: corren en la cola `ai`, fuera de la conversación.
 */
$config['features'] += [
    'agent_test_judge' => ['tier' => 'main', 'model' => 'claude-sonnet-5-5', 'effort' => 'low', 'max_tokens' => 1500],
    'agent_test_suggest' => ['tier' => 'main', 'model' => 'claude-sonnet-5-5', 'effort' => 'medium', 'max_tokens' => 4000],
    'conversation_quality' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 600],
    'conversation_trends' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 600],
];

/*
 * Casos de prueba del agente (0.18.0): cuántos casos corren en una corrida (cada uno es una o dos conversaciones simuladas
 * y su juicio), cuántas corridas al día por espacio de trabajo y cuántos casos puede guardar. El gasto va a `ai_usage`
 * como el de cualquier función y respeta el tope mensual.
 */
$config['tests'] = [
    'max_cases' => (int) env('IGR_AGENT_TESTS_PER_RUN', 25),
    'daily_runs' => (int) env('IGR_AGENT_TEST_RUNS_PER_DAY', 20),
    'max_saved' => 100,
    'suggest_max' => 5,
    'chat_messages' => 3,       // cuántos mensajes del cliente toma «Guardar como caso de prueba» de un chat real
];

/*
 * Calificación de los chats (0.18.0): un chat se califica al cerrarse o tras `quiet_hours` sin mensajes nuevos, con al
 * menos un mensaje del cliente y una respuesta. El plan pone su tope con `agent_scores` (Entitlements); si no, rige
 * `monthly_scores`. Los contactos personales (familia, amigos, equipo) nunca se califican.
 */
$config['quality'] = [
    'quiet_hours' => 3,
    'monthly_scores' => (int) env('IGR_AGENT_SCORES_PER_MONTH', 2000),
    'batch' => 50,              // cuántos chats por espacio de trabajo y vuelta de igr:agent:score
    'lookback_days' => 7,       // no califica chats con el último mensaje más viejo que esto
    'transcript_messages' => 40,
    'transcript_chars' => 6000,
    'max_topics' => 60,         // temas vivos que se le muestran a la IA para reutilizar
];

/*
 * Aprendizaje del agente (0.12.0): cuántas lecciones activas van en sus instrucciones, cuántas veces al día por espacio de
 * trabajo se le pregunta a la IA qué aprender y cuántos segundos espera la memoria a que termine la conversación.
 */
$config['learning'] = [
    'max_active' => 40,
    'daily_calls' => 60,
    'memory_delay_seconds' => 45,
    'lesson_delay_seconds' => 90,
    'questions_every_hours' => 24, // cada cuánto revisa sus conversaciones para preguntarle al dueño (0.13.0)
    'organize_every_hours' => 24,  // como mucho cada cuánto ordena lo que sabe, y solo si algo cambió (0.14.0)
    'trainer_daily_calls' => 200,  // mensajes de «Entrenar» que pasan por la IA al día por espacio de trabajo (0.38.0); después, con reglas
];

/*
 * Lo que más frena al agente (0.89.0): cuántos chats sin respuesta lee la IA de una vez y cuántas veces por noche. Los que no alcanza quedan para
 * la noche siguiente. También cuentan en `learning.daily_calls`.
 */
$config['frictions'] = [
    'batch' => 80,
    'batches' => 6,
];

/*
 * Base de conocimiento del agente (0.5.0, modulos.md M11, inteligencia.md §6.8): la ficha va siempre en el system (en
 * caché) y la biblioteca se busca por palabras. Los planes pueden poner su propio tope con `knowledge_sources` y
 * `knowledge_words` (Entitlements); si no, rigen estos.
 */
$config['knowledge'] = [
    'profile_words' => 3000,       // tope de la ficha del negocio
    'max_sources' => (int) env('IGR_KNOWLEDGE_MAX_SOURCES', 200),
    'max_words' => (int) env('IGR_KNOWLEDGE_MAX_WORDS', 300000),
    'max_file_mb' => 10,
    'file_types' => ['pdf', 'docx', 'txt', 'md', 'jpg', 'jpeg', 'png', 'webp'], // las fotos, desde la 0.87.0
    'chunk_words' => ['target' => 300, 'max' => 380, 'min' => 40], // ~400–500 tokens en español
    // Con la búsqueda por significado (0.7.0) los trozos que llegan son los correctos más seguido: bastan 3 (antes 4)
    // y el tope de palabras baja con ellos. Menos texto en cada respuesta = menos tokens.
    'results' => 3,                // trozos que devuelve search_knowledge
    'max_result_words' => 700,     // tope de palabras de la respuesta de la herramienta
    'web_import_pages' => 30,      // páginas por «Importar de mi web»
    'web_timeout' => 10,
    'web_max_bytes' => 3 * 1024 * 1024,
    // Un PDF de muchas páginas u objetos tarda minutos en leerse y ocupa el worker de la IA (0.67.0, seguridad E7): más
    // páginas que esto, o más segundos leyendo, y la fuente falla con «demasiado grande» (pártela en varias).
    'pdf_max_pages' => (int) env('IGR_KNOWLEDGE_PDF_MAX_PAGES', 300),
    'pdf_max_seconds' => (int) env('IGR_KNOWLEDGE_PDF_MAX_SECONDS', 60),
    // Búsqueda por significado (0.7.0): vectores del servicio de ML local (hub/ml, /v1/embed), sin costo por consulta.
    // Se apaga en Plataforma → Ajustes → IA («Búsqueda por significado»); apagada o sin el servicio, busca por palabras.
    'semantic' => (bool) env('IGR_AI_SEMANTIC_SEARCH', true),
    'embedding_model' => env('IGR_ML_EMBED_MODEL', 'sentence-transformers/paraphrase-multilingual-MiniLM-L12-v2'),
    'embed_window_words' => 80,    // el modelo lee ~128 tokens: cada trozo se parte en ventanas y se promedian
    'embed_query_timeout' => 3,    // segundos; si tarda más, esa búsqueda va solo por palabras
    'semantic_candidates' => 8,    // cuántos trae cada búsqueda (palabras y significado) antes de mezclarlas
    'semantic_min_score' => 0.20,  // coseno mínimo de un trozo que solo encontró el significado
    'semantic_spread' => 0.15,     // y no más lejos que esto del mejor
];

/*
 * Atención del agente de la bandeja (0.8.0, inteligencia.md §6.7): cuántos segundos espera después del último mensaje
 * antes de responder (si la persona manda varios seguidos, contesta una vez a todos, como alguien que lee y luego
 * escribe), y cuántos minutos puede esperar como mucho a que alguien del equipo responda.
 */
$config['agent'] = [
    'debounce_seconds' => (int) env('IGR_AGENT_DEBOUNCE_SECONDS', 5),
    'max_wait_minutes' => 120,
    // «La IA no respondió» (0.16.0): pasado este tiempo sin respuesta en modo automático, la bandeja dice por qué.
    'no_reply_seconds' => 45,
    // Y pasado este, un aviso al equipo (`conversation.no_reply`, una vez por mensaje); 0 lo apaga.
    'no_reply_notice_seconds' => (int) env('IGR_AGENT_NO_REPLY_NOTICE_SECONDS', 90),
    // Cuántas veces le contesta la IA a un mismo chat en 24 horas (0.96.2); después sigue una persona. 0 lo apaga.
    'replies_per_day' => (int) env('IGR_AGENT_REPLIES_PER_DAY', 60),
    // Los correos (0.96.0, `MailTraffic`): cuánto espera por si llega otro (más si es largo o trae varios archivos), cuántos le contesta a una
    // misma persona y desde cuándo una respuesta fue demasiado rápida para ser de alguien.
    'mail' => ['wait_seconds' => 90, 'long_wait_seconds' => 300, 'long_letters' => 1500, 'per_hour' => 4, 'per_day' => 12, 'echo_seconds' => 30],
];

/*
 * Escucha y ve (0.16.0, inteligencia.md §6.13): las notas de voz se transcriben y las fotos y los PDF se describen con la
 * visión de Claude (`media_vision`, económica) para que el agente, el clasificador y la memoria los lean como texto.
 *
 * - `transcription.provider`: `local` (servicio de ML de este servidor, faster-whisper en CPU), `api` (un servicio
 *   compatible con `/audio/transcriptions`: URL base, clave y modelo) u `off`. Se elige en Plataforma → Ajustes → IA.
 * - `vision`: describir fotos y PDF con la IA del hub (gasta del tope mensual de cada espacio de trabajo).
 * - Límites: duración y peso de un audio, peso de una imagen o un PDF y un tope diario por espacio de trabajo de cada cosa.
 * - `wait_seconds`: cuánto espera el agente a que llegue la transcripción o la descripción antes de responder sin ella.
 */
$config['features'] += [
    'media_vision' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 700],  // qué hay en una foto o un PDF (y lo visible de un comprobante)
];
$config['media'] = [
    'transcription' => [
        'provider' => env('IGR_AI_TRANSCRIPTION', 'off'),
        'local_model' => env('IGR_ML_WHISPER_MODEL', 'base'),
        'api_url' => env('IGR_AI_TRANSCRIPTION_URL'),
        'api_key' => env('IGR_AI_TRANSCRIPTION_KEY'),
        'api_model' => env('IGR_AI_TRANSCRIPTION_MODEL', 'whisper-1'),
        'language' => 'es',
        'timeout' => 120,
    ],
    'vision' => (bool) env('IGR_AI_MEDIA_VISION', true),
    'max_audio_seconds' => (int) env('IGR_AI_VOICE_MAX_SECONDS', 300),
    'max_audio_bytes' => 16 * 1024 * 1024,
    'max_image_bytes' => 5 * 1024 * 1024,   // tope de Anthropic por imagen
    'max_pdf_bytes' => 10 * 1024 * 1024,
    'max_pdf_pages' => 10,
    'daily_limit' => (int) env('IGR_AI_MEDIA_DAILY_LIMIT', 300), // por espacio de trabajo y día, de cada cosa
    'wait_seconds' => 60,
    'poll_seconds' => 5,
];

/*
 * Bandeja y perfil premium (0.19.0, inteligencia.md §6.16), las tres económicas y solo cuando alguien las pide o abre el
 * chat: «Mejorar» lo que escribe el equipo (`inbox_rewrite`: más cercano, más corto o corregido, sin cifras ni enlaces
 * nuevos), el resumen de dos líneas al abrir un chat largo o retomado (`inbox_recap`) y los datos del contacto que se
 * proponen desde el chat y las notas de voz (`contact_fields`: nada se guarda sin «Guardar»).
 */
$config['features'] += [
    'inbox_rewrite' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 700],
    'inbox_recap' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 300],
    'contact_fields' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 500],
];

/*
 * Cuándo se resume un chat al abrirlo (0.19.0): desde cierta cantidad de mensajes, o si el cliente volvió a escribir
 * después de horas sin hablar. El resumen se guarda en caché por chat y último mensaje.
 */
$config['inbox_recap'] = [
    'min_messages' => 30,
    'resume_hours' => 6,
    'resume_min_messages' => 10,
];

/*
 * Acciones propias del agente (0.22.0, docs/diseno/acciones-revisor.md, inteligencia.md §6.17): llamadas HTTP a los
 * sistemas del negocio. Tope de acciones por espacio de trabajo (el plan manda con `agent_actions`), tiempo máximo de cada
 * llamada, tamaño máximo de la respuesta, ejecuciones por día y espacio de trabajo y por conversación y hora, cuánto
 * espera una confirmación del cliente y cuántas pruebas por hora se pueden hacer desde el estudio.
 */
$config['actions'] = [
    'max_per_workspace' => (int) env('IGR_AGENT_ACTIONS_MAX', 20),
    'timeout_seconds' => 8,
    'max_response_bytes' => 256 * 1024,
    'daily_limit' => (int) env('IGR_AGENT_ACTIONS_DAILY_LIMIT', 2000),
    'per_conversation_hour' => 10,
    'lookups_per_conversation_hour' => 60,   // las que contestan con una copia, como buscar en una hoja (0.90.0)
    'confirm_minutes' => 30,
    'tests_per_hour' => 20,
];

/*
 * Otras apps por su enlace (0.90.0, docs/diseno/conexiones-abiertas.md §4): cuántas se conectan y cuántas herramientas se prenden entre todas
 * (con más, el agente se confunde y cada respuesta cuesta más), el plazo de cada uso **con todo** (saludar, pedir y leer), los topes de lo que se
 * lee de ellas, cuánto de su respuesta le llega a la IA, cada cuánto se revisa que sigan iguales y cuánto se espera un turno cuando ya la está
 * usando otra respuesta (`AppSlots`: una app lenta no ocupa todos los procesos de la IA en vivo).
 */
$config['apps'] = [
    'max_per_workspace' => (int) env('IGR_AGENT_APPS_MAX', 10),
    'max_tools_on' => (int) env('IGR_AGENT_APPS_TOOLS_MAX', 15),
    'timeout_seconds' => 15,
    'max_call_bytes' => 512 * 1024,
    'max_list_bytes' => 2 * 1024 * 1024,
    'max_tools' => 500,
    'max_answer_bytes' => 8 * 1024,
    'check_hours' => 24,
    'wait_seconds' => 3,
    'checks_per_hour' => 30,
];

/*
 * Varios agentes por función (0.23.0, docs/diseno/varios-agentes.md, inteligencia.md §6.18): de qué habla el cliente
 * para las reglas de «A quién va cada chat» con tema (`agent_routing`, económica, salida estructurada, en caché 10 min) y
 * el techo de agentes además del principal (el plan manda con `ai_agents`; sin plan, este techo).
 */
$config['features'] += [
    'agent_routing' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 200],
];
$config['agents'] = [
    'max' => (int) env('IGR_AGENTS_MAX', 10),
];

/*
 * «Entrenar» (0.38.0, inteligencia.md §6.20): el chat donde una persona del equipo le enseña al agente y lo corrige. Con
 * cada mensaje entiende lo que le dicen y propone dónde guardarlo (`agent_trainer`, del grupo principal: razona sobre todo
 * lo que sabe para no repetir ni contradecir; salida estructurada).
 */
$config['features'] += [
    'agent_trainer' => ['tier' => 'main', 'model' => 'claude-sonnet-5-5', 'effort' => 'low', 'max_tokens' => 3000],
];

/*
 * «Comentarios» (0.53.0, modulos.md M11): el borrador de la respuesta a un comentario de Instagram, Facebook o LinkedIn, en
 * público o por privado (`comment_reply`, económica; solo cuando alguien lo pide). Desde la 0.86.0, con la voz de las redes y
 * lo mismo que sabe el agente: cifras y enlaces, solo los del negocio; los del comentario no.
 */
$config['features'] += [
    'comment_reply' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 700],
];

/*
 * La IA responde los comentarios (0.65.0, modulos.md M11): entiende qué quiere quien comentó y escribe la respuesta pública y
 * el mensaje privado en una sola llamada (`comment_auto`, económica, salida estructurada). Desde la 0.86.0, con la voz de las
 * redes y lo mismo que sabe el agente (docs/diseno/comentarios-ia.md); también es la de «Pruébala».
 */
$config['features'] += [
    'comment_auto' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 1400],
];

/*
 * Reseñas (0.56.0, modulos.md M15): «Sugerir respuesta» a una reseña (`review_reply`) y «Pulir con IA» una pregunta y su
 * respuesta para la ficha del producto (`qa_polish`). Económicas y solo cuando alguien lo pide; cifras solo las de los
 * hechos y nunca promesas de devoluciones, descuentos ni regalos.
 */
$config['features'] += [
    'review_reply' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 400],
    'qa_polish' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 700],
];

/*
 * Acciones del chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.6): entiende lo que respondió la persona cuando no
 * se entiende por reglas (`chat_task_reader`, económica, salida estructurada). Devuelve datos, no texto; cada fecha y cada
 * opción se revisan contra la agenda o la pregunta.
 */
$config['features'] += [
    'chat_task_reader' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 300],
];

/*
 * Cerrar un chat con un resultado (0.88.0, docs/diseno/equipo-en-orden.md §4): si los datos no dicen cómo terminó, lee el chat y propone
 * uno de la lista del negocio (`close_outcome`, económica, salida estructurada con esa lista). Una vez por último mensaje.
 */
$config['features'] += [
    'close_outcome' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 200],
];

/*
 * Casos (0.91.0, docs/diseno/casos-pqr-ayuda.md §2): al abrir uno desde un chat, de qué es y qué pasó (`case_intake`); al responderlo, la
 * respuesta con lo que ya decidió el equipo (`case_answer`). Económicas, solo cuando alguien abre esa ventana y una vez por mensaje o por paso.
 */
$config['features'] += [
    'case_intake' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 600],
    'case_answer' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 700],
];

/*
 * «Si el cliente dice…» (0.93.0, docs/diseno/reglas-y-ritmo.md §3): cuáles de las ideas del negocio dice el cliente en lo que acaba de
 * escribir (`chat_says`, económica, salida estructurada con las palabras del cliente en las que se apoya; el código comprueba que estén).
 * Una pregunta por mensaje con todas las ideas juntas, y solo si hay alguna en uso. También revisa una vez si una idea es delicada.
 */
$config['features'] += [
    'chat_says' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 500],
];

/*
 * «Muchos escriben por lo mismo» (0.93.0, docs/diseno/reglas-y-ritmo.md §4): solo le pone nombre a lo que tienen en común varios mensajes de la
 * última hora (`chat_incidents`, económica, salida estructurada), una vez por problema y nunca por chat. La cuenta la hace el código.
 */
$config['features'] += [
    'chat_incidents' => ['tier' => 'fast', 'model' => $economy, 'effort' => 'low', 'max_tokens' => 200],
];

foreach (array_keys($config['features']) as $feature) {
    $env = strtoupper($feature);
    $config['overrides'][$feature] = ['model' => env("IGR_AI_MODEL_{$env}"), 'effort' => env("IGR_AI_EFFORT_{$env}")];
}

return $config;
