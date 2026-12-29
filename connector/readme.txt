=== Imagina Growth Connector ===
Contributors: imaginalaweb
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.1.33
License: Propietaria

Conecta tu sitio WordPress o tu tienda WooCommerce con Imagina Growth: datos de clientes, analítica, mensajería y fidelización, sin poner lento tu sitio.

== Description ==

El plugin envía a Imagina Growth lo que pasa en tu sitio (pedidos, carritos, clientes, formularios y catálogo) en lotes firmados y por la cola de WordPress, sin hacer más lenta ninguna página. También pone en tu sitio el script de seguimiento, los widgets y las acciones que pides desde la plataforma (cupones, reseñas, carritos para recuperar).

La conexión se hace desde Ajustes → Imagina Growth con el código que te da la plataforma.

== Changelog ==

= 0.1.33 =
Precios con IVA (Imagina Growth 0.98.0). Funciona también con una plataforma anterior.

* Los productos y servicios que marques con IVA en la plataforma se muestran con «+ IVA» al final en las recomendaciones, el quiz, «Llévalos juntos», la calculadora y el chat de tu tienda. No cambia ningún precio de WooCommerce ni lo que se cobra.

= 0.1.32 =
La ayuda y los reclamos, en tu tienda (Imagina Growth 0.91.0). Funciona también con una plataforma anterior.

* Pon tu página de ayuda donde quieras con el bloque «Ayuda del negocio», el código `[igr_ayuda]` o su widget de Elementor: el buscador con sus temas, un botón o un enlace.
* Pon tu formulario de peticiones, quejas y reclamos con su bloque, el código `[igr_pqr]` o su widget de Elementor.
* Botón «Tengo un problema con este pedido» en Mi cuenta → Pedidos: abre tu formulario con el número ya puesto, y solo sale en los pedidos de quien inició sesión. Viene apagado: se enciende en la pestaña «En el sitio».
* No cargan JavaScript ni hacen más lenta tu tienda. Mientras no los enciendas en la plataforma no se ve nada, y al encenderlos o apagarlos se limpia la caché de las páginas donde los pusiste.
* Un enlace que termina en `#igr-chat` abre el chat de tu web.

= 0.1.31 =
El chat comprueba quién es la persona (Imagina Growth 0.90.0). Funciona también con una plataforma anterior.

* Si lo enciendes en la plataforma, para mostrar datos de un pedido, una cita o unas sesiones el chat le pide a la persona un código que le llega a su correo o a su WhatsApp. Lo escribe en una tarjeta dentro del chat y sigue conversando.
* Quien lo comprobó puede salir de ese chat desde «Más opciones», y al otro día el chat se lo vuelve a pedir.
* Con el chat abierto en dos pestañas, las dos siguen la misma conversación.

= 0.1.30 =
Nada se pierde ni se mezcla (Imagina Growth 0.84.0). Funciona también con una plataforma anterior.

* Si la conexión con Imagina Growth falla, lo que pasa en tu sitio espera y sale completo al volver, aunque hayan pasado días. Lo que se había quedado sin enviar por eso se recupera solo, y lo demás se puede volver a enviar desde la plataforma.
* Una copia de prueba hecha con las mismas claves ya no mezcla sus datos con los de tu sitio: el plugin te pide decir si es una copia o tu dirección nueva. Una copia no registra, no envía y no muestra popups ni chat.
* Se respeta la respuesta de más avisos de cookies: Cookie Notice, GDPR Cookie Compliance, Borlabs Cookie, iubenda, WP Cookie Consent y CookieYes. En los sitios que usan uno de ellos se mide solo a quien acepta, salvo que elijas «Informado» en Consentimiento.
* Desactivar y volver a activar el plugin ya no detiene los envíos.
* Un popup espera a que la persona termine de escribir, de chatear o de responder el aviso de cookies, y los botones flotantes ya no se tapan entre sí.
* «Mis recompensas» muestra «Tus cupones», con «Copiar» y «Usar ahora», y pregunta antes de canjear.
* El chat de la web envía los mensajes en orden: dos seguidos ya no abren dos conversaciones.
* Los precios se escriben como en el país de la tienda, y el cotizador deja vacías las preguntas opcionales y se usa bien con el teclado.
* La tabla de envíos ya no crece sin límite en tiendas grandes, y el plugin deja de escribir cada minuto una opción que WordPress carga en todas las páginas.

= 0.1.29 =
Detalles de la tienda (Imagina Growth 0.81.0). Funciona también con una plataforma anterior.

* «Llévalos juntos»: si un producto no entra al carrito, al reintentar no se repite el que ya había entrado.
* Ruleta: si el premio no se pudo crear, no se detiene en ninguna casilla y el mensaje lo explica.
* «Mis recompensas»: quien todavía no tiene nivel ve cuánto le falta para el primero.

= 0.1.28 =
Aprovechar lo conectado (Imagina Growth 0.80.0). Funciona también con una plataforma anterior.

