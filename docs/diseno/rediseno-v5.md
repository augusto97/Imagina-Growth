# Sistema de diseño v5: terminado y con criterio (0.84.0)

> Reemplaza el color, las superficies y la forma de [`rediseno-v4.md`](rediseno-v4.md). La navegación sigue siendo la de
> [`enfoque-v3.md`](enfoque-v3.md); los campos (§4 de v4) y la marca configurable (§10 de v4) siguen vigentes.
> Los valores viven en `hub/resources/css/app.css` y los mide `hub/resources/js/lib/designTokens.test.ts`.

Lo que dijo el dueño: «gráficamente siento que podría ser mejor, no se siente todavía tan premium y pulida, sigo sintiendo que
le falta». Se recorrieron 89 pantallas en computador, oscuro y celular. Esto es lo que le faltaba y cómo se resuelve.

## 1. Por qué no se sentía terminada

1. **Todo pesaba igual.** Tarjetas blancas con el mismo borde sobre un fondo casi blanco, sin nada adelante ni atrás.
2. **Cajas dentro de cajas.** Una tarjeta con cinco cajitas con borde adentro, cada una con su cifra.
3. **Color sin significado.** Un cuadrito de color por métrica, ámbar en tres avisos a la vez, botones llenos en cada fila.
4. **Colores de aviso sucios.** Los fondos eran el color del texto con transparencia: cafés y rosados grisáceos.
5. **Letra sin escala.** 11, 11.5, 12, 12.5, 13 y 13.5 px mezclados; títulos en MAYÚSCULAS con espacios.
6. **Lo mismo dos veces.** La miga decía «Clientes» encima del título «Personas» y el menú ya lo marcaba.
7. **Nada se movía ni respondía.** 355 botones con `loading` no mostraban nada mientras trabajaban; los menús aparecían de golpe.

## 2. Los seis principios

1. **Una sola cosa manda por pantalla.** Se ve en dos segundos qué es lo importante y qué se puede hacer. Hay **una** superficie
   de tinta (`HeroCard tone="ink"`) o ninguna, y **un** botón lleno por bloque.
2. **La jerarquía la dan el fondo, el espacio y la letra**, no un borde en cada cosa. Antes de poner una caja: ¿basta con
   una línea de pelo o con más espacio?
3. **El color dice algo o no está.** Ámbar = pide atención. Verde = salió bien. Rojo = falló o se pierde. Azul = conviene saber.
   Violeta (`ai`) = lo hizo la IA. Marca = lo que se puede tocar o lo activo. Lo demás es gris. Como mucho **un** bloque ámbar
   a la vista a la vez.
4. **Cada dato aparece una vez.** Ni la misma cifra dos veces en grande, ni el mismo estado repetido en todas las filas: si casi
   todas están igual, se dice una vez arriba.
5. **Responde siempre.** Lo que se toca cambia al pasar el mouse, al enfocar y al presionar; lo que tarda lo muestra; lo que se
   borra se confirma o se deshace.
6. **Se lee y se toca bien.** Texto de lectura de 13 px o más, 12 px solo para datos de apoyo, contraste AA en claro y oscuro, y
   40 px de zona de toque en el celular.

## 3. Armazón y superficies

| Nivel | Token | Dónde |
|---|---|---|
| Lienzo | `sidebar` | la barra lateral y el marco de la ventana (desde `lg`) |
| Página | `background` | el panel redondeado (`rounded-2xl`, línea de pelo) donde va el contenido; en el celular llega a los bordes |
| Tarjeta | `card` | el contenido; línea de pelo (`border`) y sombra corta (`shadow-xs`) |
| Grupo dentro de una tarjeta | `muted` al 60 % | cuando de verdad hay que separar algo adentro |
| Encima de todo | `popover` | menús, diálogos, cajones (`shadow-md`, `shadow-lg`) |

- **Líneas:** `border` (de pelo, con transparencia: sirve sobre cualquier fondo) y `border-strong` para lo que se toca (botón
  `outline`). Nunca `border-gray-…` ni un borde de 2 px.
- **Radios:** botones y campos `rounded-md` (10), grupos `rounded-lg` (12), tarjetas `rounded-xl` (14), diálogos y héroe
  `rounded-2xl` (18). Una caja dentro de otra lleva un radio menor.
- **Aire:** tarjeta de 16 px en el celular y 20 px desde `sm`; entre tarjetas 12–16 px; entre secciones 24–32 px.

## 4. Botones

