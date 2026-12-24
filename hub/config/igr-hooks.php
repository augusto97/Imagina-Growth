<?php

/*
 * Avisos entrantes de los proveedores (webhooks) y su defensa (0.67.0, auditoría de seguridad C2 y C3;
 * `App\Support\Http\WebhookGuard`). La firma o el token se revisan **antes** de gastar cualquier límite: un aviso bueno
 * nunca queda bloqueado por la basura que otro mande a la misma ruta.
 */
return [

    // Peticiones con firma o token malos por minuto desde una misma red (`ClientIp`: IPv4 o IPv6 /64). Pasado el tope,
    // la respuesta es 429 y no se deja más registro; los avisos con firma buena de esa red siguen pasando.
    'bad_per_minute' => (int) env('IGR_HOOKS_BAD_PER_MINUTE', 60),

    // Tope por cuenta (la de la URL, ya verificada) de los avisos buenos por minuto. Holgados: un envío grande trae un
    // reporte por mensaje y los proveedores reintentan lo que recibe 429. Meta y SES (una sola app de la plataforma para
    // todos los negocios) no tienen tope: sus avisos solo los puede firmar el proveedor.
    'per_minute' => [
        'sms' => (int) env('IGR_HOOKS_SMS_PER_MINUTE', 1800),
        'email' => (int) env('IGR_HOOKS_EMAIL_PER_MINUTE', 6000),
        // El correo que entra por la otra puerta (0.96.0): uno para toda la instalación. Lo que pasa del tope lo vuelve a mandar quien lo escribió.
        'mail' => (int) env('IGR_HOOKS_MAIL_PER_MINUTE', 600),
        'twilio' => (int) env('IGR_HOOKS_TWILIO_PER_MINUTE', 3000),
        'zender' => (int) env('IGR_HOOKS_ZENDER_PER_MINUTE', 3000),
        'imagina_whats' => (int) env('IGR_HOOKS_IMAGINA_WHATS_PER_MINUTE', 3000),
        'imagina_base' => (int) env('IGR_HOOKS_IMAGINA_BASE_PER_MINUTE', 1200),
        'imagina_proposals' => (int) env('IGR_HOOKS_IMAGINA_PROPOSALS_PER_MINUTE', 300),
        'payments' => (int) env('IGR_HOOKS_PAYMENTS_PER_MINUTE', 120),
        // Los cobros de la plataforma (Mercado Pago y PayPal): uno por pasarela para toda la instalación.
        'billing' => (int) env('IGR_HOOKS_BILLING_PER_MINUTE', 600),
        'google_leads' => (int) env('IGR_HOOKS_GOOGLE_LEADS_PER_MINUTE', 600),
        'flows' => (int) env('IGR_HOOKS_FLOWS_PER_MINUTE', 120),
        // LinkedIn: uno para toda la instalación, contado solo con la firma buena.
        'linkedin' => (int) env('IGR_HOOKS_LINKEDIN_PER_MINUTE', 1200),
    ],

    // Validaciones por GET (el «challenge» de LinkedIn y el `hub.verify_token` de Meta) y el borrado de datos de Meta:
    // por red, porque no traen firma de un proveedor.
    'verify_per_minute' => (int) env('IGR_HOOKS_VERIFY_PER_MINUTE', 60),

    // Mercado Pago: cuánto se recuerda (segundos) un ID de pago que no existe, para no volver a consultarlo con la llave
    // del negocio en cada aviso falso (PaymentWebhookController).
    'mercadopago' => [
        'negative_ttl' => (int) env('IGR_HOOKS_MERCADOPAGO_NEGATIVE_TTL', 600),
    ],

    // SES por SNS: un aviso firmado con más de esta antigüedad (minutos) es una repetición y no se aplica.
    'sns_max_age_minutes' => (int) env('IGR_HOOKS_SNS_MAX_AGE_MINUTES', 60),
];