* Las tarifas de envío de tu tienda para el enlace de pago que se manda desde un chat. El total lo calcula WooCommerce y no toca el carrito de nadie.
* El catálogo lleva la descripción, las características y las etiquetas de cada producto. Se vuelve a enviar una vez, por la noche.
* Las suscripciones que se pausan o piden cancelar llegan a la plataforma.
* Si el sitio quedó desconectado, la pestaña Estado muestra «Volver a conectar», sin pasar por Avanzado.

= 0.1.27 =
La tienda y los clientes al día (Imagina Growth 0.78.0). Funciona también con una plataforma anterior.

* Un pedido editado en WooCommerce se corrige en Imagina Growth en unos minutos, y uno borrado o en la papelera deja de contar. No hace nada en la petición que guarda el pedido ni en el pago.
* Las reseñas llegan con su texto y su autor, y si se dejan pendientes o se borran salen de los widgets.
* El saldo a favor se suma a los cupones de Imagina Growth; los cupones de uso individual de la tienda se respetan.
* El envío gratis de un nivel VIP, cuando el negocio lo confirma, se da en el pago a quien compra con su cuenta.
* Cupones solo para la primera compra.
* «Avísame cuando vuelva» también al elegir una talla o un color agotado, y widgets y códigos cortos para fichas hechas con Elementor.
* Al quitar una talla del carrito se quita solo esa.

= 0.1.26 =
Actualizar el plugin ya no puede dejar un error (Imagina Growth 0.77.0). Funciona también con una plataforma anterior.

* Subir la versión nueva encima de una anterior («Reemplazar el actual con el subido»), o actualizar desde la lista de plugins, ya no termina en un error fatal en las tiendas con WooCommerce. En esa petición el plugin no genera eventos.
* El cambio de versión no se pierde: lo anota la versión nueva, junto con los de otros plugins actualizados a la vez.
* Los cambios de versión hechos sin nadie en el escritorio (actualizaciones automáticas, WP-CLI) llegan en menos de una hora.

= 0.1.25 =
Nada se pierde (Imagina Growth 0.75.0). Funciona también con una plataforma anterior.

* Un pedido pagado que pasa a «Enviado», «Entregado» o un estado propio de la tienda sigue contando como venta. El panel conoce ahora todos los estados y métodos de pago de tu tienda, con su nombre.
* «Pago pendiente» funciona con cualquier método (PSE, Efecty, Nequi, tarjeta o transferencia): una tarea avisa a los 20 minutos sin pagar, sin tocar el pago. Con transferencia lleva los datos de cuenta que ya muestras en la página de gracias.
* Los formularios envían todas las respuestas, con la pregunta que vio la persona. Nunca contraseñas, tarjetas, documentos ni archivos.
* «Usar saldo» ya no cuenta el envío, que un cupón no cubre, y se informa cuánto descontó cada cupón.
* La búsqueda de productos dice cuáles necesitan envío.

= 0.1.24 =
Chat de la web en vivo (Imagina Growth 0.72.0).

* Las respuestas llegan al instante por una conexión abierta, sin que el navegador pregunte cada pocos segundos. Si la conexión no se puede abrir, el chat funciona como antes.

= 0.1.23 =
Versión de seguridad (Imagina Growth 0.67.0). No trae funciones nuevas.

* Los bots y las visitas sin navegador ya no llenan la cola de envíos: los pedidos salen primero y la cola tiene un tope.
* La captura del correo o el teléfono en el pago tiene un límite por conexión y espera a que el carrito tenga unos segundos.
* El secreto de la conexión viaja cifrado cuando se cambia, y dos cambios seguidos ya no dejan el sitio sin conexión.
* «Usar saldo» se aplica de a una vez por cliente y con un límite por hora.
* Un mismo comando de la plataforma no se puede ejecutar dos veces aunque llegue repetido al mismo tiempo.
* Puedes apagar comandos en tu sitio con la constante `IGR_DISABLED_COMMANDS`, y los cupones de varios usos sin correo tienen un tope de descuento (50 % de fábrica, `IGR_MAX_SHARED_COUPON_PERCENT`).
* Los roles de los niveles VIP llevan el prefijo `igr_` y tienen un tope de 20.
* Desinstalar el plugin borra sus secretos, correos guardados, roles y tareas programadas (también en multisitio). Los pedidos, las notas, las reseñas y los cupones se quedan.
* Las entradas que el antispam marcó (Gravity Forms, Fluent Forms) no llegan como clientes potenciales.
* El panel del plugin no muestra textos que llegan por la dirección.
* Una solicitud de privacidad que no llega a la plataforma no deja el correo guardado: queda el aviso para repetirla.
* El plugin solo habla con el dominio de Imagina Growth y por https.
* Los enlaces para recuperar el carrito solo aceptan un enlace de carrito, y abrir el de otra persona ya no borra tu carrito.
* Los widgets no abren enlaces peligrosos, no envían la clave del pedido a la plataforma y el botón de reservas solo agrega tus datos de campaña si va a Imagina Growth.