| Variante | Para |
|---|---|
| `default` | la acción principal del bloque. **Una** |
| `outline` | las demás acciones a la vista |
| `soft` | la acción que se repite en cada fila («Atender», «Escribir») |
| `ghost` | acciones de una barra, «Cancelar», «Ver más» |
| `destructive` | solo en el diálogo que confirma el borrado; la entrada para borrar es `ghost` o va en «Más» |
| `brand` | la llamada de un bloqueo o una bienvenida |

- `loading` muestra el círculo que gira y evita el doble toque: úsalo siempre que se guarde algo, no cambies el texto a «Guardando…».
- Texto: verbo y objeto («Crear campaña»), sin «Haz clic aquí» ni dos botones con el mismo texto que hacen cosas distintas.
- Solo ícono: lleva `aria-label` y tooltip.
- Alto: 36 px (`md`), 32 (`sm`, para una fila o una barra) y 40 (`lg`); con el dedo, 40 todos. El texto, siempre `text-support`
  (`text-body` en `lg`): lo que cambia de un tamaño a otro es el aire, no la letra.

## 5. Tarjetas y datos

- **Encabezado de tarjeta:** `CardHeading` (`title`, `description`, `help`, `action`). No armes otro.
- **Lista dentro de una tarjeta:** de borde a borde, `CARD_ROWS` en la lista y `CARD_ROW` en cada fila (con `CARD_ROW_LINK` si se
  abre). La tarjeta lleva `overflow-hidden`. Nada de una caja con borde por fila.
- **Varias cifras de lo mismo:** `FigureStrip` con `FigureItem` (`components/ui/figures.tsx`), no cajitas. `bleed` de borde a borde.
- **Métricas de una pantalla:** `StatCard` (con su ícono gris opcional; ya no lleva color) o `StatList` en el celular.
- **La cifra que justifica la pantalla:** `HeroCard tone="ink"` con `value`. Una por pantalla y solo si la cifra lo merece.
- **Tablas:** `Table` dentro de `Card` con `overflow-hidden`. Texto a la izquierda, cifras a la derecha con `tabular-nums`. Un
  dato que falta es «—» en `text-muted-foreground/60`. La primera columna es la que se lee: `font-medium text-foreground`; las
  demás en `text-muted-foreground` si son de apoyo.
- **Panel de al lado (la persona en el chat, la hoja de un lead):** apartados `SideSection` (`components/ui/side-section.tsx`)
  dentro de un `SIDE_SECTIONS`, separados por una línea y sin tarjetas. La acción del apartado va a la derecha de su título
  (`SIDE_ACTION`), el enlace a la pantalla completa con `SIDE_LINK` y los datos cortos con `SideFacts`. Un apartado sin datos **no
  sale**: nada de «Todavía no hay…» apilados.
- **Personas:** `Avatar` (`seed` = su ID) y el nombre. Nunca un círculo de iniciales hecho a mano.
- **Estado:** `Badge` con texto, o `StatusDot` y texto en una fila. Un estado normal («Activo» en las 20 filas) no lleva insignia
  de color: el color queda para el que es distinto.
- **Lo que se repite en cada fila** (la etapa, el interés, el asesor) va como texto con un signo pequeño, sin caja. El interés
  de un lead es siempre `TemperatureTag` (tres barras y su palabra; solo «Caliente» lleva color): en rojo se leía como error.
  El asesor es su avatar, con el nombre para lectores de pantalla. Lo que no hay es una raya tenue (`text-muted-foreground/50`).
- **Lo que es igual en casi todas las filas** se dice una vez arriba. Una columna en la que todas dicen «Sin datos» no se muestra.
- **Lo que no se puede hacer** no es un botón apagado en cada fila: el motivo va una vez y en palabras, arriba de la lista.
- **Una acción de nombre largo** (una estrategia) es una fila: el nombre como texto y un botón corto («Prender») con el nombre
  completo en `aria-label`.
- **Cifras que no dicen nada:** con todo en cero no van tres ceros, va la línea que dice qué falta para empezar. Una cifra que
  todavía no existe no se muestra: ni raya ni «$0».
- **Portada de una sección** (`features/sections/SectionHomePage.tsx`): una sola pieza con lo primero por hacer y, debajo, un
  `FigureStrip` sin repetir la cifra que ya se dijo; cada cifra lleva a su lista. Las herramientas son celdas de una misma lista,
  con un «para qué sirve» de hasta 80 caracteres. El botón del encabezado nunca repite el de «Empieza por aquí».
- **Filas de Conexiones y de ajustes:** para qué sirve en una frase que cabe sin «…»; lo completo va en la hoja. Lleno, solo el
  botón del siguiente paso, y todos los botones con el mismo ancho.

