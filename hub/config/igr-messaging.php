<?php

/*
 * Canales de mensajería (M07, hub/CLAUDE.md §8). Las credenciales de la
 * plataforma (SES, app de Meta) van en Plataforma → Ajustes (F17; el .env es el respaldo); las de cada cliente, cifradas en
 * channel_accounts.config. Lo marcado [verificar] necesita una cuenta real.
 */
return [
    'ses' => [
        // Cuenta de SES de la plataforma: cada espacio de trabajo verifica su propio dominio.
        'region' => env('IGR_SES_REGION', env('AWS_DEFAULT_REGION', 'us-east-1')),
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'configuration_set' => env('IGR_SES_CONFIGURATION_SET', 'igr-events'), // [verificar] con eventos hacia SNS
        'sns_topic_arn' => env('IGR_SES_SNS_TOPIC_ARN'),
        'rate_per_second' => (int) env('IGR_SES_RATE', 14),
    ],
    // Registro de exclusión RNE (Colombia) y REPEP (México) en Ajustes → Supresión (0.67.0, seguridad E13): lo que pesa el
    // archivo (lo que deja subir el servidor, infra/config/php), cuántos números se leen como mucho y por cuánto tiempo
    // (por debajo del tiempo máximo de PHP; lo que no alcanza se importa en otro archivo).
    'suppression' => [
        'registry_max_mb' => (int) env('IGR_SUPPRESSION_REGISTRY_MAX_MB', 20),
        'registry_max_rows' => (int) env('IGR_SUPPRESSION_REGISTRY_MAX_ROWS', 2000000),
        'registry_max_seconds' => (int) env('IGR_SUPPRESSION_REGISTRY_MAX_SECONDS', 40),
    ],
    'meta' => [
        'graph_url' => env('IGR_META_GRAPH_URL', 'https://graph.facebook.com'),
        'graph_version' => env('IGR_META_GRAPH_VERSION', 'v27.0'),          // https://developers.facebook.com/docs/graph-api/changelog
        'app_id' => env('IGR_META_APP_ID'),                                    // app de Meta de tipo Business (proveedor de tecnología), docs/guia-apps-oauth.md
        'app_secret' => env('IGR_META_APP_SECRET'),
        'embedded_signup_config_id' => env('IGR_META_ES_CONFIG_ID'),           // config/igr-connections.php
        'webhook_verify_token' => env('IGR_META_WEBHOOK_VERIFY_TOKEN'),
        'rate_per_second' => (int) env('IGR_META_RATE', 50),
        // Ventana gratis de los anuncios de clic a WhatsApp (0.45.0, `Messaging\Support\AdFreeWindow`): si el negocio
        // responde dentro de las 24 h a quien llegó de un anuncio, Meta no cobra los mensajes por estas horas desde esa
        // respuesta. Son 7 días desde la 0.73.0 (antes 72 h), como dice su página de precios:
        // https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing
        'free_entry_hours' => (int) env('IGR_META_FREE_ENTRY_HOURS', 168),
        // El dueño cambió de celular o reinstaló WhatsApp Business (0.75.0, `Actions\ReconnectWhatsAppFromMeta`): Meta dice
        // que vuelve solo en unos minutos y no da un plazo máximo. Mientras tanto los envíos esperan.
        'reconnect' => [
            'retry_minutes' => 5,   // cada cuánto se vuelve a mirar un envío que espera
            'alert_hours' => 6,     // a las cuántas horas se le avisa al dueño
            'hold_hours' => 24,     // después los envíos dejan de esperar: ya no sirve mandarlos
        ],
        // Llamadas de WhatsApp (0.35.0, docs/diseno/llamadas-whatsapp.md): solo por la API oficial, una persona contesta
        // desde la bandeja, sin grabación, sin transcripción y sin IA por voz. Apagado: no se ofrece nada de llamadas.
        // Se enciende en Plataforma → Ajustes → Meta («Llamadas de WhatsApp (en prueba)»; respaldo IGR_WHATSAPP_CALLS).
        'calls' => [
            'enabled' => (bool) env('IGR_WHATSAPP_CALLS', false),
            'ring_assignee_seconds' => 15,   // primero suena a quien tiene el chat; después, a todos los disponibles
            'ring_timeout_seconds' => 45,    // Meta corta a los 30–60 s sin contestar: rechazamos antes
            'offer_ttl_seconds' => 120,      // la oferta SDP vive cifrada en la caché, nunca en MariaDB
            // Devolver la llamada (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2): las reglas de Meta del permiso.
            'outbound_timeout_seconds' => 75, // Meta deja sonar unos 60 s; si no avisa, el hub cuelga
            'permission' => [
                'temporary_days' => 7,       // el permiso temporal dura 7 días (168 h)
                'unanswered_revoke' => 4,    // 4 llamadas seguidas sin contestar o rechazadas lo quitan
                'connected_per_day' => 100,  // hasta 100 llamadas conectadas cada 24 h por número
                'requests_per_day' => 1,     // «¿Te podemos llamar?»: 1 cada 24 h por persona…
                'requests_per_week' => 2,    // …y 2 cada 7 días (se reinician con una llamada conectada)
            ],
            // Lo que cobra Meta por minuto (pulsos de 6 s) según el país del número llamado; las entrantes son gratis.
            // **[verificar]**: valores de referencia en USD del primer tramo de volumen. Cópialos de la tabla oficial
            // (CSV de USD, COP o MXN) antes de mostrarlos como algo más que un estimado. La pantalla dice «unos $X por
            // minuto (estimado)» con la fuente.
            'rates' => [
                'currency' => 'USD',
                'verified' => false,
                'source' => 'https://developers.facebook.com/documentation/business-messaging/whatsapp/calling/pricing/',
                'per_minute' => [
                    'CO' => 0.008,
                    'MX' => 0.014,
                    'VE' => 0.03,
                    'US' => 0.01,
                    'other' => 0.03,
                ],
            ],
        ],
    ],
    // Conexiones no oficiales de WhatsApp (Zender e Imagina Whats, cumplimiento.md §5.2). Apagado, no se ofrecen ni se
    // pueden conectar números nuevos por esa vía; los que ya están conectados siguen funcionando. Plataforma → Ajustes →
    // Meta («Ofrecer WhatsApp no oficial»); respaldo IGR_UNOFFICIAL_WHATSAPP.
    'unofficial_whatsapp' => (bool) env('IGR_UNOFFICIAL_WHATSAPP', true),
    'zender' => [
        // Tope fijo de la plataforma (cumplimiento.md §5.2): el cliente no lo puede subir.
        'hourly_cap' => 30,
        'daily_cap' => 200,
    ],
    // Imagina Whats (WhatsApp Web por API REST v1 y webhooks firmados): la misma regla que Zender, porque también es una
    // conexión no oficial (cumplimiento.md §5.2). Cada cliente pega su clave de API; la URL es la de la plataforma.
    'imagina_whats' => [
        'url' => env('IGR_IMAGINA_WHATS_URL', 'https://whats.imagina.cloud'),
        'hourly_cap' => 30,
        'daily_cap' => 200,
        // Permisos mínimos de la clave: probar la conexión, ver y usar el número, leer estados y registrar el webhook.
        'abilities' => ['account.view', 'wa.send', 'wa.read', 'wa.accounts.view', 'webhooks.view', 'webhooks.manage'],
        // Permisos opcionales (0.36.4): sin ellos se conecta igual. `contacts.view` deja leer el nombre con el que el
        // negocio guardó a cada persona en sus contactos de WhatsApp (ImaginaWhatsContactNames). Van en la autorización.
        // `wa.accounts.manage` (0.77.0) deja volver a vincular el número desde aquí con el QR o el código.
        'optional_abilities' => ['contacts.view', 'wa.accounts.manage'],
        // Minutos desde que lo escribieron para que un mensaje entre sin despertar a la IA ni a las automatizaciones (0.77.0).
        'old_after_minutes' => 60,
        // Eventos del webhook que escucha el hub.
        'events' => ['wa.message.received', 'wa.message.sent', 'wa.message.delivered', 'wa.message.read', 'wa.message.failed', 'wa.message.canceled', 'contact.unsubscribed'],
        'timeout' => 20,
        // Conectar sin copiar la clave (0.34.0, revisión de módulos A14; modulos.md M07): autorización OAuth 2.1 con PKCE
        // en Imagina Whats. El hub es un cliente público (sin secreto): solo el ID que Imagina Whats le dio. Sin él, el
        // panel solo ofrece pegar la clave. La vuelta es {APP_URL}/oauth/imagina-whats/callback.
        'oauth' => [
            'client_id' => env('IGR_IMAGINA_WHATS_CLIENT_ID'),
            'authorize_path' => '/oauth/authorize',
            'token_path' => '/oauth/token',
            // Minutos que la clave recién autorizada espera a que el dueño elija el número.
            'grant_minutes' => 15,
        ],
    ],
    'twilio' => [
        'api_url' => env('IGR_TWILIO_API_URL', 'https://api.twilio.com'),
        'rate_per_second' => 10,
    ],
    'smtp' => ['rate_per_second' => 5],
    // 0.58.0 SMS: Infobip y BulkGate con la cuenta propia de cada cliente (modulos.md M07). La URL base de Infobip es la
    // de cada cuenta (`xxxxx.api.infobip.com`, https://www.infobip.com/docs/essentials/api-essentials/base-url); la de
    // BulkGate es fija (https://www.bulkgate.com/en/docs/advanced-api/advanced-transactional/2.0/).
    'infobip' => [
        'rate_per_second' => 10,
        'timeout' => 15,
    ],
    'bulkgate' => [
        'api_url' => env('IGR_BULKGATE_API_URL', 'https://portal.bulkgate.com'),
        'rate_per_second' => 10,
        'timeout' => 15,
    ],
    // 0.58.0 correo: la cuenta propia del cliente en Brevo, Mailgun, Postmark, Resend o SendGrid (modulos.md M07). Sin
    // costo estimado: cada cliente paga su plan allá. Los envíos y los avisos van por las APIs de abajo.
    'email_api' => [
        // Segundos de espera de cada llamada a la API del proveedor.
        'timeout' => (int) env('IGR_EMAIL_API_TIMEOUT', 15),
        // El rastreo de aperturas del proveedor queda encendido (el hub no tiene píxel propio); el de clics, siempre
        // apagado (el hub reescribe los enlaces). Con false, no llegan aperturas de estos proveedores.
        'provider_opens' => (bool) env('IGR_EMAIL_API_PROVIDER_OPENS', true),
        'brevo' => ['api_url' => 'https://api.brevo.com/v3', 'rate_per_second' => 10],
        'mailgun' => ['api_url' => ['us' => 'https://api.mailgun.net', 'eu' => 'https://api.eu.mailgun.net'], 'rate_per_second' => 10],
        'postmark' => ['api_url' => 'https://api.postmarkapp.com', 'rate_per_second' => 10],
        // Resend deja 10 peticiones por segundo por equipo de fábrica (resend.com/docs/api-reference/rate-limit).
        'resend' => ['api_url' => 'https://api.resend.com', 'rate_per_second' => 5],
        'sendgrid' => ['api_url' => ['us' => 'https://api.sendgrid.com', 'eu' => 'https://api.eu.sendgrid.com'], 'rate_per_second' => 10],
    ],
    // El correo que entra (0.96.0, docs/diseno/correo-que-entra.md §6; Plataforma → Ajustes → Correo que entra).
    'inbound_mail' => [
        // El dominio de las direcciones a las que los negocios reenvían el suyo, con su MX hacia quien lo recibe. Sin él nadie puede crear una.
        'domain' => env('IGR_INBOUND_MAIL_DOMAIN'),
        // Quién lo recibe: `amazon` (SES, con la llave de siempre) o `door` (otro servicio que nos entrega el correo entero, como Cloudflare).
        'via' => env('IGR_INBOUND_MAIL_VIA', 'amazon'),
        // La región de Amazon donde se recibe, si no es la misma con la que se envía: no todas reciben.
        'region' => env('IGR_INBOUND_MAIL_REGION'),
        // Con un servicio que solo recibe en una dirección fija («entra+tu-negocio-7k2m@…»), lo de antes del «+».
        'alias' => env('IGR_INBOUND_MAIL_ALIAS'),
        // La otra puerta: su clave (va en la dirección) y con qué se firma cada correo. Las crea el panel.
        'door_key' => env('IGR_INBOUND_MAIL_DOOR_KEY'),
        'door_secret' => env('IGR_INBOUND_MAIL_DOOR_SECRET'),
        // Lo que anota la app al preparar Amazon (`Reception::remember`): el tema de avisos, dónde quedan los correos y para qué dominio ya funciona.
        'topic_arn' => null,
        'bucket' => null,
        'ready_for' => null,
        // Cuántos correos de una misma persona entran al chat en una hora; los demás van a «Otros correos». También frena a dos máquinas que se contestan.
        'per_hour' => (int) env('IGR_INBOUND_MAIL_PER_HOUR', 20),
    ],
    // Una cuenta con problemas (0.77.0, `ChannelHealth`): cada cuántos minutos sale un mensaje de prueba, cada cuántos vuelven a
    // intentar los demás y cuántas horas se guarda un mensaje automático antes de darlo por perdido.
    'health' => ['probe_minutes' => 5, 'retry_minutes' => 15, 'hold_hours' => 24],
    // Un mensaje con más de estos minutos en `sending` se da por trabado (F9, igr:messages:stuck cada 5 min).
    'stuck_sending_minutes' => (int) env('IGR_MESSAGES_STUCK_MINUTES', 15),
    // Calentamiento de un dominio nuevo: tope diario por día desde que se verificó (después, sin tope).
    'warmup' => [50, 100, 250, 500, 1000, 2500, 5000, 10000, 20000, 40000],
    // Dominio de los enlaces rastreados, la baja y las preferencias (go.growth.imagina.cloud o el del cliente).
    'links_url' => env('IGR_LINKS_URL', env('IGR_APP_URL', env('APP_URL', 'http://localhost'))),
    // Un enlace rastreado (`/c/…`) salta directo solo a un destino registrado (0.67.0, seguridad E12): los sitios
    // conectados del negocio, sus dominios propios, la plataforma y estos servicios conocidos (y sus subdominios).
    // A cualquier otro destino, primero una página que dice a qué sitio lleva. Separados por coma en la variable.
    'links_trusted_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('IGR_LINKS_TRUSTED_HOSTS',
        'wa.me,whatsapp.com,instagram.com,facebook.com,fb.me,m.me,messenger.com,tiktok.com,youtube.com,youtu.be,x.com,linkedin.com,'
        .'maps.google.com,maps.app.goo.gl,g.page,mercadolibre.com.co,mercadolibre.com.mx,mercadolibre.com.ve,mercadopago.com.co,'
        .'mercadopago.com.mx,link.mercadopago.com.co,link.mercadopago.com.mx,checkout.wompi.co,checkout.bold.co,payco.link,'
        .'checkout.payulatam.com,paypal.com,buy.stripe.com,calendly.com'))))),
    // Cuánto espera un entrante a que termine de entrar el anterior de la misma persona (0.75.0, `InboundHandler::inTurn`).
    'inbound_turn_seconds' => 8,
    // Frases claras de baja en WhatsApp y SMS (`OptOutWords`), ya normalizadas (minúsculas, sin tildes ni signos). Las de
    // tres palabras o más también cuentan dentro de un mensaje corto («hola, quiero darme de baja»).
    'unsubscribe_keywords' => [
        'baja', 'la baja', 'de baja', 'quiero la baja', 'darme de baja', 'quiero darme de baja', 'dame de baja', 'deme de baja', 'denme de baja',
        'me den de baja', 'me des de baja', 'me de de baja', 'baja de la lista', 'baja de promociones', 'baja de los mensajes',
        'stop', 'stop promociones', 'stop promotions', 'unsubscribe', 'desuscribir', 'desuscribirme', 'desuscribeme', 'desuscribanme',
        'cancelar suscripcion', 'cancelar la suscripcion', 'detener promociones', 'no recibir promociones',
        'no mas mensajes', 'no mas promociones', 'no mas publicidad', 'no quiero mas mensajes', 'no quiero mas promociones', 'no quiero mas publicidad',
        'no quiero recibir mas mensajes', 'no quiero recibir mas promociones', 'no quiero recibir mensajes', 'no quiero recibir promociones',
        'no quiero recibir publicidad', 'no quiero que me escriban', 'no deseo recibir mas mensajes', 'no deseo recibir promociones',
        'no me escriban', 'no me escriba', 'no me escribas', 'no me envien mas', 'no me envie mas', 'no me envies mas', 'no me manden mas', 'no me mande mas', 'no me mandes mas',
        'no me envien mensajes', 'no me envien promociones', 'no me envien publicidad', 'no me manden mensajes', 'no me manden promociones', 'no me manden publicidad',
        'dejen de escribirme', 'deja de escribirme', 'dejen de enviarme mensajes', 'dejen de mandarme mensajes', 'dejar de recibir mensajes', 'dejar de recibir promociones',
        // Como se dice por correo (0.96.0).
        'no mas correos', 'no quiero mas correos', 'no quiero recibir correos', 'no quiero recibir mas correos', 'no deseo recibir correos', 'no deseo recibir mas correos',
        'no me envien correos', 'no me manden correos', 'dejen de enviarme correos', 'dejen de mandarme correos', 'dejar de recibir correos',
    ],
    // Las dudosas (0.75.0): no dan de baja. Si lo último que se le mandó fue una promoción, la IA pregunta y el equipo ve una nota.
    'unsubscribe_doubtful' => [
        'no mas', 'ya no mas', 'ya no', 'para', 'pare', 'paren', 'parar', 'basta', 'salir', 'cancelar', 'cancela', 'cancelen', 'cancelar mi suscripcion',
        'eliminar', 'eliminarme', 'eliminame', 'eliminenme', 'borrar', 'borrarme', 'borrame', 'borrenme', 'quitarme', 'quitame', 'quitenme',
    ],
    // Costo estimado por mensaje en USD (F11; se muestra en la moneda del espacio de trabajo con las tasas del día).
    // WhatsApp usa `wa_rates` (WaRateCard). Correo: SES cobra USD 0,10 por 1.000 (https://aws.amazon.com/ses/pricing/,
    // 20 nov 2026). SMS: Twilio por segmento (se estima uno por mensaje; https://www.twilio.com/en-us/sms/pricing/co,
    // /mx y /ve, noviembre de 2026; `default` para los demás países).
    'costs' => [
        'email_usd' => 0.0001,
        'sms_usd' => ['CO' => 0.0592, 'MX' => 0.1819, 'VE' => 0.2257, 'default' => 0.0592],
        // 0.58.0 SMS: tarifa de lista por mensaje de una parte y país (`SmsRates`; sin tabla, la de Twilio de arriba).
        // `default` = México, como referencia para los demás países **[verificar]**: cada proveedor cobra por país y red.
        'sms_usd_by_provider' => [
            // Infobip, precio en USD de https://www.infobip.com/sms/pricing (consultado el 15 dic 2026; varía por red y
            // descuentos).
            'infobip' => ['CO' => 0.00386, 'MX' => 0.08052, 'VE' => 0.09665, 'default' => 0.08052],
            // BulkGate, precio «desde» en EUR sin IVA de https://www.bulkgate.com/en/pricing/sms/{co,mx,ve}/ (15 dic
            // 2026; CO €0,0023, MX €0,005, VE €0,1355) pasado a USD con 1,073 (la relación EUR/USD de la página de
            // Infobip del mismo día) **[verificar]**. BulkGate cobra en créditos: el `price` de sus reportes no se usa.
            'bulkgate' => ['CO' => 0.00247, 'MX' => 0.00537, 'VE' => 0.14539, 'default' => 0.00537],
        ],
    ],
];
