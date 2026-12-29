#!/usr/bin/env bash
# Prueba de punta a punta de la restauración (infra/backup/growth-restore, docs/despliegue.md §6.2) con servidores de verdad:
# Ubuntu limpios con systemd dentro de contenedores desechables, y un destino de copias cifrado con rclone.
#   1. un servidor con una tienda de demostración hace su copia; después se borran datos y salen mensajes;
#   2. «restaurar» sin cortes hasta la pausa: vuelven los datos y los archivos, y lo enviado se conserva;
#   3. «volver» deja todo como estaba;
#   4. una restauración que falla en la pausa: vuelve sola;
#   5. un reinicio a la mitad: no se enciende con datos a medias, y «volver» lo arregla;
#   6. un servidor nuevo, sin nada: con el mismo destino queda con los datos y las llaves de antes.
#
#   e2e-restore.sh --assets DIR --version X.Y.Z [--ubuntu 26.04] [--keep] [--reuse]
#
# DIR tiene growth-X.Y.Z.zip, .sha256, release-X.Y.Z.json (una versión publicada o armada con infra/release/build.sh).
# shellcheck disable=SC2015,SC2016  # «A && B || fail» son las aserciones; lo que va entre comillas simples lo lee el servidor
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
RUN="$HERE/run.sh"
REPO=$(cd "$HERE/../../.." && pwd)
ONE=growth-it-copias TWO=growth-it-reemplazo DOMAIN=growth.localhost
ASSETS="" VERSION="" OS=24.04 KEEP=0 REUSE=0
while [ $# -gt 0 ]; do
    case "$1" in
        --assets) ASSETS=$(cd "$2" && pwd); shift 2 ;;
        --version) VERSION=$2; shift 2 ;;
        --ubuntu) OS=$2; shift 2 ;;
        --keep) KEEP=1; shift ;;
        --reuse) REUSE=1; shift ;;
        *) echo "Opción desconocida: $1" >&2; exit 2 ;;
    esac
done
[ -n "$ASSETS" ] && [ -n "$VERSION" ] || { echo "Faltan --assets o --version" >&2; exit 2; }
OUT="$ASSETS/restaurar"
mkdir -p "$OUT"
cp "$REPO/infra/install.sh" "$ASSETS/"

step() { printf '\n\033[1m== %s · %s\033[0m\n' "$(date +%T)" "$*"; }
ok() { printf '\033[32m✓\033[0m %s\n' "$*"; }
fail() { printf '\033[31m✗ %s\033[0m\n' "$*"; exit 1; }
on() { local box=$1; shift; "$RUN" exec --name "$box" -- bash -c "$*"; }
sql() { on "$1" "mariadb -N -e \"$2\" igr"; }
workers() { on "$1" "pgrep -u growth -fc 'artisan (horizon|queue|schedule|ingest)' || true"; }
up() { on "$1" "curl -sk -o /dev/null -w '%{http_code}' --max-time 10 --resolve $DOMAIN:443:127.0.0.1 https://$DOMAIN/up || true"; }
cleanup() { [ "$KEEP" = 1 ] || { "$RUN" down --name "$ONE"; "$RUN" down --name "$TWO"; } >/dev/null 2>&1 || true; }
trap cleanup EXIT

server() { # server NOMBRE: la app instalada, sin datos
    echo "$VERSION" >"$ASSETS/LATEST"
    "$RUN" down --name "$1" >/dev/null 2>&1 || true
    GROWTH_IT_UBUNTU=$OS "$RUN" up --name "$1" --assets "$ASSETS"
    "$RUN" install --name "$1" -- --domain "$DOMAIN" --email ops@ejemplo.test --version "$VERSION" --releases-api http://127.0.0.1:9999 >"$OUT/$1.log" 2>&1 || { tail -30 "$OUT/$1.log"; fail "no se instaló $1"; }
}
destination() { # destination NOMBRE: el mismo destino cifrado, como lo deja el panel
    on "$1" "printf '[growth-copias]\ntype = crypt\nremote = /assets/copias\npassword = %s\n' \"\$(cat /assets/frase)\" >/etc/growth/backup-rclone.conf; chmod 600 /etc/growth/backup-rclone.conf; sed -i '/^GROWTH_BACKUP_REMOTE=/d; /^GROWTH_RCLONE_CONFIG=/d' /etc/growth/backup.conf; printf 'GROWTH_BACKUP_REMOTE=growth-copias:\nGROWTH_RCLONE_CONFIG=/etc/growth/backup-rclone.conf\n' >>/etc/growth/backup.conf"
}
healthy() { # healthy NOMBRE: todo encendido, como siempre
    [ "$(up "$1")" = 200 ] || fail "no abre"
    for _ in $(seq 1 20); do [ "$(workers "$1")" -gt 5 ] && break; sleep 3; done
    [ "$(workers "$1")" -gt 5 ] || fail "no está trabajando"
    on "$1" 'systemctl is-enabled growth.target growth-monitor.timer growth-update.path growth-backup.path >/dev/null' || fail "algo no quedó para el próximo reinicio"
    on "$1" 'curl -s http://127.0.0.1:8080/health/ready' | grep -q '"status":"ok"' || fail "la app no está sana"
}

