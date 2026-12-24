# Cómo se agrega una acción a la lista

En Agente → Acciones → Nueva, la persona elige qué quiere que haga su agente («Avisar en Slack», «Anotar en Notion») y la app la lleva paso a paso: de dónde sale la clave, qué manda y una prueba de verdad (0.90.0, `docs/diseno/conexiones-abiertas.md` §3). Cada una es un archivo de esta carpeta. No hay que tocar código.

Quien la usa **no sabe de sistemas**: no sabe qué es un webhook, copia y pega con cuidado, y si algo falla necesita saber qué tocar.

## En cinco pasos

1. **Lee la documentación oficial de esa app hoy**, no la de memoria: cambian los botones, los permisos y hasta las claves (HubSpot quitó las suyas en 2026). Las páginas van en `docs` y el día en `checked`. **Un dato que esa documentación no dice no se inventa**: si es clave (la dirección, la cabecera, cómo se manda), la acción no entra a la lista.
2. Copia el archivo que más se parezca y ponle su clave: `mi_app.json` (minúsculas, sin tildes, con guion bajo).
3. Corre la prueba: `php artisan test tests/Feature/Agent/ActionGalleryFilesTest.php`. Dice todo lo que hay que corregir y dónde; además la arma, la prueba con tu `example`, la guarda encendida y revisa que la clave no salga por donde no debe.
4. Si el ícono o el grupo son nuevos, agrégalos en `resources/js/features/agent/gallery/icons.ts` y en `action-gallery.json`, y corre `npx vitest run resources/js/features/agent/gallery`.
5. **Hazla una vez con una cuenta de verdad**, en el celular, siguiendo solo lo que dicen los pasos. Después daña la clave, borra la tabla y apaga lo que se pueda apagar: lo que diga la app tiene que alcanzar para arreglarlo.

## Las marcas

| Marca | Cuándo se llena | De dónde sale |
|---|---|---|
| `[[x]]` | Una vez, al configurarla | Lo que se pega o se elige (`inputs`), un texto (`texts`), `[[columnas]]` (las que llena), `[[busca_en]]` (la columna por la que busca) y `[[busqueda]]` (el nombre que escribe la persona para encontrar algo) |
| `{{x}}` | En cada chat | Lo que pregunta el agente (`fields`) o lo que pone la app: `contacto.nombre`, `contacto.telefono`, `contacto.correo`, `conversacion.enlace`, `fecha.hoy` |

En la dirección van codificadas y en el cuerpo conservan su tipo: `"{{cantidad}}"` llega como el número `3`.

## El molde

| Parte | Qué lleva |
|---|---|
| `app` · `name` · `does` | Cómo se llama la app · qué hace, empezando por el verbo · una línea (hasta 85 letras) que diga para qué sirve, con las palabras de un dueño («Le avisa a tu equipo en un canal cuando…») |
| `group` · `icon` · `position` | `tables`, `automation`, `team` o `customers` · uno de `icons.ts` · su lugar, de diez en diez |
| `search` | Otras palabras con las que alguien la buscaría, en minúscula y sin tildes |
| `kind` | `read` si trae un dato (el agente la usa solo) · `write` si cambia o manda algo (el cliente confirma) |
| `needs` · `other` | Lo que hay que saber **antes** de empezar: un plan de pago, quién puede crear la clave · si también se llega por «Otra app» |
| `steps` | Los pasos para sacar la clave, uno por acción, con el nombre **exacto** de cada botón entre `**`. Si hay una página directa, su `url` |
| `after` | Lo que falta hacer en esa app cuando la prueba sale bien |
| `inputs` | Lo que se pega o se elige (abajo) |
| `when` | Cuándo la usa el agente: la persona lo cambia |
| `fields` + `texts` | Lo que pregunta el agente y el mensaje que se arma con eso. Con `"inside": "quotes"` un dato va dentro de una búsqueda y sus comillas no la cortan; con `"format": "email"` se revisa que sea un correo. Su `example` ya viene puesto en la prueba; en una tabla (`say`) lo reemplaza algo que sí está en ella |
| `columns` | En vez de `fields`: `fill` (las de una tabla que se llenan), `send` (los nombres los pone la persona) o `say` (las que puede decir) |
| `request` · `auth` | La llamada. **La clave va únicamente en `auth`**, nunca en la dirección ni en el cuerpo |
| `values.remove` | Letras que esa app entiende como una orden: en Slack, `<!channel>` avisa a todo el canal |
| `omit_empty` | `true` si esa app no acepta una casilla vacía |
| `response` | Qué hacer con lo que contesta (abajo) |
| `confirm` · `done` | Cómo empieza lo que confirma el cliente, con dos puntos · lo que se le dice al terminar |
| `test` · `success` | Qué va a pasar al probar («Crea una tarjeta de verdad…») · qué se dice si sale bien |
| `example` | Lo que contesta esa app cuando sale bien, como en su documentación |
| `errors` | Qué revisar según lo que contestó (abajo) |

### Lo que se pega o se elige (`inputs`)

- `secret`: una clave. Se guarda cifrada y no se vuelve a mostrar. Con `generate`, la app la inventa y la persona la copia allá.
- `address`: una dirección. Si **ella misma es la clave** (Slack, Zapier: quien la tenga puede escribir ahí), `"secret": true`. `pattern` dice cómo es y `wrong`, qué decir si no lo cumple; `parts` saca sus pedazos (`(?<base>app\w+)`); `sample` es una de mentira que sí cumple, para la prueba (corta: que no parezca una de verdad).
- `choice`: se elige de una lista que la app trae (`from`). **Nunca le pidas a la persona un número interno**: trae la lista y que elija por el nombre. `after` dice cuál va antes. `manual`, solo si con esa clave puede que no se deje leer.
- `text`: lo demás.

### Lo que contesta (`response`)

- `none`: que contestó bien, y nada más. Es lo normal en una que manda algo: lo que devuelva no se guarda ni se le dice al cliente.
- `note`: lo que sabe el agente cuando sale bien **y lo que no puede prometer**. Zapier contesta «recibido» aunque después falle todo: el agente dice que quedó enviado, no que está hecho.
- `list` + `each` + `max`: las filas que encontró. El agente solo recibe las columnas que la persona marcó.
- `ignore`: textos que no son un dato («Accepted»). `open`: el enlace de lo que se creó, para abrirlo desde la prueba. `warn`: contestó bien pero a medias.

### Qué revisar (`errors`)

Se dice el primero que coincida (`status`, `contains`, `equals`; `on: "timeout"` si no contestó a tiempo), así que lo particular va antes que lo general. Vale también con un 200: hay apps que dicen «recibido» y no hicieron nada.

- `text`: qué pasó **y qué tocar**, con el nombre del botón. Sin códigos.
- `fault`: `auth` (la clave), `gone` (ya no está), `changed` (cambió allá), `busy` (muchas a la vez), `no_result` (puede haber quedado: no se repite), `http_5xx`, `timeout` o `refused` (no aceptó ese dato: es de ese cliente y no de la acción).
- `sure: true` si no se arregla esperando: la acción se pausa a la primera y a quien administra le llega ese texto.
- `fix`: a dónde lleva el botón: `key`, `address`, `choose`, `columns`, `text`, `share` (algo que se hace allá) o `retry`.

## Cómo suena

Español neutro, de tú, corto. «La dirección que te dio Slack», no «la URL del webhook». Los nombres de los botones van como salen en su pantalla, aunque estén en inglés. Lo que la app hace con la clave se dice al lado: «La guardamos cifrada y no la volvemos a mostrar».
