# 0.96.0: cómo se trabaja

Imagina Growth es un SaaS de WhatsApp, IA y CRM para **cualquier tipo de negocio** en LATAM (tiendas y servicios): textos y ejemplos neutros. Tu
copia trae todo hasta la 0.95.0 y el contrato común de la 0.96.0 (la tabla de «Quién construye qué» del diseño). La 0.96.0 se reparte en tres partes (A, B y C) que se construyen a la vez en copias distintas; tú
haces la tuya de punta a punta: hub, panel, textos, pruebas y documentos.

**Lee primero** `docs/diseno/correo-que-entra.md` (el diseño, aprobado por el dueño): tu parte manda; las demás, para no pisarlas (la tabla de «Quién construye qué»).
**Cómo se recibe y se reenvía un correo** está en `$S/a96/correo-hechos.md` con su fuente: es tu única fuente; lo «sin confirmar» no se afirma. Un correo de prueba nunca lleva datos de una persona real.

## Dónde trabajas
- Tu copia: `$S/<copia>` con `S=<carpeta de trabajo>` (rama local `wip-096-…`, con vendor y node_modules). **Solo escribes
  ahí** y en `$S/a96/notas-<copia>.md`. No toques `/home/user/Imagina-Growth`, `$S/w83` ni las copias de los demás.
- Atajos (`$S/tfx/`, el primer argumento siempre es tu copia):
  `pest.sh <copia> tests/Feature/…` · `vitest.sh <copia> resources/js/features/…` · `tsc.sh <copia>` · `eslint.sh <copia> archivos` ·
  `stan.sh <copia> app/…` · `artisan.sh <copia> …` · `com.sh <copia> "título" "cuerpo" rutas` (commit **local**; nunca `git push`).
  PHP es `php-zts`; Pint: `cd $S/<copia>/hub && php-zts vendor/bin/pint archivos`. **No hay Prettier: nunca corras `prettier --write`** (el código
  va a mano, ~200 columnas, 4 espacios; imita el archivo). ESLint sí puede arreglar. Los JSON de textos se editan insertando líneas (conserva el formato) y se validan después.
- Ver la app (la base de ejemplo de tu copia estará lista un minuto después de que empieces; compruébalo con `ls $S/a96/base-lista`):
  `web.sh <copia>` en segundo plano (compila el panel, migra y sirve en tu puerto; después de cambiar el panel basta `npx vite build` en `hub/`),
  `entrar.sh <copia> demo` una vez (y `agencia` si la necesitas) y `WS=<id> node $S/tfx/ver.mjs <copia> demo <carpeta> <l|d|m> ruta…` para capturas (computador claro, oscuro,
  celular; las deja en `$S/shots/<carpeta>/`, míralas con Read). Los IDs de los negocios de ejemplo están en `$S/a86/negocios.txt`; usuarios `demo@growth.test` y `agencia@growth.test`, clave
  `demo-growth-2026`. No compiles el panel mientras corren pruebas de PHP en tu copia.
- La máquina es compartida (4 núcleos, 15 GB, varios agentes): una cosa pesada a la vez, solo las pruebas de lo tuyo (nunca la suite completa), comandos de menos de 2 minutos; lo
  largo, de fondo y en partes. Los atajos ya hacen fila entre todos: si uno espera, está esperando su turno.

- **GitHub corre la revisión completa (tipos, ESLint, Larastan y todas las pruebas) al unir:** no corras ESLint ni la suite completa; corre las pruebas de lo que tocaste. `tsc` y ESLint comparten una fila larga: mientras esperas, sigue escribiendo.

## Reglas
1. **Primero la prueba que falla** (Pest o Vitest) y después el cambio.
2. La especificación manda: `docs/modulos.md`, `docs/eventos.md`, `docs/modelo-de-datos.md`, `docs/cumplimiento.md`, `docs/inteligencia.md`, `docs/diseno/*.md`, `hub/CLAUDE.md` (son larguísimos: busca
  con grep y corta con `cut -c1-N`). Si cambia una regla escrita, cambia ese documento en el mismo commit con el motivo y «(0.96.0)». No edites `docs/CHANGELOG.md`, `CLAUDE.md` de la raíz,
  `hub/CLAUDE.md` ni `hub/resources/assistant/knowledge.md`: los edita quien une las ramas con lo que dejes en tus notas.
3. Nada de dependencias nuevas. Nunca edites una migración ya aplicada: crea otra en `hub/database/migrations/2027_11_27_96XXXX_….php` con el prefijo de tu parte (la tabla de «Quién construye qué» del diseño). Toda
   consulta filtrada por `workspace_id`; un endpoint nuevo lleva su prueba en `tests/Tenancy`. Datos personales nunca en claro en registros (`Pii::mask`). Toda acción auditada lleva
   su texto en `lang/es/audit.php` y su tipo en `AuditActions`. La IA no inventa cifras. Ningún secreto en el repositorio. Una tabla con textos de personas entra en la exportación, en el
   borrado y en la unión de contactos (mira cómo lo hacen `ai_team_questions` y `ai_agent_turns`; la lista está en `app/Domain/Contacts/Support/ContactTables.php`, `MoveContactData`, `DeleteContactData`, `RetentionPurgeCommand` y la exportación).