if [ "$REUSE" = 0 ]; then
    step "Un servidor con $VERSION (Ubuntu $OS) y una tienda de demostración"
    rm -rf "$ASSETS/copias"
    server "$ONE"
    on "$ONE" "cd /opt/growth/current/hub && runuser -u growth -- env HOME=/tmp APP_ENV=local APP_CONFIG_CACHE=/tmp/sin-cache.php growth-php artisan igr:seed-demo --customers=300 --orders=1200 --months=12 --browsing-months=2 --process --validacion" >>"$OUT/$ONE.log" 2>&1 || { tail -20 "$OUT/$ONE.log"; fail "no se creó la tienda"; }
    on "$ONE" "openssl rand -hex 16 | rclone obscure - >/assets/frase; chmod 600 /assets/frase"
fi
# Con --reuse, el servidor pudo quedar a medias de una prueba anterior: se le pone el programa de este repositorio.
on "$ONE" 'if [ -d /var/lib/growth-restore/antes ]; then growth-restore volver --si >/dev/null 2>&1 || true; fi; install -m 0755 /src/infra/backup/growth-restore /src/infra/backup/growth-backup-lib.sh /usr/local/lib/growth/backup/' </dev/null
destination "$ONE"
on "$ONE" 'mkdir -p /opt/growth/shared/storage/app/prueba; echo adjunto >"/opt/growth/shared/storage/app/prueba/con espacio y ñ.txt"; chown -R growth:growth /opt/growth/shared/storage/app/prueba'

step "Su copia"
on "$ONE" 'systemctl start growth-backup-mariadb.service && systemctl start growth-backup-clickhouse.service' || { on "$ONE" 'journalctl -u "growth-backup-*" -n 40 --no-pager -o cat'; fail "no hizo la copia"; }
contacts=$(sql "$ONE" "SELECT COUNT(*) FROM contacts") orders=$(sql "$ONE" "SELECT COUNT(*) FROM orders") messages=$(sql "$ONE" "SELECT COUNT(*) FROM messages")
events=$(on "$ONE" '. <(grep -E "^CLICKHOUSE_(USERNAME|PASSWORD)=" /opt/growth/shared/.env); clickhouse-client --user "$CLICKHOUSE_USERNAME" --password "$CLICKHOUSE_PASSWORD" -q "SELECT count() FROM igr.events"')
[ "$contacts" -gt 100 ] && [ "$orders" -gt 500 ] && [ "$events" -gt 1000 ] || fail "la tienda de demostración está vacía"
on "$ONE" 'jq -e ".copies | length > 0 and .[0].keys and .[0].events != null" /opt/growth/shared/state/backup-copies.json >/dev/null' || { on "$ONE" 'cat /opt/growth/shared/state/backup-copies.json'; fail "el panel no vería la copia"; }
ok "$contacts contactos, $orders pedidos, $messages mensajes y $events registros de actividad"

step "Lo que pasa después de la copia: se borran datos, sale un mensaje y escribe un cliente"
sent=despues-de-la-copia-$(date +%s)
sleep 2
sql "$ONE" "SET FOREIGN_KEY_CHECKS=0; DELETE FROM orders; UPDATE workspaces SET name = 'Cambiado'; INSERT INTO messages (id, workspace_id, contact_id, conversation_id, channel, direction, kind, source_type, status, provider_message_id, sent_at, created_at, updated_at) SELECT CONCAT('01ZZZZZZZZZZZZZZZZZZZZZZ', LPAD(FLOOR(RAND() * 99), 2, '0')), workspace_id, contact_id, id, 'whatsapp', 'out', 'text', 'inbox', 'sent', '$sent', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM conversations WHERE contact_id IS NOT NULL ORDER BY id LIMIT 1" || fail "no se pudo preparar la prueba"
on "$ONE" 'rm "/opt/growth/shared/storage/app/prueba/con espacio y ñ.txt"; echo nuevo >/opt/growth/shared/storage/app/prueba/nuevo.txt'
# La copia de los archivos del día siguiente: lo borrado pasa a la carpeta de borrados y se trae de ahí.
on "$ONE" 'rclone --config /etc/growth/backup-rclone.conf sync /opt/growth/shared/storage/app growth-copias:files/current --backup-dir growth-copias:files/deleted/29990101T000000Z'

