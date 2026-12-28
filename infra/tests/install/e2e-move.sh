#!/usr/bin/env bash
# Prueba de punta a punta de la mudanza (infra/bin/growth-move, docs/despliegue.md §10.2) con dos servidores de verdad:
# Ubuntu limpios con systemd dentro de contenedores desechables.
#   1. el «viejo» queda instalado, atendiendo y con una tienda de demostración;
#   2. «preparar» en el nuevo, sin que el viejo se detenga;
#   3. un cambio que falla a propósito: el viejo vuelve a atender solo;
#   4. un nuevo que desaparece a mitad de camino: el viejo se enciende por su cuenta (rescate);
#   5. el cambio: mismos datos, mismas claves, los servicios en uno solo y el viejo pasándole las visitas al nuevo;
#   6. «volver» y otro cambio; «terminar» cierra el acceso.
#
#   e2e-move.sh --assets DIR --version X.Y.Z [--viejo 26.04] [--nuevo 26.04] [--keep] [--reuse]
#
# DIR tiene growth-X.Y.Z.zip, .sha256, release-X.Y.Z.json (una versión publicada o armada con infra/release/build.sh).
# shellcheck disable=SC2015,SC2016  # «A && B || fail» son las aserciones; lo que va entre comillas simples lo lee el otro servidor
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
RUN="$HERE/run.sh"
REPO=$(cd "$HERE/../../.." && pwd)
OLD=growth-it-viejo NEW=growth-it-nuevo DOMAIN=growth.localhost
ASSETS="" VERSION="" OLD_OS=24.04 NEW_OS=24.04 KEEP=0 REUSE=0
while [ $# -gt 0 ]; do
    case "$1" in
        --assets) ASSETS=$(cd "$2" && pwd); shift 2 ;;
        --version) VERSION=$2; shift 2 ;;
        --viejo) OLD_OS=$2; shift 2 ;;
        --nuevo) NEW_OS=$2; shift 2 ;;
        --keep) KEEP=1; shift ;;
        --reuse) REUSE=1; shift ;;
        *) echo "Opción desconocida: $1" >&2; exit 2 ;;
    esac
done
[ -n "$ASSETS" ] && [ -n "$VERSION" ] || { echo "Faltan --assets o --version" >&2; exit 2; }
OUT="$ASSETS/mudanza"
mkdir -p "$OUT"
cp "$REPO/infra/install.sh" "$REPO/infra/bin/growth-move" "$ASSETS/"

