<?php

/*
 * Base de conocimiento del agente (M11 «Lo que sabe»): por qué no se pudo leer una fuente, en palabras
 * (`KnowledgeFailure::REASONS`).
 */

return [
    'errors' => [
        'empty' => 'No encontramos texto en esta fuente. Revisa que tenga contenido escrito (no solo imágenes).',
        'unsupported_type' => 'Este tipo de archivo no se puede leer. Sube un PDF, un Word (.docx), un texto (.txt o .md) o una foto (JPG, PNG o WebP).',
        'too_large' => 'La fuente es demasiado grande. Pártela en partes más pequeñas.',
        'file_missing' => 'No encontramos el archivo guardado. Vuelve a subirlo.',
        'pdf_no_text' => 'El PDF no tiene texto que se pueda leer (parece una imagen escaneada). Súbelo como Word o pega el texto.',
        'pdf_protected' => 'El PDF está protegido con contraseña. Guárdalo sin contraseña y vuelve a subirlo.',
        'unreadable' => 'No pudimos leer esta fuente. Ábrela, guárdala de nuevo y vuelve a intentarlo.',
        'invalid_url' => 'La dirección no es válida. Copia la URL completa, con https://.',
        'unsafe_url' => 'Esa dirección no es una página pública de internet.',
        'http_error' => 'La página no respondió bien (puede que ya no exista o pida iniciar sesión).',
        'not_html' => 'Esa dirección no es una página web. Si es un PDF, súbelo como archivo.',
        'timeout' => 'La página tardó demasiado en responder. Intenta de nuevo en un rato.',
        'blocked' => 'Tu web no nos dejó leer esta página: casi siempre es un firewall que no conoce nuestras visitas. Permítelas y toca «Volver a leer».',
        'unreachable' => 'No pudimos abrir esta dirección. Revisa que esté bien escrita y que abra en tu navegador.',
        'shrunk' => 'La página vino casi vacía (¿estaba en mantenimiento?). El agente sigue con lo que leyó antes. Si el cambio es correcto, toca «Volver a leer».',
        'word_limit' => 'Con esta fuente pasarías el tope de palabras de tu plan. Borra fuentes que no uses o mejora tu plan.',
    ],

    /* Un archivo marcado para mandar que no se pudo leer (0.87.0): igual le llega a quien lo pida. */
    'still_sent' => 'El agente igual lo puede mandar.',

    /* «Traer páginas de mi web» (0.85.0): por qué no se encontraron páginas (`SitePages::problem()`), con qué hacer. */
    'search' => [
        'no_site' => 'Todavía no has conectado tu web. Escribe su dirección para buscar sus páginas.',
        'invalid_url' => 'Escribe la dirección de tu web, por ejemplo tunegocio.com.',
        'blocked' => 'Encontramos :host, pero no nos dejó entrar (respondió :status). Casi siempre es un firewall que no conoce nuestras visitas.',
        'blocked_by' => ':firewall no nos dejó entrar a :host: no conoce nuestras visitas y las toma por un robot. Permítelas y busca otra vez.',
        'login' => ':host pide usuario y contraseña para abrir (respondió 401). Quita esa protección mientras traes las páginas y busca otra vez.',
        'timeout' => ':host tardó demasiado en responder. Busca otra vez: la segunda vez suele ser más rápida, porque tu web ya dejó listo su mapa.',
        'unreachable' => 'No pudimos abrir :host. Revisa que la dirección esté bien escrita y que abra en tu navegador.',
        'unsafe_url' => ':host no es una dirección pública de internet, así que no la podemos leer.',
        'other_domain' => 'El mapa de :host nombra páginas de otro dominio: :other. Si esa es tu web, busca en esa dirección.',
        'server_error' => ':host tuvo un error al mostrarnos su mapa del sitio. Ábrelo en tu navegador: si ahí tampoco se ve, avísale a quien administra tu web.',
        'too_large' => 'El mapa de :host pesa demasiado para leerlo. Agrega las páginas una por una con «Página web».',
        'not_sitemap' => 'En las direcciones de siempre, :host muestra una página normal y no su mapa del sitio. Pasa cuando la web está en mantenimiento o el mapa está apagado.',
        'empty' => 'El mapa de :host está vacío: no nombra ninguna página publicada.',
        'not_found' => 'No encontramos el mapa del sitio de :host. Puede estar apagado o tener otro nombre.',
    ],

    /* Qué pasó en cada dirección que se probó. */
    'tried' => [
        'blocked' => 'No nos dejó entrar (:status)',
        'login' => 'Pide usuario y contraseña',
        'timeout' => 'Tardó demasiado',
        'unreachable' => 'No abrió',
        'unsafe_url' => 'No es una dirección pública',
        'invalid_url' => 'No es una dirección válida',
        'other_domain' => 'Nombra páginas de :other',
        'server_error' => 'Tuvo un error',
        'too_large' => 'Pesa demasiado',
        'not_sitemap' => 'No es un mapa del sitio',
        'empty' => 'No tiene páginas',
        'not_found' => 'No existe',
    ],
];