step "La lista"
on "$ONE" 'growth-restore lista' | tee "$OUT/lista.log"
stamp=$(grep -oE '[0-9]{8}T[0-9]{6}Z' "$OUT/lista.log" | head -1)
[ -n "$stamp" ] || fail "no muestra la copia"
on "$ONE" 'growth-restore restaurar 20200101T000000Z --si' >"$OUT/noexiste.log" 2>&1 && fail "aceptó una copia que no existe"
on "$ONE" "growth-restore restaurar $stamp </dev/null" >"$OUT/sinconfirmar.log" 2>&1 && fail "siguió sin que nadie escribiera RESTAURAR"
ok "Dice cuáles hay y no sigue sin confirmar"

step "Restaurar"
before=$(date +%s)
rm -f "$OUT/fin" "$OUT/cortes.log"
(while [ ! -f "$OUT/fin" ]; do echo "$(date +%s) $(up "$ONE")" >>"$OUT/cortes.log"; sleep 1; done) &
on "$ONE" "growth-restore restaurar $stamp --si" </dev/null 2>&1 | tee "$OUT/restaurar.log" || { touch "$OUT/fin"; fail "no restauró"; }
touch "$OUT/fin"
grep -q 'Listo: la plataforma volvió' "$OUT/restaurar.log" || fail "no terminó"
healthy "$ONE"
[ "$(sql "$ONE" "SELECT COUNT(*) FROM orders")" = "$orders" ] || fail "no volvieron los pedidos"
[ "$(sql "$ONE" "SELECT COUNT(*) FROM contacts")" = "$contacts" ] || fail "no volvieron los contactos"
[ "$(sql "$ONE" "SELECT COUNT(*) FROM workspaces WHERE name = 'Cambiado'")" = 0 ] || fail "no volvió el nombre del negocio"
[ "$(sql "$ONE" "SELECT COUNT(*) FROM messages WHERE provider_message_id = '$sent'")" = 1 ] || fail "se olvidó de lo que ya se había enviado"
[ "$(on "$ONE" 'cat "/opt/growth/shared/storage/app/prueba/con espacio y ñ.txt"')" = adjunto ] || fail "no volvió el archivo borrado"
[ "$(on "$ONE" 'cat /opt/growth/shared/storage/app/prueba/nuevo.txt')" = nuevo ] || fail "se borró un archivo nuevo"
on "$ONE" 'jq -e ".state == \"restored\"" /opt/growth/shared/state/backup-restore.json >/dev/null' || fail "el panel no lo sabe"
ok "En $(($(date +%s) - before)) s; sin atender: $(grep -vc ' 200$' "$OUT/cortes.log" || true) de $(wc -l <"$OUT/cortes.log") visitas de prueba"
on "$ONE" 'growth-restore estado'

step "Deshacerla"
on "$ONE" 'growth-restore volver --si' </dev/null 2>&1 | tee "$OUT/volver.log" | tail -4
healthy "$ONE"
[ "$(sql "$ONE" "SELECT COUNT(*) FROM orders")" = 0 ] || fail "no volvió lo de antes"
[ "$(sql "$ONE" "SELECT COUNT(*) FROM workspaces WHERE name = 'Cambiado'")" -gt 0 ] || fail "no volvió lo de antes"
on "$ONE" '[ ! -d /var/lib/growth-restore/antes ]' || fail "quedó sin cerrar"
ok "Como antes de restaurar"

step "Una que falla en la pausa: vuelve sola"
on "$ONE" "mv /usr/bin/frankenphp /usr/bin/frankenphp.x; printf '#!/bin/sh\nexit 1\n' >/usr/bin/frankenphp; chmod 755 /usr/bin/frankenphp; (while ! grep -q 'Algo falló' /var/lib/growth-restore/registro.log 2>/dev/null; do sleep 1; done; mv /usr/bin/frankenphp.x /usr/bin/frankenphp) >/dev/null 2>&1 &
    cp /usr/local/lib/growth/backup/growth-restore /root/sin-cambios; sed -i 's/GROWTH_READY_TRIES:-90/GROWTH_READY_TRIES:-15/' /usr/local/lib/growth/backup/growth-restore; rm -f /var/lib/growth-restore/registro.log; growth-restore restaurar $stamp --si; code=\$?; cp /root/sin-cambios /usr/local/lib/growth/backup/growth-restore; exit \$code" </dev/null >"$OUT/falla.log" 2>&1 && fail "dijo que salió bien"
grep -q 'está atendiendo otra vez' "$OUT/falla.log" || { tail -20 "$OUT/falla.log"; fail "no dijo que volvió"; }
healthy "$ONE"
[ "$(sql "$ONE" "SELECT COUNT(*) FROM orders")" = 0 ] || fail "quedó con los datos de la copia"
ok "Volvió con todo encendido"

