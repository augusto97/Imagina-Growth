# Rediseño v4: una interfaz más limpia, compacta y agradable (0.25.0)

> **Reemplazado en parte por [`rediseno-v5.md`](rediseno-v5.md) (0.84.0):** el color, las superficies, la forma, los botones, la
> letra y el movimiento son los de v5. Siguen vigentes los campos (§4) y la marca configurable (§10).
>
> Reemplaza el sistema visual de [`rediseno-v2.md`](rediseno-v2.md) §7 (color, campos, forma) y lo que dice
> `hub/CLAUDE.md` §14 de los tokens. La arquitectura de información sigue siendo la de [`enfoque-v3.md`](enfoque-v3.md);
> la plantilla de página, la tipografía, el diseño adaptable y los estados vacíos de v2 siguen vigentes.
>
> **Estado: implementado en la 0.25.0** (diciembre de 2026). El contraste de los tokens lo revisa
> `resources/js/lib/designTokens.test.ts`. La guía de estilo que mostraba los componentes se quitó en la 0.26.1: no le
> servía al dueño y los componentes están documentados en el código (`components/ui`, `ui.test.tsx`).

---

## 1. Diagnóstico (capturas de la 0.24.2, escritorio, oscuro y celular)

Lo que dijo un usuario: «los formularios o campos de texto de casi todo no son agradables, le faltan cosas visualmente y
algunas cosas están recargadas y debería ser más compacto». Lo que se vio al recorrer las pantallas:

1. **Campos duros.** Borde gris fuerte (3:1 en reposo), fondo transparente, la flecha del sistema en las listas
   desplegables y casillas y opciones del navegador (distintas en cada sistema operativo). Todo formulario se veía como
   una cuadrícula de rectángulos marcados.
2. **Cajas dentro de cajas.** Tarjetas con listas que llevaban su propio borde, cifras en cajas con borde y la barra
   lateral con tres cajas con borde apiladas (negocio, buscador, IA). Cada borde suma ruido.
3. **Color genérico.** El índigo por defecto de Tailwind (#4F46E5) con neutros pizarra fríos (azulados) y un modo oscuro
   azul marino. Correcto, pero se veía como una plantilla.
4. **Barras recargadas.** En el chat, seis botones con borde en la cabecera (asignar, estado, «¿Quién es?», etiquetas,
   procedimiento, caso de prueba); en el perfil, cada cifra en su caja con borde.
5. **Detalles que se notan.** Las opciones (radio) de algunas pantallas salían cuadradas y sin relleno al elegirlas:
   el preflight de Tailwind les ganaba a los estilos sin especificidad (§4.3).

## 2. Referencias

Se compararon las interfaces que la gente asocia con «premium» en herramientas de trabajo diario y de conversaciones:

| Producto | Qué se tomó |
|---|---|
| **Linear** | neutros con un toque de color (no grises puros), barra lateral sin cajas, la entrada activa como una «pastilla» blanca con sombra, oscuro gris carbón y no azul |
| **Attio** | campos con borde suave que se marca al pasar el puntero, foco con halo de color, agrupar con fondo tenue en lugar de bordes |
| **Stripe** | botones llenos con relieve (un filo de luz arriba y una sombra corta), contraste medido en cada token |
| **Vercel (Geist)** | jerarquía con muy pocos bordes, radios generosos y consistentes, densidad compacta |
| **Intercom y Front** | cabecera del chat con acciones de texto (sin bordes), datos del cliente en bloques tenues |
| **Radix Colors** | escalas de neutros con el mismo tono que la marca y pasos medidos para fondo, hover y borde |

## 3. Color

Se probaron tres paletas en un tablero lado a lado (iris con gris lavanda, índigo refinado con zinc y violeta con
piedra cálida) y tres bordes de campo. Ganó **iris con gris lavanda**: el violeta azulado se siente más propio y
amable que el índigo de fábrica, y los neutros con un toque del mismo tono (croma bajo, tono 285) hacen que todo
combine sin verse frío.

| Token | Claro | Oscuro | Uso |
|---|---|---|---|
| `primary` | `oklch(0.53 0.2 282)` #6051D9 | `oklch(0.75 0.135 282)` #A1A2FF | marca: botón principal, enlaces, lo activo |
| `brand-2` | `oklch(0.55 0.22 300)` #8843DB | `oklch(0.74 0.15 305)` #C190F6 | acento del degradado de marca |
| `brand-soft` | #EFF1FF | #252543 | tinte de la marca (botón `soft`, avisos de marca) |
| `background` | #F9F9FC | #0E0E12 | fondo de la página (y de las barras del sistema) |
| `card` | #FFFFFF | #15161A | tarjetas, campos, menús |
| `sidebar` | #F5F5F9 | #0B0B0E | barra lateral |
| `foreground` | #1A1A23 | #F3F3F6 | texto |
| `muted-foreground` | #62626C | #A3A4AD | texto de apoyo |
| `muted` / `accent` | #F2F2F6 / #EEEEF3 | #1F1F23 / #232329 | fondo tenue para agrupar / hover |
| `border` | #E6E6EA | #28282E | bordes de tarjetas y separadores |
| `input` | #B3B3BA | #414249 | borde del campo en reposo |
| `input-strong` | #909098 | #62626B | borde del campo en hover, casillas |
| `ring` | #685DDE | #9192F3 | anillo de foco |

- **Semánticos** (`success`, `warning`, `destructive`, `info`): los claros no cambian; en oscuro suben de luminosidad
  hasta que las insignias y los textos pasan AA sobre la tarjeta (en la 0.24.2 algunas ya fallaban por poco).
- **Sombras** con tinte del mismo tono (`oklch(0.25 0.03 285 / …)`), nunca negro puro.
- **Gráficas:** `--chart-1…6` **no cambian**: están validadas para daltonismo en claro y oscuro y cambiarlas obligaría
  a validarlas otra vez. El primer color de las gráficas sigue siendo el índigo de antes; convive bien con el iris.
- **Lo que ve el cliente final no cambia:** el color por defecto de los widgets, el chat de la web, el PDF y los
  correos sigue siendo #4F46E5 (es la marca por defecto del negocio, no la del panel).
- **Barras del sistema:** siguen al fondo: #F9F9FC y #0E0E12 (`lib/systemBars.ts`, `app.blade.php` y los manifiestos;
  `systemBars.test.ts` revisa que coincidan).

