<?php

/*
 * Dónde se pega el código en cada plataforma (0.95.0, docs/diseno/en-cualquier-web.md §2.2). Lo usan la pantalla de la app y la página para quien
 * maneja la web (`App\Domain\Sites\Web\WebGuide`). `**así**` son los nombres del menú, como los muestra la plataforma, y `` `así` `` lo que se escribe o
 * se busca tal cual.
 *
 * - `before`: lo que hay que tener antes de empezar.
 * - `steps`: los pasos, en orden.
 * - `after`: lo que conviene saber cuando ya quedó.
 * - `gone`: por qué suele desaparecer, para el aviso.
 */
return [
    'shopify' => [
        'name' => 'Shopify',
        'before' => ['Shopify recomienda duplicar tu tema antes de tocarlo: así puedes volver atrás.'],
        'steps' => [
            'En tu panel de Shopify abre **Tienda online**. En el tema que usas, toca los tres puntos y después **Editar código**.',
            'En la carpeta **Layout**, abre `theme.liquid`.',
            'Baja hasta el final y pega el código justo antes de `</body>`.',
            'Guarda los cambios.',
        ],
        'after' => [
            'Si cambias de tema o lo actualizas, el código puede quedarse en el anterior: pégalo otra vez.',
            'En el pago y en la página de gracias de Shopify no aparece nada, y está bien así.',
        ],
        'gone' => 'Si cambiaste de tema o lo actualizaste, el código no viaja: pégalo otra vez.',
    ],
    'tiendanube' => [
        'name' => 'Tiendanube',
        // Tiendanube quitó en 2024 el campo para pegar un código: ahora solo entra con Google Tag Manager.
        'before' => [
            'Hace falta un plan de pago de Tiendanube.',
            'El código se pone con Google Tag Manager, una herramienta gratis de Google. Entras con tu cuenta de Google de siempre.',
            'Si tu tienda ya lo usa, entra a ese mismo contenedor y no cambies el ID que ya está en Tiendanube: el último paso ya está hecho.',
        ],
        'steps' => [
            'Entra a `tagmanager.google.com`. Si es tu primera vez, crea una cuenta con el nombre del negocio y elige **Web**. Al final salen unos códigos de Google: ciérralos, no los necesitas.',
            'Abre **Etiquetas** y toca **Nueva**. En **Configuración de la etiqueta** elige **HTML personalizado** y pega ahí el código.',
            'En el activador elige **All Pages**, que son todas las páginas, y guarda la etiqueta.',
            'Publica los cambios, con el botón de arriba a la derecha. Hasta entonces no se ve nada en tu tienda.',
            'Copia el ID que está arriba y empieza por `GTM-`. No es el que empieza por `G-` ni por `AW-`.',
            'En tu panel de Tiendanube abre **Configuración**, **Códigos externos** y **Google Tag Manager**. Pega el ID en **Google GTM ID** y guarda.',
        ],
        'after' => ['Si quien visita tu tienda bloquea Google Tag Manager, tampoco verá el chat.'],
        'gone' => 'Revisa que el ID siga en Tiendanube, en Configuración → Códigos externos → Google Tag Manager, y que la etiqueta siga publicada.',
    ],
    'wix' => [
        'name' => 'Wix',
        'before' => [
            'Tu sitio debe estar publicado y con un dominio propio conectado.',
            'Los nombres del menú están en inglés. Si tu panel está en español, busca lo mismo en ese lugar.',
        ],
        'steps' => [
            'En el panel de tu sitio abre **Settings** y, en **Development & integrations**, entra a **Custom Code**.',
            'Toca **+ Add Custom Code**, pega el código y ponle un nombre, por ejemplo «Chat».',
            'En **Add Code to Pages** elige **All pages** y en **Place Code in** elige **Body - end**.',
            'En la categoría elige **Essential** y toca **Apply**. Con otra categoría, el chat no aparece hasta que la persona acepta las cookies.',
        ],
        'after' => ['Si cambias el dominio de tu sitio, Wix borra los códigos: pégalo otra vez.'],
        'gone' => 'Si cambiaste el dominio de tu sitio, Wix borra los códigos: pégalo otra vez.',
    ],
    'webflow' => [
        'name' => 'Webflow',
        'before' => [
            'Webflow pide un plan de sitio activo o un Workspace de pago para agregar código.',
            'Los nombres del menú están en inglés, como en Webflow.',
        ],
        'steps' => [
            'Abre **Site settings** y después **Custom code**.',
            'Pega el código en **Footer code** y guarda los cambios.',
            'Publica el sitio: hasta entonces no se ve.',
        ],
        'after' => [],
        'gone' => 'Alguien pudo borrar el código en Site settings → Custom code: pégalo otra vez y publica el sitio.',
    ],
    'squarespace' => [
        'name' => 'Squarespace',
        'before' => [
            'Squarespace deja agregar código en los planes Core, Plus, Advanced y algunos anteriores.',
            'Los nombres del menú están en inglés. Si tu panel está en español, busca lo mismo en ese lugar.',
        ],
        'steps' => [
            'En la configuración de tu sitio busca **Code injection**.',
            'Pega el código en **Footer**.',
            'Guarda los cambios.',
        ],
        'after' => ['Squarespace no deja poner códigos en las páginas de pago: ahí no aparece el chat, y está bien así.'],
        'gone' => 'Alguien pudo borrar el código en Code injection, o el plan cambió: pégalo otra vez.',
    ],
    'wordpress' => [
        'name' => 'WordPress',
        'before' => ['Si puedes instalar plugins, conecta tu web con el nuestro: hace más y se pone al día solo.'],
        'steps' => [
            'Abre la plantilla que usan todas las páginas. En un tema clásico es `footer.php`.',
            'Pega el código justo antes de `</body>`.',
            'Guarda los cambios y, si usas un plugin de caché, vacíala.',
        ],
        'after' => ['Si cambias de tema o lo actualizas, el código puede quedarse en el anterior: pégalo otra vez.'],
        'gone' => 'Si cambiaste de tema o lo actualizaste, el código no viaja: pégalo otra vez.',
    ],
    'other' => [
        'name' => 'Otra web',
        'before' => ['Hace falta entrar a la plantilla o al código de tu web. Si no la manejas, mándale los pasos a quien la hizo.'],
        'steps' => [
            'Abre la plantilla que usan todas las páginas de tu web.',
            'Pega el código justo antes de `</body>`.',
            'Guarda y publica los cambios. Si tu web usa caché, vacíala.',
        ],
        'after' => ['Si rehacen tu web, recuerda pedir que lo pongan otra vez.'],
        'gone' => 'Si rehicieron tu web o cambiaron la plantilla, el código no viaja: pégalo otra vez.',
    ],
    'tag_manager' => [
        'name' => 'Google Tag Manager',
        'before' => ['Sirve si tu web ya usa Google Tag Manager.'],
        'steps' => [
            'En Google Tag Manager abre **Etiquetas** y toca **Nueva**.',
            'En **Configuración de la etiqueta** elige **HTML personalizado** y pega el código.',
            'En el activador elige **All Pages**, que son todas las páginas, y guarda la etiqueta.',
            'Publica los cambios: hasta entonces no se ve.',
        ],
        'after' => ['Si quien visita tu web bloquea Google Tag Manager, tampoco verá el chat.'],
        'gone' => 'Alguien pudo borrar la etiqueta en Google Tag Manager: créala otra vez y publica el contenedor.',
    ],
];