4. **Nada que le cueste dinero a un negocio, le mande mensajes a sus clientes por primera vez o mande algo a Meta se prende solo** al actualizar, salvo lo que el diseño dice que viene prendido.
5. Textos: español neutro, cortos, en segunda persona, sin palabras técnicas ni «solo / simplemente». Todo pasa por i18n: `t()` con `resources/js/locales/es-CO/*.json` (y `es-MX`, `es-VE` solo si
   cambia) y `__()` en PHP. Cada clave usada tiene que existir (`resources/js/locales/locales.test.ts`) y un grupo de textos no puede llamarse igual que una clave que ya es un texto. Si una ruta usa un archivo de textos nuevo:
   `UPDATE_ROUTE_TEXTS=1 npx vitest run resources/js/app/routeTexts.test.ts`. Un error dice qué pasó, qué falta y dónde se arregla.
6. Diseño v5 (`docs/diseno/rediseno-v5.md`): tamaños `igr:text-title|section|heading|body|support|caption|figure|hero` (nada de `text-[13px]`); una tarjeta por tema, sin cajas dentro de cajas;
   un botón principal por bloque; el color dice algo (ámbar = atención, rojo = falló, verde = bien). Usa los componentes que ya existen (`components/ui`, `components/layout`): `Dialog*`, `Sheet*`,
   `Callout`, `Field`, `ChoiceCard`, `SegmentedControl`, `HelpTip`, `EmptyState`, `Fold` (nunca `<details>`), `ConfirmDialog`. Todo se puede con teclado y con el dedo (40 px en el celular), con nombre para el
   lector de pantalla y contraste AA.
7. Reglas que revisan las pruebas del panel: una hora escrita para una persona sale de `dateTimeFormat` de `@/lib/intlCache`; nunca `consulta.isError` en `features/**`: usa `blockedByError(q)` de `@/lib/staleQuery` (y
   `StaleLine` en páginas y pestañas); `cn` sale de `@/lib/cn`. **Antes de entregar corre las pruebas que revisan reglas** (son rápidas): `vitest.sh <copia> resources/js/lib/designTokens.test.ts resources/js/lib/typeScale.test.ts resources/js/lib/tailwindClasses.test.ts resources/js/lib/intlCache.test.ts resources/js/lib/staleQuery.test.ts resources/js/components/ui/names.test.ts resources/js/components/ui/touch.test.tsx resources/js/components/ui/fold.test.tsx resources/js/components/layout/structure.test.tsx resources/js/components/layout/unsaved.test.tsx resources/js/locales/locales.test.ts resources/js/features/assistant/assistant.test.tsx`. La suite completa del panel la corre GitHub al unir.
8. Rendimiento: sin consultas por fila; lo pesado, en la cola; las respuestas de la IA en vivo van en `ai:live`.
9. No lances otros agentes, no uses conectores ni MCP, no llames a servicios externos (todo con `Http::fake` o el de mentira del contrato), no detengas programas que no iniciaste tú. Comentarios del código y commits en español (Conventional Commits); nunca nombres
   de modelos de IA. `FakeAiGateway::install()` sirve para probar la IA (`reply`, `replyJson`, `callTool`, `failWith('budget')`); `FakePushNotifier::install()` para los avisos.
10. Los archivos que tocan varias partes (`InboundMail`, `Channel`, `InboundHandler`, `ChatPayments`, `ConfirmChatPayment`, `Composer.tsx`, `ModuleServiceProvider` de cada módulo): agrega
    lo tuyo en un bloque aparte, sin reordenar ni reescribir lo que no es tuyo, y pon lo grande en un archivo propio. Tus textos van en tu archivo de textos (la tabla de «Quién construye qué» del diseño). Así se pueden unir las ramas.
11. Si encuentras una falla fuera de tu punto, no la arregles: anótala.
12. Si algo del diseño choca con el código o no se puede como está escrito, elige la opción que mejor le sirva al cliente final, hazla y explícala en tus notas y en el documento de diseño. No te quedes esperando.

## Entrega
Todo en commits locales de tu rama, con Pint, `tsc` (una vez, al final), Larastan de lo que tocaste (`stan.sh`, tiene su propia fila) y las pruebas de tu área en verde, mirado en computador, oscuro y celular. En `$S/a96/notas-<copia>.md`: (a) «Para el
historial»: lo que cambió, en palabras del dueño de un negocio; (b) «Para hub/CLAUDE.md»: reglas técnicas nuevas (clases, topes, pruebas) en pocas líneas; (c) «Para el asistente de la app»: qué debe saber responder
(`knowledge.md`); (d) lo que quedó pendiente y por qué. Tu respuesta final: máximo 25 líneas con lo hecho, las decisiones que tomaste, lo pendiente y qué pruebas corriste (con sus totales).