## 4. Campos y controles

### 4.1 Campos de texto, listas y áreas de texto

Un solo estilo para todos (`fieldClass` en `components/ui/input.tsx`, que usan `Input`, `Select` y `Textarea`):

- Fondo de tarjeta (no transparente), borde suave (`input`), sombra mínima y radio de 10 px.
- **Hover:** el borde se marca (`input-strong`). **Foco:** borde de la marca y halo de 4 px de la marca al 15 %.
- Error (`aria-invalid`): borde y halo rojos. Desactivado: fondo tenue y texto de apoyo.
- Texto de 14 px; **16 px en el celular** (`max-sm:text-base`), así iOS no acerca la pantalla al tocar el campo.
- Alto de 36 px (32 px con `h-8` en barras densas).
- `Select` con **chevrón propio** (`select-chevron`, el mismo ícono en claro y oscuro) en lugar de la flecha del
  sistema. Una lista múltiple (`<select multiple>`) usa `fieldClass` sin chevrón.

**Accesibilidad del borde.** WCAG pide 3:1 para lo que identifica un control. El borde en reposo queda en ≈2,1:1 (claro)
y ≈1,8:1 (oscuro) a propósito, porque el campo se reconoce también por su fondo de tarjeta, su sombra, su etiqueta
visible y su tamaño; el borde llega a 3:1 en hover (`input-strong`, 3,2:1 y 3,0:1) y el foco a 5:1 (`ring`). Es la misma
decisión de Linear, Attio y Stripe. Esto reemplaza el «`input` con 3:1» de la auditoría U7 y de v2. La prueba
`designTokens.test.ts` exige que el reposo quede entre 1,6:1 y 3:1 y que hover y foco pasen 3:1.

### 4.2 Botones

- **Llenos** (`default`, `brand`, `destructive`): relieve con `raised` (filo de luz arriba + sombra corta); al pasar el
  puntero bajan un poco el tono y al presionar bajan un píxel.
