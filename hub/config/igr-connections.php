<?php

/*
 * Conexiones con un clic (docs/auditoria-2026-11.md §6, docs/guia-apps-oauth.md): las apps de
 * desarrollador de la plataforma (Meta, Google, TikTok, LinkedIn y, para la agenda, Microsoft) van en Plataforma → Ajustes (F17; este archivo lee el .env de
 * respaldo y el panel lo pisa al arrancar); los tokens de cada
 * cliente, cifrados en oauth_connections. Sin el client_id de un proveedor, su botón explica qué falta y
 * los campos manuales siguen disponibles.
 *
 * Las URL de retorno son siempre {APP_URL}/oauth/{proveedor}/callback: regístralas tal cual en cada app.
 */
return [

    // Vida del `state` (un solo uso, ligado a la persona y al espacio de trabajo).
    'state_ttl_minutes' => 10,

    // A dónde vuelve la persona después de autorizar: claves fijas, nunca una URL que llegue de afuera.
    'return_paths' => [
        'conexiones' => 'conexiones',
        'canales' => 'canales',
        'medicion' => 'medicion',
        'agenda' => 'agenda?pestana=personas',
        'leads' => 'leads-de-anuncios',
        // Google Sheets (0.90.0): su propia tarjeta, con `conexion=sheets` (no abre las cuentas de anuncios).
        'sheets' => 'conexiones?tarjeta=sheets',
    ],

    'meta' => [
        // La misma app de Meta de WhatsApp (tipo Business, proveedor de tecnología).
        'app_id' => env('IGR_META_APP_ID'),
        'app_secret' => env('IGR_META_APP_SECRET'),
        'graph_url' => env('IGR_META_GRAPH_URL', 'https://graph.facebook.com'),
        // https://developers.facebook.com/docs/graph-api/changelog (v27.0, 4 nov 2026, es la vigente).
        'graph_version' => env('IGR_META_GRAPH_VERSION', 'v27.0'),
        'dialog_url' => env('IGR_META_DIALOG_URL', 'https://www.facebook.com'),
        // Facebook Login for Business: configuración con anuncios, conjuntos de datos (píxel), páginas e
        // Instagram (token de usuario del sistema). https://developers.facebook.com/docs/facebook-login/facebook-login-for-business
        'login_config_id' => env('IGR_META_LOGIN_CONFIG_ID'),
        // Embedded Signup de WhatsApp: su propia configuración de Login for Business.
        'whatsapp_config_id' => env('IGR_META_ES_CONFIG_ID'),
        // https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/versions/
        // v5 (20 oct 2026, la recomendada): la coexistencia con la app de WhatsApp Business viene encendida.
        // v2 y v3 se retiraron el 15 oct 2026.
        'embedded_signup_version' => env('IGR_META_ES_VERSION', 'v5'),
    ],

    'google' => [
        'client_id' => env('IGR_GOOGLE_CLIENT_ID'),
        'client_secret' => env('IGR_GOOGLE_CLIENT_SECRET'),
        // https://developers.google.com/identity/protocols/oauth2/web-server
        'auth_url' => env('IGR_GOOGLE_OAUTH_AUTH_URL', 'https://accounts.google.com/o/oauth2/v2/auth'),
        'token_url' => env('IGR_GOOGLE_OAUTH_TOKEN_URL', 'https://oauth2.googleapis.com/token'),
        'revoke_url' => env('IGR_GOOGLE_OAUTH_REVOKE_URL', 'https://oauth2.googleapis.com/revoke'),
        'analytics_admin_url' => env('IGR_GOOGLE_ANALYTICS_ADMIN_URL', 'https://analyticsadmin.googleapis.com/v1beta'),
        // Alcances por uso. `adwords` para listar cuentas y acciones de conversión (Google Ads API) y
        // `datamanager` para enviar conversiones y audiencias (Data Manager API). `analytics.edit` para
        // listar las propiedades y crear el secreto del Measurement Protocol.
        'scopes' => [
            'identity' => ['openid', 'email'],
            'ads' => ['https://www.googleapis.com/auth/adwords', 'https://www.googleapis.com/auth/datamanager'],
            'analytics' => ['https://www.googleapis.com/auth/analytics.edit'],
            'calendar' => ['https://www.googleapis.com/auth/calendar.events', 'https://www.googleapis.com/auth/calendar.freebusy'],
            // Copias de seguridad de la plataforma en Google Drive (0.80.0): solo los archivos que crea la app.
            // Alcance no sensible: https://developers.google.com/workspace/drive/api/guides/api-specific-auth
            'backups' => ['https://www.googleapis.com/auth/drive.file'],
            // Google Sheets (0.90.0): el mismo alcance, con la cuenta de cada negocio. Solo las hojas que crea la app o que la persona elige.
            'sheets' => ['https://www.googleapis.com/auth/drive.file'],
        ],
        // «Elegir una de tu Google» (0.90.0): la ventana de Google Picker. La clave de API se limita en Google Cloud a la dirección del panel;
        // el número del proyecto, si falta, sale del ID de cliente. https://developers.google.com/workspace/drive/picker/guides/web-picker
        'picker_key' => env('IGR_GOOGLE_PICKER_KEY'),
        'project_number' => env('IGR_GOOGLE_PROJECT_NUMBER'),
        // https://developers.google.com/workspace/sheets/api/reference/rest
        'sheets_url' => env('IGR_GOOGLE_SHEETS_URL', 'https://sheets.googleapis.com/v4/spreadsheets'),
    ],

    // Microsoft (0.60.0): el calendario de Outlook o Microsoft 365 de cada persona de la agenda y sus reuniones de Teams.
    // Plataforma de identidad de Microsoft (OAuth 2.0 con PKCE): https://learn.microsoft.com/entra/identity-platform/v2-oauth2-auth-code-flow
    // `common` acepta cuentas de trabajo o escuela de cualquier organización y cuentas personales; Teams solo se crea
    // con una cuenta de Microsoft 365 de trabajo o escuela.
    'microsoft' => [
        'client_id' => env('IGR_MICROSOFT_CLIENT_ID'),
        'client_secret' => env('IGR_MICROSOFT_CLIENT_SECRET'),
        'tenant' => env('IGR_MICROSOFT_TENANT', 'common'),
        'login_url' => env('IGR_MICROSOFT_LOGIN_URL', 'https://login.microsoftonline.com'),
        'graph_url' => env('IGR_MICROSOFT_GRAPH_URL', 'https://graph.microsoft.com/v1.0'),
        // Permisos delegados de Microsoft Graph: leer y escribir el calendario de la persona y su perfil básico.
        'scopes' => ['openid', 'email', 'offline_access', 'User.Read', 'Calendars.ReadWrite'],
    ],

    'tiktok' => [
        'app_id' => env('IGR_TIKTOK_APP_ID'),
        'app_secret' => env('IGR_TIKTOK_APP_SECRET'),
        'auth_url' => env('IGR_TIKTOK_AUTH_URL', 'https://business-api.tiktok.com/portal/auth'),
        'api_url' => env('IGR_TIKTOK_API_URL', 'https://business-api.tiktok.com/open_api/v1.3'),
    ],

    // LinkedIn (0.66.0): leads de formularios (Lead Sync API), conversiones (Conversions API) y, para después, los
    // comentarios de la página (Community Management API). OAuth 2.0 de tres pasos con refresh token:
    // https://learn.microsoft.com/linkedin/shared/authentication/authorization-code-flow
    // La versión de la API (`LinkedIn-Version`) sale de `version` (LinkedInApi::version()).
    'linkedin' => [
        'client_id' => env('IGR_LINKEDIN_CLIENT_ID'),
        'client_secret' => env('IGR_LINKEDIN_CLIENT_SECRET'),
        'auth_url' => env('IGR_LINKEDIN_AUTH_URL', 'https://www.linkedin.com/oauth/v2/authorization'),
        'token_url' => env('IGR_LINKEDIN_TOKEN_URL', 'https://www.linkedin.com/oauth/v2/accessToken'),
        'introspect_url' => env('IGR_LINKEDIN_INTROSPECT_URL', 'https://www.linkedin.com/oauth/v2/introspectToken'),
        'api_url' => env('IGR_LINKEDIN_API_URL', 'https://api.linkedin.com/rest'),
        // Versión de la API (AAAAMM, `LinkedIn-Version`). Cada una dura un año: cuando LinkedIn la apaga responde 426 y
        // se sube aquí (o en el .env) sin esperar una versión de la plataforma.
        'version' => env('IGR_LINKEDIN_VERSION', '202611'),
        // Permisos por uso, en el orden en que se piden. Cada producto de la app de LinkedIn concede los suyos: si uno
        // todavía no está aprobado, LinkedIn rechaza su permiso y la conexión se repite sin él (LinkedInProvider).
        'scopes' => [
            // Advertising API (o Lead Sync o Conversions API, que también lo traen): listar las cuentas publicitarias.
            'ads' => ['r_ads'],
            // Advertising API o Lead Sync API: listar las páginas de empresa que la persona administra.
            'pages' => ['r_organization_admin'],
            // Lead Sync API: leer las respuestas de los formularios de anuncios.
            'leads' => ['r_marketing_leadgen_automation'],
            // Conversions API: crear reglas de conversión y mandar eventos.
            'conversions' => ['rw_conversions'],
            // Community Management API: leer y responder los comentarios de la página (lo usa el módulo de comentarios).
            // Los avisos de la página y su nombre piden `rw_organization_admin`; el texto de la publicación,
            // `r_organization_social` (los dos también vienen con Advertising API).
            'comments' => ['r_organization_social_feed', 'w_organization_social_feed', 'rw_organization_admin', 'r_organization_social'],
        ],
        // Cuántas veces se repite la autorización sin un permiso que LinkedIn rechazó (uno por vuelta): alcanza para
        // quitar todos menos `r_ads`.
        'max_scope_retries' => 8,
        // Cada cuántos minutos se revisan los comentarios de cada página (mínimo 5). En el nivel de desarrollo de la
        // Community Management API la app tiene 500 llamadas al día para todas las páginas: súbelo si hay varias.
        'comments_every_minutes' => (int) env('IGR_LINKEDIN_COMMENTS_MINUTES', 5),
    ],
];