## 6. Avisos

- `Callout` para lo que conviene saber o hacer. **Uno a la vista**: si hay tres, se juntan en uno con su lista o se ponen en orden y
  se muestra el primero con «y 2 más».
- Tono: `warning` solo si la persona tiene que hacer algo; `info` si solo conviene saberlo; `neutral` para una nota al pie.
- El título dice qué pasa y el botón qué hacer. Si no hay nada que hacer, probablemente no es un aviso.
- **Una vez por pantalla.** Si varias tarjetas salen de la misma respuesta, un error y no uno por tarjeta. Si arriba ya dice que
  falta conectar la IA, la sección no lo repite: dice en gris qué cambia ahí.
- Lo que hace la IA (una sugerencia, un resumen, un mensaje suyo) va con `ai-soft`, `ai-line` y `ai`; su ícono solo, con `ai-icon`.
- **Franjas finas** (las de un chat: quién atiende, un recordatorio, un seguimiento): fondo neutro y una línea abajo. El color va
  solo en el ícono; con el fondo pintado, tres franjas parecen tres alarmas.
- **Lo que no salió** (un mensaje, un guardado) se queda donde la persona lo dejó, dice por qué y ofrece «Reintentar» y «Editar».
  Un aviso que desaparece a los cuatro segundos no basta para algo que se perdió.
- **Lo que no se pudo actualizar** se sigue viendo: `<StaleLine query={…} />` arriba y `blockedByError(consulta)`
  (`lib/staleQuery.ts`) en lugar de `consulta.isError`. Solo reemplaza la pantalla lo que ya no existe o no se puede ver (401, 403,
  404 y 410).
- **Un error técnico** (inglés, SQL, un código) va al registro, nunca a la pantalla: ahí va qué pasó y qué hacer.

## 7. Letra y logos

| Clase | Uso |
|---|---|
| `text-title` 24/32 | título de la página (lo pone `PageHeader`) |
| `text-section` 17/24 | título de una sección fuera de una tarjeta, o de un diálogo |
| `text-heading` 15/24 | título de una tarjeta (lo pone `CardHeading`) o de una fila que hace de tarjeta |
| `text-body` 14/22 | texto y campos |
| `text-support` 13/20 | apoyo, tablas densas, avisos |
| `text-caption` 12/16 | fecha, unidad, nombre de una cifra: lo más chico que hay |
| `text-figure` 28/36 | cifra de una tarjeta |
| `text-hero` 40/48 | cifra héroe |

Peso 600 para títulos y cifras, 500 para lo que se toca y los nombres, 400 para lo demás. Mayúscula solo al inicio. Las cifras,
con `tabular-nums`. Un texto de más de dos líneas no pasa de unos 70 caracteres por renglón (`max-w-prose`).

**Logos.** Lo que se conecta se reconoce por su logo, no por una letra o un ícono parecido: `BrandMark` y `BrandGlyph`
(`components/ui/brand-mark.tsx`) para las redes, `ServiceMark` y `ServiceGlyph` (`components/ui/service-mark.tsx`) para los servicios
(pagos, IA, agenda, copias, WordPress); los dos van sobre la baldosa neutra de `MarkTile`. Siempre al lado del nombre escrito, así
que son decorativos; nunca se recolorean ni se usan para otra cosa. Si no tenemos el logo exacto (Wompi, OpenAI, Amazon S3), un
`IconTile` y el nombre: nada de aproximaciones.

## 8. Movimiento

Menús, diálogos, cajones y avisos aparecen con las clases `.igr-pop`, `.igr-dialog`, `.igr-overlay`, `.igr-sheet-*` y `.igr-toast` (ya
van en los componentes). Lo demás: `transition` de 150–200 ms en color, borde y sombra. Todo se apaga con
`prefers-reduced-motion`. Nada parpadea al cargar: `Skeleton` del tamaño de lo que viene (con `Delayed` si suele tardar poco).

## 9. Recetas por tipo de pantalla

**Lista (Personas, Campañas, Automatizaciones, Plantillas).** `PageHeader` con la acción principal → una fila de buscador y filtros
(`Input`, `Chip`, `SegmentedControl`), sin tarjeta alrededor → la tabla o la rejilla en **una** tarjeta → cuántas hay y paginación.
Seleccionar varias muestra la barra de acciones abajo, no arriba de todo. Vacía: `EmptyState` con el beneficio y el botón; vacía por
los filtros: una línea y «Quitar filtros».

