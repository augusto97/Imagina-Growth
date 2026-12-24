<?php

/*
 * Textos del Inicio (docs/diseno/rediseno-v2.md §5) que arma el servidor: los nombres de lo que genera dinero sin ser una
 * estrategia y las cifras de «Tu negocio» («Para hoy» va en brief.php). Español neutro, segunda persona, sin jerga.
 */
return [
    'money' => [
        'buckets' => [
            'campaigns' => 'Campañas',
            'affiliates' => 'Afiliados',
            'messages' => 'Otros mensajes',
            'other_flows' => 'Otras automatizaciones',
            'other_widgets' => 'Otros formularios de tu web',
            'referrals' => 'Referidos',
            'inbox' => 'Conversaciones',
            'ai_agent' => 'Agente de ventas con IA',
            'recovered_carts' => 'Carritos recuperados',
            'recommendations' => 'Recomendaciones en tu web',
            'banners' => 'Banners en tu web',
            'leads' => 'Contactos ganados',
            'bookings' => 'Citas agendadas',
            'quotes' => 'Cotizador',
        ],
    ],

    // Los KPI de «Tu negocio»: nombre y cómo se calcula (la ayuda «?»).
    'kpis' => [
        'revenue' => ['label' => 'Ventas', 'help' => 'Todo lo que te pagaron este mes: pedidos (por la fecha en que se pagaron), cobros y clientes que marcaste como ganados. De lo que se paga por partes cuenta cada pago.'],
        'orders' => ['label' => 'Pedidos', 'help' => 'Pedidos que se pagaron este mes, aunque los hayan hecho antes.'],
        'new_customers' => ['label' => 'Clientes nuevos', 'help' => 'Personas cuya primera compra pagada fue este mes.'],
        'returning_customers' => ['label' => 'Volvieron a comprar', 'help' => 'Personas que ya te habían comprado y volvieron este mes.'],
        'leads' => ['label' => 'Contactos nuevos', 'help' => 'Personas que dejaron sus datos o te escribieron por primera vez este mes.'],
        'first_response_minutes' => ['label' => 'Primera respuesta', 'help' => 'Minutos que tardó la primera respuesta a los contactos de este mes (la mediana).'],
        'appointments_booked' => ['label' => 'Citas agendadas', 'help' => 'Citas que se agendaron este mes.'],
        'appointments_attended' => ['label' => 'Citas cumplidas', 'help' => 'Citas de este mes a las que la persona llegó.'],
        'close_rate' => ['label' => 'Tasa de cierre', 'help' => 'De los contactos que se cerraron este mes, cuántos se ganaron.'],
        'won_value' => ['label' => 'Valor ganado', 'help' => 'Lo vendido a tus contactos este mes: el valor de los que marcaste como ganados y lo que van pagando los que pagan por partes.'],
    ],

    // De dónde vienen los contactos (leads.origin).
    'lead_origins' => [
        'form' => 'Formularios de tu web',
        'whatsapp' => 'WhatsApp',
        'messenger' => 'Messenger',
        'instagram' => 'Instagram',
        'web_chat' => 'Chat de la web',
        'booking' => 'Página de reservas',
        'quote' => 'Cotizaciones',
        'landing' => 'Páginas de captura',
        'meta_lead_ads' => 'Formularios de Facebook e Instagram',
        'google_lead_form' => 'Formularios de Google Ads',
        'linkedin_lead_form' => 'Formularios de LinkedIn',
        'api' => 'Integraciones',
        'manual' => 'Creados a mano',
        'import' => 'Traídos de otro programa',
        'other' => 'Otros',
    ],

    // «¿Qué hago hoy?» en «Pregúntale a la IA» (AssistantToday, 0.89.0): la frase de arriba; los puntos van debajo con su botón.
    'ask' => [
        'list' => 'Esto es lo de hoy, de lo más urgente a lo que puede esperar.',
        'nothing' => 'Hoy no hay nada por arreglar.',
    ],

    // El resumen de cada mañana (Home\Morning, 0.89.0), por correo, celular o WhatsApp: cómo fue ayer y los puntos de «Para hoy» que tocan, que
    // traen sus propios textos (brief.php).
    'daily' => [
        'title' => 'Tu resumen de la mañana',
        'greeting' => 'Buenos días:name',
        'yesterday' => 'ayer',
        'since' => 'desde el :day',
        'quiet' => 'Así fue :since',
        'more' => '{1} :first y 1 cosa más|[2,*] :first y :n cosas más',
        'attended' => '{1} :Since la IA atendió 1 chat.|[2,*] :Since la IA atendió :n chats.',
        'attended_some' => ':Since la IA atendió :n chats y resolvió sola :alone.',
        'attended_all' => '{1} :Since la IA atendió 1 chat y lo resolvió sola.|[2,*] :Since la IA atendió :n chats y los resolvió sola.',
        'sales' => '{1} Vendiste :amount por tus chats, en 1 venta.|[2,*] Vendiste :amount por tus chats, en :n ventas.',
        'sales_since' => '{1} :Since vendiste :amount por tus chats, en 1 venta.|[2,*] :Since vendiste :amount por tus chats, en :n ventas.',
        'waiting' => '{1} 1 chat espera a una persona|[2,*] :n chats esperan a una persona',
        'todo' => 'Para hoy: :list',
        'also' => 'También: :list',
        'others' => '{1} Queda 1 pendiente más en tu Inicio.|[2,*] Quedan :n pendientes más en tu Inicio.',
        'pending' => '{1} Tienes 1 pendiente en tu Inicio.|[2,*] Tienes :n pendientes en tu Inicio.',

        // Lo que grita en rojo arriba del Inicio (en el panel, `home.alerts`).
        'alerts' => [
            'whatsapp_down' => ['title' => 'Tu WhatsApp está desconectado', 'body' => 'Tus clientes escriben y nadie les responde.'],
            'templates_rejected' => ['title' => '{1} Meta rechazó 1 plantilla de WhatsApp|[2,*] Meta rechazó :n plantillas de WhatsApp', 'body' => 'Los mensajes que las usan no están saliendo.'],
            'ai_off' => ['title' => 'Tu agente con IA no puede responder', 'body' => 'La IA no está disponible en este momento. Mientras tanto, tu equipo responde todo.'],
            'ai_plan' => ['title' => 'Tu agente con IA no puede responder', 'body' => 'Tu plan no incluye la IA. Mientras tanto, tu equipo responde todo.'],
            'ai_budget' => ['title' => 'Tu agente con IA llegó al tope del mes', 'body' => 'Tu equipo responde todo hasta que subas el tope o empiece el mes siguiente.'],
            'ai_own_key' => ['title' => 'Tu agente con IA no puede responder', 'body' => 'Falta conectar una clave de IA. Mientras tanto, tu equipo responde todo.'],
            'ai_own_models' => ['title' => 'Tu agente con IA no puede responder', 'body' => 'Falta elegir qué modelo de tu clave usa. Mientras tanto, tu equipo responde todo.'],
            'ai_own_error' => ['title' => 'Tu agente con IA no puede responder', 'body' => 'Tu clave de IA dejó de funcionar. Mientras tanto, tu equipo responde todo.'],
            'ai_own_budget' => ['title' => 'Tu agente con IA llegó al tope de tu clave', 'body' => 'Tu equipo responde todo hasta que subas el tope o empiece el mes siguiente.'],
        ],

        'mail' => [
            'today' => 'Para hoy',
            'fix' => 'Arreglarlo',
            'chats' => 'Ver los chats',
            'see' => 'Ver tu Inicio',
            'foot' => 'Recibes este resumen de :workspace a las :hour, cuando hay algo que contarte.',
            'settings' => 'Cambiar la hora o apagarlo',
        ],
    ],
];
