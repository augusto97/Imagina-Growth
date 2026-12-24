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
        'quote' => 'Cotizador',
        'landing' => 'Páginas de captura',
        'meta_lead_ads' => 'Formularios de Facebook e Instagram',
        'google_lead_form' => 'Formularios de Google Ads',
        'linkedin_lead_form' => 'Formularios de LinkedIn',
        'api' => 'Integraciones',
        'manual' => 'Creados a mano',
        'other' => 'Otros',
    ],

    // 0.15.0: el resumen de cada mañana de tus conversaciones (Home\Support\DailySummary), por correo o WhatsApp.
    'daily' => [
        'title' => 'Tus conversaciones de ayer a hoy',
        'text' => 'Buenos días:name. En las últimas 24 horas: :list. Míralo en tu Inicio.',
        'attended' => '{1} la IA atendió 1 chat (resolvió sola :alone)|[2,*] la IA atendió :n chats y resolvió sola :alone',
        'sales' => '{1} 1 venta por tus chats, de :amount|[2,*] :n ventas por tus chats, que suman :amount',
        'waiting' => '{1} 1 chat espera a una persona|[2,*] :n chats esperan a una persona',
        'nobody_waiting' => 'nadie espera respuesta',
    ],
];