step "El servidor se reinicia a la mitad"
on "$ONE" "(while ! grep -q '4 de 5' /var/lib/growth-restore/registro.log 2>/dev/null || [ ! -d /var/lib/growth-restore/antes/mysql ]; do sleep 0.2; done; systemctl kill -s KILL growth-restore-paso.service) >/dev/null 2>&1 & rm -f /var/lib/growth-restore/registro.log; growth-restore restaurar $stamp --si" </dev/null >"$OUT/corte.log" 2>&1 && fail "dijo que salió bien"
docker restart "$ONE" >/dev/null
sleep 15
[ "$(workers "$ONE")" = 0 ] || fail "se encendió sola con datos a medias"
on "$ONE" 'systemctl is-active --quiet growth-backup-mariadb.timer' && fail "una copia guardaría los datos a medias"
on "$ONE" 'growth-restore estado' >"$OUT/estado.log" 2>&1 && fail "estado dice que está bien"
grep -q 'quedó a medias' "$OUT/estado.log" || { cat "$OUT/estado.log"; fail "estado no dice que quedó a medias"; }
on "$ONE" 'growth-restore volver --si' </dev/null >"$OUT/volver2.log" 2>&1 || { tail -20 "$OUT/volver2.log"; fail "no pudo volver después del reinicio"; }
healthy "$ONE"
[ "$(sql "$ONE" "SELECT COUNT(*) FROM orders")" = 0 ] || fail "no quedó lo de antes"
on "$ONE" 'systemctl is-active --quiet growth-backup-mariadb.timer && systemctl is-active --quiet growth-update.path && [ ! -e /var/lib/growth-restore/llaves ] && [ ! -e /var/lib/growth-restore/mysql ]' || fail "no volvieron los horarios, o quedaron restos de la copia"
ok "«volver» lo dejó como estaba"

step "Restaurar y cerrar"
on "$ONE" "growth-restore restaurar $stamp --si && growth-restore terminar --si" </dev/null >"$OUT/cerrar.log" 2>&1 || { tail -20 "$OUT/cerrar.log"; fail "no cerró"; }
healthy "$ONE"
on "$ONE" '[ ! -d /var/lib/growth-restore/antes ] && ! ls /var/lib/growth-restore/mysql >/dev/null 2>&1' || fail "no liberó el espacio"
# La copia que sigue funciona igual, y se puede leer.
on "$ONE" 'systemctl start growth-backup-mariadb.service && systemctl start growth-backup-clickhouse.service && systemctl start growth-backup-verify.service' || { on "$ONE" 'journalctl -u "growth-backup-*" -n 40 --no-pager -o cat'; fail "la copia que sigue falló"; }
key=$(on "$ONE" "grep ^APP_KEY= /opt/growth/shared/.env | sha256sum")
ok "Cerrada, y las copias siguen"

step "El servidor se perdió: uno nuevo, con el mismo destino"
"$RUN" down --name "$ONE" >/dev/null 2>&1 || true
server "$TWO"
[ "$(on "$TWO" "grep ^APP_KEY= /opt/growth/shared/.env | sha256sum")" != "$key" ] || fail "la prueba no sirve: las mismas llaves"
on "$TWO" 'growth-restore lista' >"$OUT/sindestino.log" 2>&1 && fail "sin destino, dijo que hay copias"
grep -q 'Copias de seguridad' "$OUT/sindestino.log" || fail "no dijo dónde se pone el destino"
destination "$TWO"
on "$TWO" "growth-restore restaurar $stamp --si" </dev/null 2>&1 | tee "$OUT/nuevo.log" | tail -30
grep -q 'Listo: la plataforma volvió' "$OUT/nuevo.log" || fail "no terminó"
healthy "$TWO"
[ "$(on "$TWO" "grep ^APP_KEY= /opt/growth/shared/.env | sha256sum")" = "$key" ] || fail "no trajo las llaves"
[ "$(sql "$TWO" "SELECT COUNT(*) FROM orders")" = "$orders" ] || fail "faltan pedidos"
[ "$(on "$TWO" 'cat "/opt/growth/shared/storage/app/prueba/con espacio y ñ.txt"')" = adjunto ] || fail "faltan archivos"
on "$TWO" 'cd /opt/growth/current/hub && runuser -u growth -- env HOME=/tmp growth-php artisan tinker --execute="echo App\\Domain\\Contacts\\Models\\Contact::withoutGlobalScopes()->whereNotNull(\"email\")->first()->email;"' | grep -q '@' || fail "los datos no se pueden leer"
ok "Con los datos y las llaves de antes"

step "Todo bien"