**Detalle (una persona, un lead, una campaña).** Miga para volver, nombre y estado en el encabezado, acciones a la derecha → a la
izquierda lo que cambia (historia, mensajes), a la derecha los datos en filas → lo poco usado, plegado. Los datos van como lista de
«nombre: valor» con líneas de pelo, no en cajas.
En el panel junto al chat, primero lo que sirve para atender ahora y al final lo que se usa una vez.

**Resultados.** Los filtros en una sola fila → la cifra que manda → de dos a cuatro métricas → una gráfica por pregunta con su
título en palabras («De dónde llegan los que compran») → el detalle en tabla.

**Ajustes y formularios.** Una columna de hasta 720 px. Grupos con título y una línea de para qué sirve; etiqueta arriba, ayuda
debajo en `text-support`. Lo avanzado, plegado con `Fold` (`components/ui/fold.tsx`). «Guardar» pegado abajo y visible solo
cuando hay cambios; se avisa antes de salir sin guardar (`useUnsaved`). El error va debajo del campo y dice cómo arreglarlo. Un
campo nuevo es un `Field` (`components/ui/field.tsx`): etiqueta, control, error y ayuda en una pieza; `FieldError` marca su
campo y, al guardar, lleva el foco al primero que falla.

**Diálogo.** Título de la acción, una frase si hace falta, los campos y a la derecha «Cancelar» (`ghost`) y el botón con el verbo.
En el celular ocupa el ancho y los botones quedan a la vista. Un asistente de más de tres pasos es una página, no un diálogo.

**Celular.** Lo primero que se ve es contenido, no tres filas de controles. Dos métricas por fila. Las acciones caben en una
línea o van en «Más». Lo que se toca mide 40 px: `Button`, `Input`, `Select`, `Checkbox`, `Switch`, `Chip`, `SegmentedControl` y las
pestañas ya lo hacen solos con el dedo (no agregues `pointer-coarse:h-10` en cada uno). Un botón hecho a mano usa una de
`components/ui/touch.ts`: `TOUCH_TALL` (crece), `TOUCH_ICON` (crece a lo alto y a lo ancho), `TOUCH_LINE` (un enlace en un renglón: no
lo separa) o `TOUCH_AROUND` (un ícono suelto que no puede crecer: se agranda solo la zona). Una fila de más de tres íconos sin
nombre no se entiende: el resto va en «Más», con palabras. Las tablas se vuelven filas con el dato principal arriba y el apoyo abajo.

**Con el teclado.** Al abrir algo desde una lista (un chat, una ficha) el foco pasa a lo que se abrió, y Escape lo devuelve a la
fila. Si entre la lista y lo importante hay más de diez paradas, un enlace «Ir a…» visible al enfocarlo es la primera. Los
botones que cambian lo que se ve en la misma lista llevan `aria-pressed`; `role="tab"` es solo para `Tabs`.

**Elegir.** Un grupo de opciones se recorre con las flechas: `useRadioGroup` (`hooks/useRadioGroup.ts`), `ChoiceCard` o `RadioRow`;
nunca un `role="radio"` a mano (una prueba lo revisa). Lo que tiene efecto al elegirlo (la etapa, el asesor, la columna de un tablero)
es un `PickMenu` (`components/ui/pick-menu.tsx`), no un `<select>`, que lo aplicaría con cada flecha; y se puede deshacer.

**Lo que tiene hora.** «Hace 5 minutos» y «esperando 12 min» se calculan con `useNow()` (`hooks/useNow.ts`): sin él se quedan
congelados hasta recargar.

## 10. Lista para revisar una pantalla

- [ ] ¿Se entiende en dos segundos qué es y qué se puede hacer? ¿Hay un solo botón lleno por bloque?
- [ ] ¿Quedó alguna caja con borde dentro de otra? ¿Alguna cifra o estado dos veces?
- [ ] ¿El color dice algo? ¿Hay más de un bloque ámbar?
- [ ] ¿Algún botón dice que trabaja y no se ve? ¿Algo que falla se pierde sin que la persona se entere?
- [ ] Clases: nada de `text-[11px]`, `uppercase`, `tracking-wide`, `border-2`, `opacity-60` en texto, `bg-warning/10`, `text-amber-…`
      ni colores de Tailwind sueltos para un estado: usa los tokens.
- [ ] Vacía, cargando, con error, con un dato, con muchos y con nombres largos.
- [ ] Claro, oscuro, 390 px, 768 px y 1440 px, y con el teclado (foco visible, orden lógico, Escape).
- [ ] El texto está en `locales`, habla de «tú», es neutro y corto.