- **`outline`**: tarjeta con borde suave; en hover el borde se marca.
- **`soft`** (nuevo): tinte de la marca sin borde, para la acción que se repite en cada fila de una lista («Atender»).
- **`ghost`**: para acciones de una barra (la cabecera del chat): texto con ícono, sin borde.
- `sm` mide 32 px con texto de 12 px; `md` 36 px; `lg` 40 px.

### 4.3 Casillas y opciones

Todas las casillas y opciones del panel, también las sueltas que no pasan por `Checkbox`, tienen el mismo aspecto
(`app.css`, capa `base`): 16 px, borde `input-strong`, relleno de la marca con su palomita (o el guion del estado
indeterminado) y punto para la opción elegida. Van con selectores de atributo (`input[type='radio']`), no con
`:where()`: el preflight de Tailwind pone `border-radius: 0` y fondo transparente a todo `input`, y dentro de la misma
capa le gana a un selector sin especificidad (por eso algunas opciones salían cuadradas y sin relleno). Las utilidades
(tamaño, margen, `sr-only`) siguen ganando por estar en una capa posterior.

### 4.4 Interruptores, etiquetas y pestañas

El interruptor apagado usa el borde del campo (`input`) y se marca en hover. Las etiquetas (`Label`) van con el color
del texto. La pestaña activa pisa la línea de la lista (`-mb-px`), con 8 px menos de alto.

## 5. Superficies y densidad

- **Menos bordes.** Dentro de una tarjeta, se agrupa con fondo tenue (`rounded-lg bg-muted/60`), no con otra caja con
  borde: las cifras del perfil del chat, la ficha del lead, la presencia del visitante web y las listas del Inicio
  («chats que esperan», estrategias).
- **Tarjetas** con 16 px de relleno en el celular y 20 px desde `sm`; el pie de tarjeta con fondo tenue.
- **Tablas:** encabezado con fondo tenue y hover de fila suave.
- **Cabecera de página** más compacta (20 px debajo en lugar de 24) y descripción con `text-pretty`.
- **Avisos** (`Callout`) con borde casi invisible y fondo del tono; el neutro sin borde.
- **Capas de diálogos y cajones** (y ⌘K) con un oscuro del mismo tono de la paleta en lugar de pizarra.
- **Mosaicos de íconos:** el tono `slate` usa los neutros de la paleta.
- **Radios:** `sm` 8, `md` 10 (botones y campos), `lg` 12, `xl` 14 (tarjetas), `2xl` 18 (héroe, diálogos, cajones);
  `--radius` 0,75 rem.

## 6. Navegación

- **Barra lateral sin cajas.** El negocio es una fila (sin borde ni sombra) con su menú; el buscador es un campo tenue
  sin borde; «Pregúntale a la IA» es una fila con el texto de la marca que se tiñe al pasar el puntero.
- **La entrada activa** (barra lateral y árbol de la sección) es una pastilla de tarjeta con sombra, sin anillo.

## 7. Pantallas que se ajustaron además de los componentes

- **Chat de la bandeja:** asignar y estado como botones de texto (sin borde); «¿Quién es?» y etiquetas sin caja hasta
  pasar el puntero; la fila de herramientas con menos espacio. El perfil sin cajas con borde.
- **Inicio:** las listas de «chats que esperan» y de estrategias sobre fondo tenue; «Atender» de un chat que pasó la IA
  en `soft` (antes, un botón lleno por fila).
- **Conexiones** y **quiz:** las listas desplegables nativas que quedaban pasan a `Select` / `fieldClass`.

## 8. Cómo se mantiene

- Un color nuevo o un cambio de valor se mide con `designTokens.test.ts` (texto AA en claro y oscuro, borde de campo y
  foco) y `systemBars.test.ts` (fondo = barras del sistema).
- Un campo nuevo usa `Input`, `Select` o `Textarea`; si necesita algo propio (un `<select multiple>`, un contenedor que
  imita un campo), parte de `fieldClass`.
- Una acción repetida por fila usa `soft` u `outline`, nunca un botón lleno por fila.
- Dentro de una tarjeta no se dibuja otra caja con borde: fondo tenue.

## 9. El chat en el celular (0.25.1)

Lo que se ajustó después de usar la 0.25.0 en el celular, en modo oscuro (capturas de quien la usa):