step() { printf '\n\033[1m== %s\033[0m\n' "$*"; }
ok() { printf '\033[32m✓\033[0m %s\n' "$*"; }
fail() { printf '\033[31m✗ %s\033[0m\n' "$*"; exit 1; }
on() { local box=$1; shift; "$RUN" exec --name "$box" -- bash -c "$*"; }
# El programa, con lo propio de la prueba: el instalador de este repositorio y el certificado local de growth.localhost.
move() { local box=$1; shift; on "$box" "export GROWTH_MOVE_INSTALLER_URL=file:///assets/install.sh GROWTH_MOVE_CURL_ARGS=-k GROWTH_MOVE_IP=$(ip_of "$box"); $*"; }
ip_of() { docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$1"; }
sql() { on "$1" "mariadb -N -e \"$2\" igr"; }
workers() { on "$1" "pgrep -u growth -fc 'artisan (horizon|queue|schedule|ingest)' || true"; }
up() { on "$1" "curl -sk -o /dev/null -w '%{http_code}' --max-time 10 --resolve $DOMAIN:443:$2 https://$DOMAIN/up || true"; }
cleanup() { [ "$KEEP" = 1 ] || { "$RUN" down --name "$OLD"; "$RUN" down --name "$NEW"; } >/dev/null 2>&1 || true; }
trap cleanup EXIT

if [ "$REUSE" = 0 ]; then
    step "El servidor que atiende: $VERSION con una tienda de demostración"
    echo "$VERSION" >"$ASSETS/LATEST"
    "$RUN" down --name "$OLD" >/dev/null 2>&1 || true
    GROWTH_IT_UBUNTU=$OLD_OS "$RUN" up --name "$OLD" --assets "$ASSETS"
    "$RUN" install --name "$OLD" -- --domain "$DOMAIN" --email ops@ejemplo.test --version "$VERSION" --releases-api http://127.0.0.1:9999 >"$OUT/viejo.log" 2>&1
    on "$OLD" "cd /opt/growth/current/hub && runuser -u growth -- env HOME=/tmp APP_ENV=local APP_CONFIG_CACHE=/tmp/sin-cache.php growth-php artisan igr:seed-demo --customers=300 --orders=1200 --months=12 --browsing-months=2 --process --validacion" >>"$OUT/viejo.log" 2>&1
fi
# Con --reuse, el viejo pudo quedar apagado por una prueba anterior.
on "$OLD" '[ ! -f /var/lib/growth-move/parado ] || bash /assets/growth-move _volver mano'
on "$OLD" 'systemctl enable --now ssh >/dev/null 2>&1; mkdir -p /opt/growth/shared/storage/app/prueba; echo adjunto >"/opt/growth/shared/storage/app/prueba/con espacio y ñ.txt"; chown -R growth:growth /opt/growth/shared/storage/app/prueba'
"$RUN" down --name "$NEW" >/dev/null 2>&1 || true
GROWTH_IT_UBUNTU=$NEW_OS "$RUN" up --name "$NEW" --assets "$ASSETS"
OLD_IP=$(ip_of "$OLD") NEW_IP=$(ip_of "$NEW")
# En la vida real la autoridad del certificado es pública; la de growth.localhost es de cada Caddy.
on "$OLD" "cp /var/lib/caddy/.local/share/caddy/pki/authorities/local/root.crt /usr/local/share/ca-certificates/caddy-local.crt && update-ca-certificates >/dev/null 2>&1; systemctl restart caddy"
APP_KEY=$(on "$OLD" "grep ^APP_KEY= /opt/growth/shared/.env | sha256sum")

step "Preparar el nuevo (Ubuntu $NEW_OS)"
on "$NEW" 'cp /assets/growth-move /root/growth-move; bash /root/growth-move preparar </dev/null' >"$OUT/privada.log" 2>&1 && fail "aceptó una IP privada sin preguntar"
grep -q 'IP privada' "$OUT/privada.log" || fail "no explicó lo de la IP privada"
move "$NEW" 'bash /root/growth-move preparar </dev/null >/root/primera.log 2>&1; true'
command=$(on "$NEW" "grep -o \"permitir .*\" /root/primera.log") || { on "$NEW" 'cat /root/primera.log'; fail "no mostró el comando para el servidor viejo"; }
[[ $command == *"$NEW_IP" ]] || fail "la IP del comando no es la del nuevo: $command"
token=$(move "$OLD" "cp /assets/growth-move /root/growth-move; bash /root/growth-move $command" | tee "$OUT/permitir.log" | grep -E '^[A-Za-z0-9+/=]{80,}$') || { cat "$OUT/permitir.log"; fail "no mostró la línea para el nuevo"; }
move "$NEW" "bash /root/growth-move preparar ${token:0:90}" </dev/null >"$OUT/linea-mala.log" 2>&1 && fail "aceptó una línea incompleta"
before=$(date +%s)
(while [ ! -f "$OUT/fin" ]; do [ "$(up "$OLD" 127.0.0.1)" = 200 ] || date >>"$OUT/cortes.log"; sleep 1; done) &
rm -f "$OUT/fin" "$OUT/cortes.log"
move "$NEW" "bash /root/growth-move preparar $token" </dev/null 2>&1 | tee "$OUT/preparar.log" | tail -25
touch "$OUT/fin"
grep -q 'Todo listo' "$OUT/preparar.log" || fail "no terminó de preparar"
[ ! -s "$OUT/cortes.log" ] || fail "el servidor viejo dejó de atender mientras se preparaba el nuevo: $(wc -l <"$OUT/cortes.log") veces"
[ "$(workers "$NEW")" = 0 ] || fail "el nuevo quedó trabajando"
[ "$(workers "$OLD")" -gt 5 ] || fail "el viejo no está trabajando"
ok "Preparado en $((($(date +%s) - before) / 60)) min, sin cortes en el viejo"

step "Mirar un paso largo mientras systemd se reinicia a sí mismo: no se da por terminado"
on "$NEW" 'systemd-run --quiet --unit=growth-move-paso sleep 12; (sleep 3; systemctl daemon-reexec; sleep 1; systemctl daemon-reexec) & s=$SECONDS; growth-move estado >/dev/null 2>&1; [ $((SECONDS - s)) -ge 11 ]' || fail "dejó de mirar antes de tiempo"
ok "Sigue hasta el final"

step "Un firewall no deja llegar al nuevo: se dice antes de la pausa"
on "$OLD" "nft 'add table inet tapa; add chain inet tapa o { type filter hook output priority 0; }; add rule inet tapa o ip daddr $NEW_IP tcp dport 443 drop'"
move "$NEW" 'growth-move cambiar --si' </dev/null >"$OUT/puertos.log" 2>&1 && fail "cambió sin que lleguen las visitas"
on "$OLD" 'nft delete table inet tapa'
grep -q 'por el puerto 443' "$OUT/puertos.log" || { tail -20 "$OUT/puertos.log"; fail "no dijo qué puerto falta"; }
grep -q 'Empieza la pausa' "$OUT/puertos.log" && fail "hizo la pausa antes de comprobar"
[ "$(up "$OLD" 127.0.0.1)" = 200 ] || fail "el viejo no atiende"
ok "Lo dijo, sin pausa"

step "Un cambio que falla: el viejo vuelve a atender solo"
on "$NEW" "mv /usr/bin/frankenphp /usr/bin/frankenphp.x; printf '#!/bin/sh\nexit 1\n' >/usr/bin/frankenphp; chmod 755 /usr/bin/frankenphp"
move "$NEW" "sed -i 's/seq 1 90/seq 1 5/' /usr/local/sbin/growth-move; growth-move cambiar --si" </dev/null >"$OUT/falla.log" 2>&1 && fail "dijo que salió bien"
on "$NEW" "mv /usr/bin/frankenphp.x /usr/bin/frankenphp; cp /assets/growth-move /usr/local/sbin/growth-move"
grep -q 'está atendiendo otra vez' "$OUT/falla.log" || { tail -20 "$OUT/falla.log"; fail "no dijo que el viejo volvió"; }
[ "$(up "$OLD" 127.0.0.1)" = 200 ] && [ "$(workers "$OLD")" -gt 5 ] && [ "$(workers "$NEW")" = 0 ] || fail "el viejo no volvió, o quedaron los dos"
on "$OLD" 'systemctl is-enabled growth.target growth-monitor.timer growth-update.path >/dev/null' || fail "quedó algo apagado en el viejo"
ok "Volvió con todo encendido"

step "El nuevo desaparece a mitad de camino: el viejo se enciende por su cuenta"
on "$OLD" 'growth-move _parar 1 >/dev/null 2>&1'
[ "$(up "$OLD" 127.0.0.1)" = 503 ] || fail "durante la pausa no se ve el aviso"
[ "$(workers "$OLD")" = 0 ] || fail "el viejo siguió trabajando durante la pausa"
# La web abre unos segundos antes de que Horizon levante a todos sus procesos.
for _ in $(seq 1 60); do sleep 3; { [ "$(up "$OLD" 127.0.0.1)" = 200 ] && [ "$(workers "$OLD")" -gt 5 ]; } && break; done
[ "$(up "$OLD" 127.0.0.1)" = 200 ] && [ "$(workers "$OLD")" -gt 5 ] || fail "el rescate no lo encendió"
ok "Rescatado"

check_moved() {
    [ "$(workers "$OLD")" = 0 ] || fail "el viejo sigue trabajando"
    [ "$(workers "$NEW")" -gt 5 ] || fail "el nuevo no está trabajando"
    [ "$(on "$NEW" "grep ^APP_KEY= /opt/growth/shared/.env | sha256sum")" = "$APP_KEY" ] || fail "cambiaron las llaves"
    [ "$(up "$NEW" 127.0.0.1)" = 200 ] || fail "el nuevo no abre"
    [ "$(up "$NEW" "$OLD_IP")" = 200 ] || fail "el viejo no le pasa las visitas al nuevo"
    on "$NEW" 'systemctl is-enabled growth.target growth-monitor.timer growth-update.path caddy >/dev/null' || fail "algo no quedó para el próximo reinicio"
    on "$OLD" 'systemctl is-enabled growth.target growth-monitor.timer growth-backup-mariadb.timer 2>/dev/null | grep -qx enabled' && fail "el viejo se encendería solo al reiniciarse"
    on "$NEW" 'nft list table inet growth_move >/dev/null 2>&1' && fail "el nuevo quedó sin salida a internet"
    [ "$(on "$NEW" 'cat "/opt/growth/shared/storage/app/prueba/con espacio y ñ.txt"')" = adjunto ] || fail "faltan archivos"
    return 0
}

step "El cambio"
sql "$OLD" "CREATE TABLE IF NOT EXISTS prueba_mudanza (id INT PRIMARY KEY, nota VARCHAR(80) CHARACTER SET utf8mb4); REPLACE INTO prueba_mudanza VALUES (1, 'lo último antes de la pausa: ñ 😀')"
on "$OLD" 'set -a; . <(grep ^REDIS_PASSWORD= /opt/growth/shared/.env); export REDISCLI_AUTH=$REDIS_PASSWORD; redis-cli set prueba-mudanza "un trabajo en cola" >/dev/null; redis-cli -p 6381 set prueba-mudanza "una sesion" >/dev/null'
contacts=$(sql "$OLD" "SELECT COUNT(*) FROM contacts")
move "$NEW" "growth-move cambiar --si" </dev/null 2>&1 | tee "$OUT/cambiar.log" | tail -40
grep -q 'Listo: la app está en este servidor' "$OUT/cambiar.log" || fail "no terminó el cambio"
check_moved
[ "$(sql "$NEW" "SELECT nota FROM prueba_mudanza")" = "lo último antes de la pausa: ñ 😀" ] || fail "falta lo último"
[ "$(sql "$NEW" "SELECT COUNT(*) FROM contacts")" = "$contacts" ] || fail "no están todos los contactos"
[ "$(on "$NEW" 'set -a; . <(grep ^REDIS_PASSWORD= /opt/growth/shared/.env); export REDISCLI_AUTH=$REDIS_PASSWORD; redis-cli get prueba-mudanza; redis-cli -p 6381 get prueba-mudanza')" = $'un trabajo en cola\nuna sesion' ] || fail "faltan las colas o las sesiones"
# La IP de quien visita llega bien aunque entre por el viejo (el registro guarda solo la mitad: se visita desde 127.0.0.1).
on "$OLD" "curl -s -o /dev/null --resolve $DOMAIN:443:127.0.0.1 https://$DOMAIN/prueba-ip"
on "$NEW" "sleep 1; journalctl -u caddy --no-pager -o cat | grep prueba-ip | tail -1" >"$OUT/ip.log" || true
grep -q '"client_ip":"127.0.0.0"' "$OUT/ip.log" || { cut -c1-600 "$OUT/ip.log"; fail "la IP del visitante se perdió al pasar por el viejo"; }
ok "Mismos datos, mismas llaves y las visitas pasan"

step "El DNS: mientras apunte al viejo no se puede terminar"
dns() { on "$NEW" "sed '/$DOMAIN/d' /etc/hosts >/tmp/hosts; echo '$1 $DOMAIN' >>/tmp/hosts; cat /tmp/hosts >/etc/hosts"; }
dns "$OLD_IP"
move "$NEW" 'growth-move estado' </dev/null | tee "$OUT/estado.log"
grep -q "✗ $DOMAIN" "$OUT/estado.log" || fail "no vio que el dominio sigue en el viejo"
move "$NEW" 'growth-move terminar' </dev/null >"$OUT/terminar-1.log" 2>&1 && fail "terminó con el dominio en el viejo"
dns "$NEW_IP"
move "$NEW" 'growth-move estado' </dev/null | grep "✓ $DOMAIN" || fail "no vio que el dominio ya está en el nuevo"

step "Volver, otro cambio y terminar"
move "$NEW" 'growth-move volver --si' </dev/null
[ "$(up "$OLD" 127.0.0.1)" = 200 ] && [ "$(workers "$OLD")" -gt 5 ] && [ "$(workers "$NEW")" = 0 ] || fail "no volvió"
move "$NEW" "growth-move cambiar --si" </dev/null >"$OUT/cambiar-2.log" 2>&1 || { tail -30 "$OUT/cambiar-2.log"; fail "el segundo cambio falló"; }
check_moved
move "$NEW" 'growth-move terminar' </dev/null
on "$OLD" 'grep -q growth-move /root/.ssh/authorized_keys' && fail "quedó la llave en el viejo"
on "$NEW" "grep -q '$OLD_IP/32' /etc/caddy/Caddyfile" && fail "quedó la confianza en el viejo"
[ "$(up "$NEW" 127.0.0.1)" = 200 ] || fail "el nuevo no abre después de terminar"
ok "Todo bien"