- **La barra de la IA era invasiva.** Un recuadro de dos o tres líneas con el porqué, el resumen y hasta tres botones
  le quitaba cerca de un tercio de la pantalla a los mensajes. Ahora es **una sola línea de 36 px**: el ícono, qué pasa
  en pocas palabras («La IA te pasó este chat», «IA en pausa · vuelve 3:40 p. m.», «La IA atiende este chat»), la
  acción que toca a la vista («Tomar» o «Devolver», con la etiqueta corta en el celular) y el resto en «Más». Tocar la
  línea despliega el detalle: la frase completa, qué agente atiende y el resumen que dejó la IA al pasar el chat. Los
  avisos «La IA no respondió» y las instrucciones activas son franjas delgadas debajo, no recuadros.
- **«Vender desde el chat» se veía roto.** Las imágenes que no cargaban dejaban el ícono de imagen rota del navegador y
  los nombres se cortaban. Cada producto lleva una miniatura que, si no hay imagen o no carga, muestra el ícono del
  producto; la imagen se pide sin el origen (`referrerPolicy="no-referrer"`), porque muchas tiendas la bloquean cuando la
  pide otra página. El nombre va en dos líneas y en el celular las acciones bajan a su propia línea.
- **El perfil del contacto no llegaba hasta abajo.** Se abría en un diálogo con alto máximo y margen arriba. Ahora es una
  hoja lateral de arriba a abajo (a todo el ancho en el celular) que respeta la zona segura de arriba.
- **La nota interna se veía pegada.** Las pestañas del editor eran píldoras con borde que se partían en dos líneas y el
  cuadro de la nota tenía un borde ámbar grueso. Ahora son una fila de pestañas que se desplaza de lado y la nota (ámbar)
  y la instrucción para la IA (violeta) solo tiñen el cuadro.
- **La barra del editor se partía en el celular (0.37.1).** Con el micrófono, «Enviar» bajaba a una segunda línea. Ahora
  la barra va siempre en una línea: las herramientas se deslizan de lado con el borde desvanecido, y el reloj, el
  micrófono y «Enviar» quedan fijos a la derecha. Por debajo de `sm`, «Enviar», «Agregar nota», «Guardar instrucción» y
  «La IA sigue» se ven solo con su ícono, y el lector de pantalla los nombra igual.
- **El texto del chat casi no se podía ajustar.** Tres tamaños fijos y un interruptor de «compacto». Ahora hay
  **tamaño de letra** de 12 a 18 px (barra y botones «A»), **interlineado** (compacto, normal, amplio) y **espacio entre
  mensajes** (juntos, normal, separados), con la vista previa en vivo. Lo elegido antes se traduce solo.
- **Conversaciones estaba escondida.** Era una sección con página de entrada: dos toques para llegar a la bandeja, y en
  el celular dentro del menú. Ahora **Conversaciones lleva directo a la bandeja** y muestra el número de chats que esperan
  a una persona, en el color de aviso (el mismo del Inicio y de la bandeja, 0.84.0), o los sin leer si no espera nadie, en
  la barra lateral, contraída o no. En el
  celular y la tableta hay una **barra de abajo** con Inicio, Chats (Conversaciones: el nombre largo no cabe en un
  quinto del ancho del celular), Clientes, Resultados y «Menú»; se esconde
  con un chat abierto en el celular, para que el editor tenga todo el espacio.

## 10. El color de la marca es configurable

El iris es el color de fábrica. Desde Plataforma → Marca (hub/CLAUDE.md §16) el superadmin elige el color principal,
un acento opcional, las esquinas (rectas 6 px, suaves 12 px —la de fábrica—, redondas 16 px de `--radius`) y el tema
por defecto. Con un color se derivan los tokens de la marca en claro y en oscuro (`BrandPalette` en PHP y
`lib/brandPalette.ts` en la SPA, con los mismos casos de prueba): si un tono no llega a 4,5:1 sobre las superficies del
panel se mueve su luminosidad hasta que llegue (y en oscuro se aclara), y el texto de los botones (blanco o casi negro)
se elige por contraste. La pestaña muestra el original y el ajustado, y una vista previa en claro y oscuro antes de
guardar. Los neutros, los semánticos, las gráficas y las barras del sistema no cambian con la marca. La marca blanca de
una agencia usa la misma derivación en los paneles de sus clientes.
