#!/usr/bin/env bash
# Pruebas de bin/growth-system con un sistema falso (carpetas temporales y systemctl, mariadb y redis-cli que
# anotan lo que se les pide). docs/despliegue.md §7.
# shellcheck disable=SC2015,SC2016  # «A && ok || bad» son las aserciones; los falsos se escriben con $ literal
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
REPO=$(cd "$HERE/../../.." && pwd)
PASS=0 FAILS=0 T=""
ok() { PASS=$((PASS + 1)); }
bad() { FAILS=$((FAILS + 1)); printf '  ✗ [%s] %s\n' "$T" "$*"; }
has() { grep -qF -- "$2" "$1" 2>/dev/null && ok || bad "${3:-}: «$2» no está en $(basename "$1")"; }
hasnt() { grep -qF -- "$2" "$1" 2>/dev/null && bad "${3:-}: «$2» no debía estar" || ok; }
eq() { [[ $1 == "$2" ]] && ok || bad "${3:-}: esperaba «$2», obtuve «$1»"; }

world() {
    T=$1
    W=$(mktemp -d)
    mkdir -p "$W/fake" "$W/etc/systemd/system" "$W/etc/mysql/mariadb.conf.d" "$W/etc/clickhouse-server/config.d" "$W/etc/redis" \
        "$W/etc/growth" "$W/etc/clickhouse-server/users.d" "$W/opt/growth/shared/state" "$W/proc/101" "$W/proc/102" "$W/proc/103"
    for p in 101 102 103; do echo 0 >"$W/proc/$p/oom_score_adj"; done
    printf 'GROWTH_UPDATE_REPO=acme/growth\nGROWTH_HEALTH_TIMEOUT=120\n' >"$W/etc/growth/updater.conf"
    printf 'APP_KEY=base64:x\nREDIS_PASSWORD=secretoRedis0123456789\nCLICKHOUSE_PASSWORD=clave-ch\nIGR_WORKERS_PROFILE=standard\n' >"$W/opt/growth/shared/.env"
    # systemctl falso: anota todo; is-active según $W/fake/active; MainPID según $W/fake/pid-<unidad>.
    cat >"$W/fake/systemctl" <<'EOF'
#!/usr/bin/env bash
echo "systemctl $*" >>"$FAKE/calls.log"
args=("$@"); [[ ${args[0]} == --no-block ]] && args=("${args[@]:1}")
case "${args[0]}" in
    is-active) [[ ${args[1]} == --quiet ]] && u=${args[2]} || u=${args[1]}; grep -qx "$u" "$FAKE/active" 2>/dev/null; exit $? ;;
    is-enabled)
        if grep -qx "${args[1]}" "$FAKE/masked" 2>/dev/null; then echo masked
        elif grep -qx "${args[1]}" "$FAKE/enabled" 2>/dev/null; then echo enabled
        else echo disabled; fi ;;
    enable)
        for u in "${args[@]:1}"; do [[ $u == --* ]] || echo "$u" >>"$FAKE/enabled"; done
        if [[ " ${args[*]} " == *" --now "* ]]; then for u in "${args[@]:1}"; do [[ $u == --* ]] || echo "$u" >>"$FAKE/active"; done; fi ;;
    mask) echo "${args[1]}" >>"$FAKE/masked" ;;
    unmask) sed -i "\#^${args[1]}\$#d" "$FAKE/masked" ;;
    show) u=${args[-1]}; cat "$FAKE/pid-$u" 2>/dev/null || echo 0 ;;
    reload) [[ ! -e $FAKE/reload-fail ]] || exit 1 ;;
    restart)
        [[ ${args[1]} == caddy && -e $FAKE/reload-fail ]] && exit 1
        [[ ${args[1]} == growth-edge.service ]] && touch "$FAKE/nft-loaded" ;;
esac
exit 0
EOF
    printf '#!/usr/bin/env bash\necho "mariadb $*" >>"$FAKE/calls.log"\n' >"$W/fake/mariadb"
    printf '#!/usr/bin/env bash\necho "redis-cli auth=${REDISCLI_AUTH:+si} $*" >>"$FAKE/calls.log"\n' >"$W/fake/redis-cli"
    printf '#!/usr/bin/env bash\necho "runuser $*" >>"$FAKE/calls.log"\n' >"$W/fake/runuser"
    # nft falso (nunca el de verdad): -c revisa que no queden marcadores; la tabla «cargada» es $FAKE/nft-loaded.
    cat >"$W/fake/nft" <<'EOF'
#!/usr/bin/env bash
echo "nft $*" >>"$FAKE/calls.log"
case "$1" in
    -c) [[ ! -e $FAKE/nft-reject ]] && grep -q 'table inet growth_edge' "$3" && ! grep -q '__CLOUDFLARE' "$3" ;;
    -f) [[ ! -e $FAKE/nft-reject ]] && touch "$FAKE/nft-loaded" ;;
    list) [[ -e $FAKE/nft-loaded ]] ;;
    delete) rm -f "$FAKE/nft-loaded" ;;
esac
EOF
    chmod 0755 "$W/fake/"*
    printf 'mariadb\nmariadb.service\nclickhouse-server\nclickhouse-server.service\nredis-server@queue.service\nredis-server@cache.service\n' >"$W/fake/active"
    echo 101 >"$W/fake/pid-mariadb.service"
    echo 102 >"$W/fake/pid-clickhouse-server.service"
    echo 103 >"$W/fake/pid-redis-server@queue.service"
    : >"$W/fake/calls.log"
    export FAKE="$W/fake" GROWTH_ROOT="$W/opt/growth" GROWTH_ETC="$W/etc/growth" SYSTEMD_UNIT_DIR="$W/etc/systemd/system"
    export GROWTH_MARIADB_CONF_DIR="$W/etc/mysql/mariadb.conf.d" GROWTH_CH_CONF_DIR="$W/etc/clickhouse-server/config.d"
    export GROWTH_REDIS_CONF_DIR="$W/etc/redis" GROWTH_SYSTEM_STATE="$W/var/lib/growth-system" GROWTH_PROC="$W/proc"
    GROWTH_REDIS_USER=$(id -un)
    export GROWTH_REDIS_DATA_ROOT="$W/var/lib" GROWTH_REDIS_USER
    export SYSTEMCTL="$W/fake/systemctl" MARIADB="$W/fake/mariadb" REDIS_CLI="$W/fake/redis-cli" RUNUSER="$W/fake/runuser"
    mkdir -p "$W/etc/php-zts/conf.d" "$W/etc/fail2ban" "$W/etc/apt/apt.conf.d"
    export GROWTH_FAIL2BAN_DIR="$W/etc/fail2ban" GROWTH_APT_CONF_DIR="$W/etc/apt/apt.conf.d" GROWTH_SSHD_CONF_DIR="$W/etc/ssh/sshd_config.d"
    printf '#!/usr/bin/env bash\necho "sshd $*" >>"$FAKE/calls.log"\n[[ ! -e $FAKE/sshd-bad ]]\n' >"$W/fake/sshd"
    chmod 0755 "$W/fake/sshd"
    export SSHD="$W/fake/sshd" GROWTH_SSH_KEY_FILES="$W/authorized_keys"
    export GROWTH_PHP_CONF_DIR="$W/etc/php-zts/conf.d"
    export NFT="$W/fake/nft" GROWTH_SYSCTL_DIR="$W/etc/sysctl.d" GROWTH_JOURNALD_DIR="$W/etc/systemd/journald.conf.d"
    printf '#!/usr/bin/env bash\necho "sysctl $*" >>"$FAKE/calls.log"\n' >"$W/fake/sysctl"
    chmod 0755 "$W/fake/sysctl"
    export SYSCTL_BIN="$W/fake/sysctl"
    # ClickHouse «responde» salvo que exista $FAKE/ch-down.
    printf '#!/usr/bin/env bash\n[[ ! -e "$FAKE/ch-down" ]]\n' >"$W/fake/ch-ping"
    chmod 0755 "$W/fake/ch-ping"
    export GROWTH_CH_PING="$W/fake/ch-ping" GROWTH_CH_WAIT=1
    # Caddy: sin binario (las pruebas de Caddy lo activan con CADDY=$FAKE/caddy).
    export GROWTH_REDIS_KEYRING="$W/etc/apt/keyrings/redis.gpg"
    export GROWTH_CADDYFILE="$W/etc/caddy/Caddyfile" CADDY="$W/fake/sin-caddy" CURL="$W/fake/curl" GROWTH_CF_IPS_URL=https://cf.test
    export GROWTH_LOCK_FILE="$W/run/growth-update.lock"
    GROWTH_USER=$(id -un)
    GROWTH_CH_GROUP=$(id -gn)
    GROWTH_REDIS_GROUP=$GROWTH_CH_GROUP
    export PHP=${GROWTH_TEST_PHP:-php} GROWTH_USER GROWTH_CH_GROUP GROWTH_REDIS_GROUP
    # Scripts de root y carpeta del despachador de copias, dentro del mundo falso (sin backup/: no se instala nada).
    export GROWTH_LIB_DIR="$W/usr/local/lib/growth" GROWTH_BACKUP_WORK="$W/var/lib/growth-backup" GROWTH_SBIN_DIR="$W/usr/local/sbin"
    unset GROWTH_SYSTEM_FORCE
}
run() { "$REPO/infra/bin/growth-system" "$@" >"$W/out.log" 2>&1; echo $?; }

# 1. Servidor pequeño en una actualización: todo se escribe y se aplica en caliente.
world "perfil pequeño con --update"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "código de salida"
has "$GROWTH_ROOT/shared/.env" "IGR_WORKERS_PROFILE=small" ".env"
has "$GROWTH_ROOT/shared/.env" "IGR_AI_LIVE_PROCESSES=1" "un proceso de IA del chat con menos de 2 GB"
has "$GROWTH_ETC/updater.conf" 'GROWTH_INGEST_WORKERS="1"' "workers del actualizador"
has "$SYSTEMD_UNIT_DIR/growth-ingest@1.service.d/growth-profile.conf" "igr:ingest:work" "drop-in del worker único"
has "$FAKE/calls.log" "systemctl mask growth-ingest@4.service" "enmascara los workers 2 a 4"
has "$GROWTH_MARIADB_CONF_DIR/90-growth.cnf" "innodb-buffer-pool-size = 204M" "MariaDB"
has "$GROWTH_MARIADB_CONF_DIR/90-growth.cnf" "204M" "buffer pool 1/8"
has "$FAKE/calls.log" "SET GLOBAL innodb_buffer_pool_size = 213909504" "buffer pool en caliente"
has "$GROWTH_CH_CONF_DIR/growth-memory.xml" "<max_server_memory_usage>429391872</max_server_memory_usage>" "ClickHouse 25 %"
has "$GROWTH_CH_CONF_DIR/growth-memory.xml" "<uncompressed_cache_size>0</uncompressed_cache_size>" "cachés mínimas en el perfil pequeño"
hasnt "$GROWTH_CH_CONF_DIR/growth-memory.xml" "background_pool_size" "nunca toca los pools de fondo (ClickHouse no arrancaría)"
has "$GROWTH_CH_CONF_DIR/igr.xml" "clickhouse" "configuración de ClickHouse de la versión"
has "$W/etc/clickhouse-server/users.d/growth-users.xml" "$(printf '%s' clave-ch | sha256sum | cut -d' ' -f1)" "usuario igr con el sha256 del .env"
hasnt "$W/etc/clickhouse-server/users.d/growth-users.xml" "access_management" "igr sin administración de usuarios"
hasnt "$W/etc/clickhouse-server/users.d/growth-users.xml" "clave-ch" "la contraseña nunca en claro"
[[ -s $GROWTH_ETC/clickhouse-default.pass ]] && ok || bad "contraseña aleatoria de default"
has "$FAKE/calls.log" "systemctl restart clickhouse-server.service" "reinicia ClickHouse y espera"
has "$GROWTH_REDIS_CONF_DIR/redis-queue.conf" "maxmemory 327mb" "Redis de colas con tope"
hasnt "$GROWTH_REDIS_CONF_DIR/redis-queue.conf" "__REDIS_PASSWORD__" "contraseña reemplazada"
has "$FAKE/calls.log" "redis-cli auth=si -p 6379 CONFIG SET maxmemory 327mb" "tope en caliente, con la contraseña por entorno"
hasnt "$FAKE/calls.log" "secretoRedis0123456789" "la contraseña nunca en la línea de comandos"
# Sesiones en su propia instancia (0.67.0, F1/B3): configuración, carpeta y arranque en un servidor que ya existía.
has "$GROWTH_REDIS_CONF_DIR/redis-sessions.conf" "maxmemory 81mb" "Redis de sesiones con tope (5 %)"
has "$GROWTH_REDIS_CONF_DIR/redis-sessions.conf" "maxmemory-policy allkeys-lru" "sesiones: borra las viejas en vez de rechazar"
has "$GROWTH_REDIS_CONF_DIR/redis-sessions.conf" "port 6381" "puerto de sesiones"
[[ -d $GROWTH_REDIS_DATA_ROOT/redis-sessions ]] && ok || bad "carpeta de datos de sesiones"
has "$FAKE/calls.log" "systemctl enable --now redis-server@sessions.service" "arranca la instancia de sesiones"
hasnt "$FAKE/calls.log" "enable --now redis-server@queue.service" "no toca las que ya corren"
# Sin los comandos que borran todo o conectan Redis a otro servidor (F18), también en caliente.
for inst in queue cache sessions; do
    has "$GROWTH_REDIS_CONF_DIR/redis-$inst.conf" "user default on >secretoRedis0123456789 ~* &* +@all -flushall -shutdown" "ACL de $inst"
    hasnt "$GROWTH_REDIS_CONF_DIR/redis-$inst.conf" "requirepass" "sin requirepass en $inst"
done
has "$FAKE/calls.log" "redis-cli auth=si -p 6379 ACL SETUSER default on ~* &* +@all -flushall" "ACL en caliente"
has "$SYSTEMD_UNIT_DIR/mariadb.service.d/growth-oom.conf" "OOMScoreAdjust=-300" "prioridad de MariaDB"
eq "$(cat "$W/proc/101/oom_score_adj")" "-300" "prioridad de MariaDB en caliente"
eq "$(cat "$W/proc/102/oom_score_adj")" "200" "prioridad de ClickHouse en caliente"
eq "$(cat "$W/proc/103/oom_score_adj")" "-400" "prioridad de Redis en caliente"
has "$FAKE/calls.log" "systemctl daemon-reload" "recarga systemd"
eq "$(stat -c %a "$GROWTH_ROOT/shared/state")" 1775 "shared/state sticky"
eq "$(stat -c %a "$GROWTH_ROOT/shared")" 755 "shared/ de root, sin escritura para la app"
[[ -d $GROWTH_ROOT/shared/models && -d $GROWTH_ROOT/shared/venvs ]] && ok || bad "carpetas de la app dentro de shared/"
# Disco, kernel y memoria por consulta (0.67.0, F13, F16, F22).
has "$GROWTH_MARIADB_CONF_DIR/90-growth.cnf" "loose-max-binlog-total-size = 4G" "binlogs con techo"
has "$GROWTH_MARIADB_CONF_DIR/90-growth.cnf" "local-infile = 0" "sin LOAD DATA LOCAL"
has "$FAKE/calls.log" "SET GLOBAL max_binlog_total_size = 4294967296" "techo de binlogs en caliente"
has "$GROWTH_CH_CONF_DIR/igr.xml" "<count>5</count>" "registros de ClickHouse con techo"
has "$W/etc/clickhouse-server/users.d/growth-users.xml" "<max_memory_usage>214695936</max_memory_usage>" "memoria por consulta: la mitad del tope"
hasnt "$W/etc/clickhouse-server/users.d/growth-users.xml" "__MAX_QUERY_MEMORY__" "sin marcador"
has "$W/etc/fail2ban/jail.d/growth.conf" "maxretry = 5" "fail2ban para SSH"
has "$FAKE/calls.log" "systemctl restart fail2ban.service" "fail2ban relee"
has "$W/etc/apt/apt.conf.d/52growth-unattended" '"origin=cloudsmith/caddy/stable";' "Caddy se actualiza solo"
has "$W/etc/php-zts/conf.d/90-growth.ini" "zend.exception_ignore_args = On" "PHP sin argumentos en las trazas"
has "$W/etc/php-zts/conf.d/90-growth.ini" "display_errors = Off" "PHP sin errores en la respuesta"
has "$W/etc/sysctl.d/90-growth.conf" "fs.protected_hardlinks = 1" "enlaces duros protegidos"
has "$FAKE/calls.log" "sysctl -q -p $W/etc/sysctl.d/90-growth.conf" "kernel en caliente"
has "$W/etc/systemd/journald.conf.d/90-growth.conf" "SystemMaxUse=2G" "diario con techo"
has "$FAKE/calls.log" "systemctl restart systemd-journald.service" "journald relee"
has "$W/out.log" "Perfil small (1638 MB)" "resumen"
[[ -s $GROWTH_SYSTEM_STATE/applied ]] && ok || bad "sello escrito"

# 2. La misma versión y RAM desde el hook: no hace nada.
: >"$FAKE/calls.log"
eq "$(GROWTH_MEMORY_MB=1638 run apply --hook)" 0 "código de salida del hook"
eq "$(wc -l <"$FAKE/calls.log")" 0 "el hook con sello no llama a nada"

# 3. Sin cambios con --update: al día y sin reinicios.
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "segunda corrida"
has "$W/out.log" "Sistema al día" "sin cambios"
hasnt "$FAKE/calls.log" "restart" "sin reinicios"

# 4. El servidor creció (8 GB) y lo detecta el hook: perfil estándar, todo sin bloquear a systemd.
: >"$FAKE/calls.log"
echo growth.target >>"$FAKE/active"
eq "$(GROWTH_MEMORY_MB=8000 run apply --hook)" 0 "código de salida"
has "$GROWTH_ROOT/shared/.env" "IGR_WORKERS_PROFILE=standard" "perfil estándar"
has "$GROWTH_ROOT/shared/.env" "IGR_AI_LIVE_PROCESSES=12" "los procesos de la IA crecen con la RAM"
has "$GROWTH_ROOT/shared/.env" "IGR_AI_PROCESSES=3" "y los de lo que puede esperar"
eq "$(grep -c '^IGR_AI_LIVE_PROCESSES=' "$GROWTH_ROOT/shared/.env")" 1 "una sola línea por variable"
[[ ! -e $SYSTEMD_UNIT_DIR/growth-ingest@1.service.d/growth-profile.conf ]] && ok || bad "quita el drop-in del worker único"
has "$FAKE/calls.log" "systemctl unmask growth-ingest@2.service" "desenmascara los workers"
has "$FAKE/calls.log" "systemctl --no-block start growth-ingest@2.service" "los arranca sin bloquear"
has "$FAKE/calls.log" "systemctl restart clickhouse-server.service" "ClickHouse se reinicia esperando que vuelva (también en el hook)"
has "$FAKE/calls.log" "systemctl --no-block restart growth-horizon.service" "Horizon con el perfil nuevo"
hasnt "$FAKE/calls.log" "restart growth-app" "nunca reinicia growth-app desde su propio arranque"
hasnt "$GROWTH_CH_CONF_DIR/growth-memory.xml" "uncompressed_cache_size" "sin recortes en el perfil estándar"
has "$GROWTH_ETC/updater.conf" 'GROWTH_INGEST_WORKERS="1 2 3 4"' "cuatro workers"
eq "$(grep -c '^GROWTH_INGEST_WORKERS=' "$GROWTH_ETC/updater.conf")" 1 "una sola línea de workers"

# 4a. Con 4 GB el estándar no cabe: el kernel apaga lo que puede. Con 8 GB, sí.
eq "$(GROWTH_MEMORY_MB=3814 run status)" 0 "status con 4 GB"
has "$W/out.log" "small (3814 MB" "4 GB: perfil pequeño"
has "$W/out.log" "procesos de la IA del chat: 3" "4 GB: tres procesos de IA"
eq "$(GROWTH_MEMORY_MB=7700 run status)" 0 "status con 8 GB"
has "$W/out.log" "standard (7700 MB" "8 GB: perfil estándar"

# 4b. ClickHouse no arranca con la configuración nueva: se restaura la anterior y no se sella.
cp "$GROWTH_CH_CONF_DIR/growth-memory.xml" "$W/memoria-buena.xml"
rm -f "$GROWTH_SYSTEM_STATE/applied"
touch "$FAKE/ch-down"
: >"$FAKE/calls.log"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "nunca falla la actualización"
has "$W/out.log" "se restaura la anterior" "avisa"
eq "$(cat "$GROWTH_CH_CONF_DIR/growth-memory.xml")" "$(cat "$W/memoria-buena.xml")" "vuelve la configuración que funcionaba"
eq "$(grep -c 'systemctl restart clickhouse-server.service' "$FAKE/calls.log")" 2 "reinicia otra vez con la anterior"
[[ ! -e $GROWTH_SYSTEM_STATE/applied ]] && ok || bad "sin sello: lo reintenta la próxima vez"
rm -f "$FAKE/ch-down"

# 5. RAM: la fijada en updater.conf manda; si no, el límite del cgroup (VPS que son contenedores) recorta meminfo.
printf 'MemTotal:       16473600 kB\n' >"$W/proc/meminfo"
mkdir -p "$W/proc/1" "$W/cgroup/lxc/vps1/init.scope"
printf '0::/lxc/vps1/init.scope\n' >"$W/proc/1/cgroup"
echo max >"$W/cgroup/lxc/vps1/init.scope/memory.max"
echo 1717567488 >"$W/cgroup/lxc/vps1/memory.max"
GROWTH_CGROUP_ROOT="$W/cgroup" run status >/dev/null
has "$W/out.log" "Perfil: small (1638 MB de RAM)" "límite del cgroup"
echo max >"$W/cgroup/lxc/vps1/memory.max"
GROWTH_CGROUP_ROOT="$W/cgroup" run status >/dev/null
has "$W/out.log" "Perfil: standard (16087 MB de RAM)" "sin límite, la RAM de meminfo"
printf 'GROWTH_MEMORY_MB=2048\n' >>"$GROWTH_ETC/updater.conf"
GROWTH_CGROUP_ROOT="$W/cgroup" run status >/dev/null
has "$W/out.log" "Perfil: small (2048 MB de RAM)" "la fijada en updater.conf"

# 5. status no cambia nada.
: >"$FAKE/calls.log"
before=$(cat "$GROWTH_ROOT/shared/.env")
eq "$(GROWTH_MEMORY_MB=1638 run status)" 0 "código de status"
eq "$(cat "$GROWTH_ROOT/shared/.env")" "$before" "status no toca el .env"
hasnt "$FAKE/calls.log" "mask" "status no enmascara"
rm -rf "$W"

# 7. Pedidos de actualización huérfanos: se limpian en cada arranque aunque el sello esté al día, nunca durante una
#    actualización, y el vigilante de pedidos se reactiva si se cayó.
world "pedido huérfano"
ST=$GROWTH_ROOT/shared/state
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "primera aplicación"
printf '{"version":"0.1.9","id":"upd_viejo","accepted_at":"2026-11-20T13:32:00Z"}\n' >"$ST/update-request.processing.json"
printf '{"id":"upd_viejo","state":"succeeded"}\n' >"$ST/update-status.json"
: >"$W/etc/systemd/system/growth-update.path"
: >"$FAKE/calls.log"
eq "$(GROWTH_MEMORY_MB=1638 run apply --hook)" 0 "hook con el sello al día"
[[ ! -e $ST/update-request.processing.json ]] && ok || bad "borra el pedido de una actualización ya terminada"
has "$FAKE/calls.log" "systemctl reset-failed growth-update.path" "reactiva el vigilante caído"
has "$FAKE/calls.log" "enable --now growth-update.path" "y lo deja activo"

printf '{"version":"0.2.0","id":"upd_nuevo","accepted_at":"2026-11-20T14:00:00Z"}\n' >"$ST/update-request.processing.json"
printf '{"id":"upd_nuevo","state":"running"}\n' >"$ST/update-status.json"
echo growth-update.path >>"$FAKE/active"
: >"$FAKE/calls.log"
GROWTH_MEMORY_MB=1638 run apply --hook >/dev/null
[[ -e $ST/update-request.processing.json ]] && ok || bad "una actualización corriendo no se toca"
hasnt "$FAKE/calls.log" "reset-failed growth-update.path" "vigilante activo: no se toca"

printf '{"id":"upd_nuevo","state":"succeeded"}\n' >"$ST/update-status.json"
mkdir -p "$(dirname "$GROWTH_LOCK_FILE")"
exec 8>"$GROWTH_LOCK_FILE"; flock 8
GROWTH_MEMORY_MB=1638 run apply --hook >/dev/null
[[ -e $ST/update-request.processing.json ]] && ok || bad "con el candado tomado (growth-update corriendo) no se toca"
flock -u 8; exec 8>&-
GROWTH_MEMORY_MB=1638 run apply --hook >/dev/null
[[ ! -e $ST/update-request.processing.json ]] && ok || bad "sin candado y terminada: se borra"
rm -rf "$W"

# 6. Caddy: el Caddyfile sin editar se pone al día; el editado a mano no se toca.
caddy_world() {
    world "$1"
    mkdir -p "$W/etc/caddy"
    printf 'APP_URL=https://growth.ejemplo.com\n' >>"$GROWTH_ROOT/shared/.env"
    cat >"$W/fake/caddy" <<'EOF'
#!/usr/bin/env bash
echo "caddy $*" >>"$FAKE/calls.log"
[[ $1 == validate && -e $FAKE/caddy-invalid ]] && exit 1
[[ $1 == reload && -e $FAKE/reload-fail ]] && exit 1
exit 0
EOF
    # curl falso: rangos de Cloudflare, el certificado de Authenticated Origin Pulls (-o) y el /up del panel.
    cat >"$W/fake/curl" <<'EOF'
#!/usr/bin/env bash
[[ -e $FAKE/curl-down ]] && exit 7
echo "curl $*" >>"$FAKE/calls.log"
out=""; prev=""
for a in "$@"; do [[ $prev == -o ]] && out=$a; prev=$a; done
case "${*: -1}" in
    */ips-v4) printf '173.245.48.0/20\n103.21.244.0/22\n103.22.200.0/22\n103.31.4.0/22\n141.101.64.0/18\n108.162.192.0/18\n' ;;
    */ips-v6) printf '2400:cb00::/32\n2606:4700::/32\n2803:f800::/32\n2405:b500::/32\n' ;;
    *.pem) cp "$FAKE/aop-ca.pem" "$out" ;;
    */up) [[ ! -e $FAKE/up-down ]] || exit 22 ;;
esac
EOF
    # DNS falso del dominio del panel: lo que diga $FAKE/dns.
    printf '#!/usr/bin/env bash\ncat "$FAKE/dns" 2>/dev/null\n' >"$W/fake/resolve"
    chmod 0755 "$W/fake/caddy" "$W/fake/curl" "$W/fake/resolve"
    export CADDY="$W/fake/caddy" GROWTH_RESOLVE="$W/fake/resolve" GROWTH_CF_AOP_CA="$W/etc/caddy/cloudflare-origin-pull-ca.pem"
    echo caddy >>"$FAKE/active"
}
render_old() { # render_old <plantilla> <correo>
    sed -e "s/__DOMAIN__/growth.ejemplo.com/g" -e "s/__EMAIL_LINE__/${2:+email $2}/" "$1" >"$GROWTH_CADDYFILE"
}

caddy_world "Caddyfile de la 0.1.4 sin editar"
render_old "$REPO/infra/caddy/history/0.1.4.Caddyfile" ops@ejemplo.com
cp "$GROWTH_CADDYFILE" "$W/caddy-antes"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "código de salida"
has "$GROWTH_CADDYFILE" "trusted_proxies static 173.245.48.0/20 103.21.244.0/22" "rangos de Cloudflare descargados"
has "$GROWTH_CADDYFILE" "2405:b500::/32" "también los de IPv6"
has "$GROWTH_CADDYFILE" "client_ip_headers CF-Connecting-IP" "IP real desde Cloudflare"
hasnt "$GROWTH_CADDYFILE" "client_ip_headers CF-Connecting-IP X-Forwarded-For" "nunca el X-Forwarded-For del visitante (F19)"
has "$GROWTH_CADDYFILE" "trusted_proxies_strict" "proxies estrictos"
has "$GROWTH_CADDYFILE" "strict_sni_host on" "Host igual al SNI (F2, F9)"
has "$GROWTH_CADDYFILE" "read_header 10s" "tope a las cabeceras lentas (F3)"
has "$GROWTH_CADDYFILE" "max_header_size 32KB" "cabeceras con tope"
has "$GROWTH_CADDYFILE" "max_size 30MB" "cuerpo con tope en el panel"
has "$GROWTH_CADDYFILE" "max_size 4MB" "cuerpo con tope en la ingesta"
has "$GROWTH_CADDYFILE" 'admin "unix//var/lib/caddy/admin.sock|0600"' "API de Caddy en un socket (F6)"
has "$GROWTH_CADDYFILE" "@blocked path /internal/* /apps/*" "rutas internas cerradas (F14)"
has "$GROWTH_CADDYFILE" "@not_cloudflare_peer not remote_ip 173.245.48.0/20 103.21.244.0/22" "rangos también en las cabeceras de Cloudflare (F19)"
has "$GROWTH_CADDYFILE" "request_header -X-Forwarded-Host" "sin el X-Forwarded-Host del visitante (F9)"
has "$GROWTH_CADDYFILE" "Permissions-Policy" "Permissions-Policy (F24)"
has "$GROWTH_CADDYFILE" "request>headers delete" "sin cabeceras en los registros (F20)"
has "$GROWTH_CADDYFILE" "import cloudflare_only_off" "«solo Cloudflare» apagado por defecto"
has "$GROWTH_CADDYFILE" "header_up X-Forwarded-For {client_ip}" "la app recibe solo la IP resuelta"
has "$GROWTH_CADDYFILE" "email ops@ejemplo.com" "conserva el correo de Let's Encrypt"
has "$GROWTH_CADDYFILE" "growth.ejemplo.com {" "dominio de APP_URL"
has "$GROWTH_CADDYFILE" "resp_headers>Set-Cookie delete" "registros sin cookies"
hasnt "$GROWTH_CADDYFILE" "__" "sin marcadores sin reemplazar"
has "$FAKE/calls.log" "caddy validate --adapter caddyfile" "valida antes de instalar"
has "$FAKE/calls.log" "caddy reload --config $GROWTH_CADDYFILE --adapter caddyfile --address localhost:2019 --force" "recarga por la API de antes (2019)"
hasnt "$FAKE/calls.log" "systemctl restart caddy" "sin reiniciar Caddy"
eq "$(cat "$GROWTH_CADDYFILE.growth.bak")" "$(cat "$W/caddy-antes")" "copia del anterior"
[[ -s $GROWTH_SYSTEM_STATE/caddyfile.sha256 ]] && ok || bad "huella del Caddyfile escrito"
has "$GROWTH_SYSTEM_STATE/cloudflare-ips" "2606:4700::/32" "guarda la lista vigente"
has "$W/out.log" "Caddy: configuración actualizada" "resumen"

: >"$FAKE/calls.log"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "segunda corrida"
hasnt "$FAKE/calls.log" "reload caddy" "al día: no recarga"

# Sin internet: la última lista guardada.
touch "$FAKE/curl-down"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "sin internet"
has "$GROWTH_CADDYFILE" "103.21.244.0/22" "sigue con la lista guardada"

# Editado a mano: no se toca, la versión nueva queda al lado y se avisa una vez.
rm -f "$FAKE/curl-down"
printf 'extra.ejemplo.com {\n\trespond "hola"\n}\n' >>"$GROWTH_CADDYFILE"
cp "$GROWTH_CADDYFILE" "$W/editado"
: >"$FAKE/calls.log"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "editado a mano"
eq "$(cat "$GROWTH_CADDYFILE")" "$(cat "$W/editado")" "el editado no se toca"
has "$GROWTH_CADDYFILE.growth.new" "client_ip_headers" "la versión nueva al lado"
has "$W/out.log" "editado a mano" "avisa"
hasnt "$FAKE/calls.log" "reload caddy" "no recarga"
GROWTH_MEMORY_MB=1638 run apply --update >/dev/null
hasnt "$W/out.log" "editado a mano" "no repite el aviso si la versión nueva no cambió"
rm -rf "$W"

caddy_world "Caddyfile de la 0.1.0 con in. y go."
render_old "$REPO/infra/caddy/history/0.1.0.Caddyfile" ""
touch "$FAKE/curl-down"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "código de salida"
has "$GROWTH_CADDYFILE" "growth.ejemplo.com, go.growth.ejemplo.com, in.growth.ejemplo.com {" "los subdominios de antes siguen atendidos"
hasnt "$GROWTH_CADDYFILE" "email " "sin correo si no había"
has "$GROWTH_CADDYFILE" "2c0f:f248::/32" "sin internet ni lista guardada: la del paquete"
rm -rf "$W"

caddy_world "Caddy rechaza la configuración nueva"
render_old "$REPO/infra/caddy/history/0.1.4.Caddyfile" ""
cp "$GROWTH_CADDYFILE" "$W/caddy-antes"
touch "$FAKE/caddy-invalid"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "no falla la actualización"
eq "$(cat "$GROWTH_CADDYFILE")" "$(cat "$W/caddy-antes")" "inválida: se deja la actual"
has "$W/out.log" "no es válida" "avisa"
rm -f "$FAKE/caddy-invalid"
touch "$FAKE/reload-fail"
: >"$FAKE/calls.log"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "la recarga falla"
eq "$(cat "$GROWTH_CADDYFILE")" "$(cat "$W/caddy-antes")" "vuelve a la anterior"
has "$W/out.log" "se volvió a la anterior" "avisa"
has "$FAKE/calls.log" "systemctl restart caddy" "sin la API de 2019, un reinicio corto"
[[ ! -e $GROWTH_SYSTEM_STATE/caddyfile.sha256 ]] && ok || bad "sin huella si no quedó"
rm -rf "$W"

caddy_world "Caddyfile de la 0.66.0 sin editar"
CF_LIST=$(grep -hE '^[0-9a-fA-F:.]+/[0-9]{1,3}$' "$REPO/infra/caddy/cloudflare-ips.txt" | tr '\n' ' ' | sed 's/ $//')
sed -e "s/__DOMAIN__/growth.ejemplo.com/g" -e "s/__EMAIL_LINE__//" -e "s|__TRUSTED_PROXIES__|$CF_LIST|" \
    "$REPO/infra/caddy/history/0.66.0.Caddyfile" >"$GROWTH_CADDYFILE"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "código de salida"
has "$GROWTH_CADDYFILE" "strict_sni_host on" "se reconoce sin editar y se pone al día"
hasnt "$W/out.log" "editado a mano" "sin aviso de editado"
rm -rf "$W"

# «Solo Cloudflare» (F2): solo se enciende si el DNS pasa por Cloudflare y el panel responde a través de Cloudflare.
caddy_world "solo Cloudflare"
render_old "$REPO/infra/caddy/history/0.66.0.Caddyfile" ""
sed -i "s|__TRUSTED_PROXIES__|173.245.48.0/20|" "$GROWTH_CADDYFILE"
GROWTH_MEMORY_MB=1638 run apply --update >/dev/null
echo "203.0.113.7" >"$FAKE/dns"
: >"$FAKE/calls.log"
eq "$(GROWTH_MEMORY_MB=1638 run cloudflare-only on)" 1 "DNS fuera de Cloudflare: no se enciende"
has "$GROWTH_CADDYFILE" "import cloudflare_only_off" "sigue apagado"
has "$GROWTH_ETC/updater.conf" "GROWTH_CLOUDFLARE_ONLY=0" "la opción queda apagada"
has "$W/out.log" "nube naranja" "dice por qué"
printf '173.245.48.10\n2606:4700::6810:1\n' >"$FAKE/dns"
: >"$FAKE/calls.log"
eq "$(GROWTH_MEMORY_MB=1638 run cloudflare-only on)" 0 "DNS en Cloudflare: se enciende"
has "$GROWTH_CADDYFILE" "import cloudflare_only_on" "bloque del panel solo para Cloudflare"
has "$GROWTH_ETC/updater.conf" "GROWTH_CLOUDFLARE_ONLY=1" "opción guardada"
has "$FAKE/calls.log" "systemctl reload caddy" "ya con el socket: recarga normal"
has "$FAKE/calls.log" "https://growth.ejemplo.com/up" "prueba el panel a través de Cloudflare"
echo "203.0.113.7" >"$FAKE/dns"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "actualización con el DNS fuera de Cloudflare"
has "$GROWTH_CADDYFILE" "import cloudflare_only_off" "se apaga solo: el dueño no queda fuera"
has "$W/out.log" "queda apagado" "avisa"
printf '173.245.48.10\n' >"$FAKE/dns"
GROWTH_MEMORY_MB=1638 run apply --update >/dev/null
has "$GROWTH_CADDYFILE" "import cloudflare_only_on" "vuelve cuando el DNS vuelve a Cloudflare"
: >"$FAKE/dns"
GROWTH_MEMORY_MB=1638 run apply --update >/dev/null
has "$GROWTH_CADDYFILE" "import cloudflare_only_on" "sin respuesta del DNS: se deja como estaba"
printf '173.245.48.10\n' >"$FAKE/dns"
touch "$FAKE/up-down"
eq "$(GROWTH_MEMORY_MB=1638 run cloudflare-only on)" 1 "el panel no responde por Cloudflare"
has "$GROWTH_CADDYFILE" "import cloudflare_only_off" "se apaga otra vez"
has "$GROWTH_ETC/updater.conf" "GROWTH_CLOUDFLARE_ONLY=0" "y la opción también"
rm -f "$FAKE/up-down"
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -keyout "$W/aop.key" -out "$FAKE/aop-ca.pem" -days 2 \
    -subj "/O=CloudFlare, Inc./OU=Origin Pull/CN=origin-pull.cloudflare.net" >/dev/null 2>&1
eq "$(GROWTH_MEMORY_MB=1638 run cloudflare-only aop)" 0 "con Authenticated Origin Pulls"
has "$GROWTH_CADDYFILE" "import cloudflare_only_aop" "exige el certificado de Cloudflare"
[[ -s $GROWTH_CF_AOP_CA ]] && ok || bad "certificado de Cloudflare instalado"
eq "$(GROWTH_MEMORY_MB=1638 run cloudflare-only off)" 0 "apagar"
has "$GROWTH_CADDYFILE" "import cloudflare_only_off" "apagado"
hasnt "$W/out.log" "editado a mano" "nunca se toma por editado a mano"
rm -rf "$W"

caddy_world "Caddyfile de ejemplo del paquete de Caddy"
printf ':80 {\n\troot * /usr/share/caddy\n\tfile_server\n}\n' >"$GROWTH_CADDYFILE"
cp "$GROWTH_CADDYFILE" "$W/caddy-antes"
eq "$(GROWTH_MEMORY_MB=1638 run apply --install)" 0 "código de salida"
eq "$(cat "$GROWTH_CADDYFILE")" "$(cat "$W/caddy-antes")" "lo reemplaza install.sh, no growth-system"
[[ ! -e $GROWTH_CADDYFILE.growth.new ]] && ok || bad "sin versión nueva al lado ni aviso"
rm -rf "$W"

# 7. Copias desde el panel: un servidor de una versión anterior (sin despachador) lo recibe con la actualización.
world "despachador de copias en una actualización"
mkdir -p "$GROWTH_LIB_DIR/backup" "$GROWTH_SBIN_DIR"
echo "# librería vieja" >"$GROWTH_LIB_DIR/backup/growth-backup-lib.sh"
cp "$REPO/infra/systemd/growth-backup.path" "$REPO/infra/systemd/growth-backup-dispatch.service" "$SYSTEMD_UNIT_DIR/"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "código de salida"
cmp -s "$GROWTH_LIB_DIR/backup/growth-backup-dispatch" "$REPO/infra/backup/growth-backup-dispatch" && ok || bad "instala el despachador de la versión"
cmp -s "$GROWTH_LIB_DIR/backup/growth-backup-lib.sh" "$REPO/infra/backup/growth-backup-lib.sh" && ok || bad "con su librería"
eq "$(stat -c %a "$GROWTH_LIB_DIR/backup/growth-backup-dispatch")" 755 "permisos del despachador"
has "$FAKE/calls.log" "systemctl enable growth-backup.path" "habilita la unidad .path"
has "$FAKE/calls.log" "systemctl start growth-backup.path" "y la arranca"
has "$W/out.log" "el panel ya puede configurarlas" "resumen"
eq "$(readlink "$GROWTH_SBIN_DIR/growth-restore")" "$GROWTH_LIB_DIR/backup/growth-restore" "«sudo growth-restore» queda a mano (0.97.0)"
[[ -f $GROWTH_ROOT/shared/state/backup-status.json ]] && ok || bad "publica el primer estado para el panel"
eq "$(jq -r '.configured' "$GROWTH_ROOT/shared/state/backup-status.json" 2>/dev/null)" false "sin destino todavía"
# Ya habilitada y con el despachador: no se reinstala ni se vuelve a habilitar; uno instalado nunca se reemplaza.
echo "# despachador de otra versión sana" >"$GROWTH_LIB_DIR/backup/growth-backup-dispatch"
chmod 0755 "$GROWTH_LIB_DIR/backup/growth-backup-dispatch"
: >"$FAKE/calls.log"
rm -f "$GROWTH_SYSTEM_STATE/applied"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "segunda corrida"
has "$GROWTH_LIB_DIR/backup/growth-backup-dispatch" "otra versión sana" "no reemplaza el instalado"
hasnt "$FAKE/calls.log" "enable growth-backup.path" "no vuelve a habilitar"
# Desde el hook (actualizador anterior): sin bloquear a systemd.
sed -i '/growth-backup.path/d' "$FAKE/enabled"
rm -f "$GROWTH_SYSTEM_STATE/applied"
: >"$FAKE/calls.log"
eq "$(GROWTH_MEMORY_MB=1638 run apply --hook)" 0 "hook"
has "$FAKE/calls.log" "systemctl --no-block start growth-backup.path" "arranca sin esperar"
rm -rf "$W"

world "sin scripts de root (instalación a medias): no instala nada"
cp "$REPO/infra/systemd/growth-backup.path" "$SYSTEMD_UNIT_DIR/"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "código de salida"
[[ ! -e $GROWTH_LIB_DIR/backup/growth-backup-dispatch ]] && ok || bad "no crea /usr/local/lib/growth/backup"
hasnt "$FAKE/calls.log" "enable growth-backup.path" "no habilita una unidad sin despachador"
rm -rf "$W"

world "shared/ de la app y state/ cambiado por un symlink (servidor de antes de la 0.42.0)"
mkdir -p "$W/victima"
chmod 0700 "$W/victima"
rm -rf "$GROWTH_ROOT/shared/state"
ln -s "$W/victima" "$GROWTH_ROOT/shared/state"
chmod 0777 "$GROWTH_ROOT/shared"
eq "$(GROWTH_MEMORY_MB=1638 run apply --update)" 0 "código de salida"
[[ -d $GROWTH_ROOT/shared/state && ! -L $GROWTH_ROOT/shared/state ]] && ok || bad "state/ vuelve a ser una carpeta"
eq "$(stat -c %a "$GROWTH_ROOT/shared/state")" 1775 "state/ sticky"
eq "$(stat -c %a "$W/victima")" 700 "no tocó lo que apuntaba el symlink"
eq "$(stat -c %a "$GROWTH_ROOT/shared")" 755 "shared/ sin escritura para la app"
rm -rf "$W"

# 8. bin/growth-web: la espera máxima por un hilo de PHP solo si la FrankenPHP instalada la entiende (F3).
world "growth-web: espera por un hilo, hilos de más y la conexión del chat"
printf 'APP_KEY=base64:prueba=\n' >"$W/env-web"
cat >"$W/fake/frankenphp" <<'EOF'
#!/usr/bin/env bash
if [[ $1 == adapt ]]; then
    [[ -e $FAKE/fp-vieja ]] && exit 1
    [[ -e $FAKE/fp-sin-hilos ]] && grep -q 'max_threads' "$3" && exit 1
    grep -qE 'max_wait_time 15s|max_threads [0-9]+$' "$3" || [[ $GROWTH_LIVE_BLOCK == live_on && -n $GROWTH_LIVE_KEY ]]
    exit $?
fi
echo "frankenphp $1 espera=[$GROWTH_PHP_MAX_WAIT] hilos=$GROWTH_PHP_THREADS puerto=$GROWTH_PORT vivo=$GROWTH_LIVE_BLOCK clave=$GROWTH_LIVE_KEY" >>"$FAKE/calls.log"
echo "más=[$GROWTH_PHP_MAX] tope=$GROWTH_PHP_MAX_THREADS" >>"$FAKE/calls.log"
EOF
chmod 0755 "$W/fake/frankenphp"
web() { GROWTH_ENV_FILE="$W/env-web" FRANKENPHP="$W/fake/frankenphp" GROWTH_PHP_THREADS=${HILOS-2} "$REPO/infra/bin/growth-web" "$1" >/dev/null 2>&1; }
live_key=$(php -r 'echo hash_hmac("sha256", "igr-live", "base64:prueba=");')
web 8080
has "$FAKE/calls.log" "frankenphp run espera=[max_wait_time 15s] hilos=2 puerto=8080 vivo=live_on clave=$live_key" "con una FrankenPHP que lo entiende, y la conexión del chat con la clave de la app"
: >"$FAKE/calls.log"
web 8081
has "$FAKE/calls.log" "puerto=8081 vivo=live_off clave=" "la conexión del chat solo en growth-app"
# Hilos de más mientras otros esperan a la IA o a una tienda (0.84.0): cuatro veces los de siempre, entre 16 y 64.
has "$FAKE/calls.log" "más=[max_threads 16] tope=16" "hasta 16 en un servidor pequeño"
for t in "6 24" "8 32" "40 64" "90 90" "x 16"; do
    : >"$FAKE/calls.log"
    HILOS=${t% *} web 8080
    has "$FAKE/calls.log" "tope=${t#* }" "con ${t% *} hilos, hasta ${t#* }"
done
: >"$FAKE/calls.log"
GROWTH_PHP_MAX_THREADS=5 web 8080
has "$FAKE/calls.log" "más=[max_threads 5] tope=5" "el del entorno manda"
touch "$FAKE/fp-sin-hilos"
: >"$FAKE/calls.log"
web 8080
has "$FAKE/calls.log" "espera=[max_wait_time 15s]" "si no entiende los hilos de más, arranca con lo demás"
has "$FAKE/calls.log" "más=[] tope=16" "sin esa línea"
rm -f "$FAKE/fp-sin-hilos"
touch "$FAKE/fp-vieja"
: >"$FAKE/calls.log"
web 8080
has "$FAKE/calls.log" "frankenphp run espera=[] hilos=2 puerto=8080 vivo=live_off" "con una vieja arranca sin las opciones"
has "$FAKE/calls.log" "más=[]" "ni hilos de más"
has "$REPO/infra/config/frankenphp/Caddyfile" '{$GROWTH_PHP_MAX_WAIT}' "la plantilla la toma del entorno"
has "$REPO/infra/config/frankenphp/Caddyfile" '{$GROWTH_PHP_MAX}' "los hilos de más también"
has "$REPO/infra/config/frankenphp/Caddyfile" 'grace_period 15s' "un chat de la web abierto no detiene el reinicio"
has "$REPO/infra/config/frankenphp/Caddyfile" "respond @stray_php 404" "solo se ejecuta index.php"
rm -rf "$W"

# 9. Tope por IP en 80/443 con nftables (0.67.0, F2/F3): fuera de Cloudflare, idempotente y con opción de apagarlo.
world "tope por IP en 80/443"
eq "$(GROWTH_MEMORY_MB=4000 run apply --update)" 0 "código de salida"
EDGE="$GROWTH_ETC/edge.nft"
has "$EDGE" "elements = { 173.245.48.0/20, 103.21.244.0/22" "rangos IPv4 de Cloudflare (los del paquete)"
has "$EDGE" "2400:cb00::/32" "rangos IPv6 de Cloudflare"
hasnt "$EDGE" "__CLOUDFLARE" "sin marcadores"
has "$EDGE" "ct count over 1024" "tope de conexiones abiertas por IPv4"
has "$EDGE" "ip6 saddr & ffff:ffff:ffff:ffff:: limit rate over 50/second" "IPv6 por red /64"
has "$SYSTEMD_UNIT_DIR/growth-edge.service" "ExecStart=/usr/sbin/nft -f /etc/growth/edge.nft" "unidad instalada"
has "$FAKE/calls.log" "nft -c -f" "revisa la tabla antes de escribirla"
has "$FAKE/calls.log" "systemctl enable growth-edge.service" "queda para cada arranque"
has "$FAKE/calls.log" "systemctl restart growth-edge.service" "la carga ya"
has "$W/out.log" "nftables: tope por IP en 80/443" "resumen"
: >"$FAKE/calls.log"
GROWTH_MEMORY_MB=4000 run apply --update >/dev/null
hasnt "$FAKE/calls.log" "restart growth-edge" "sin cambios no recarga"
hasnt "$W/out.log" "nftables" "nada que decir sin cambios"
# Alguien vació las reglas (nft flush ruleset): la siguiente aplicación la vuelve a cargar.
rm -f "$FAKE/nft-loaded"
GROWTH_MEMORY_MB=4000 run apply --update >/dev/null
has "$FAKE/calls.log" "systemctl restart growth-edge.service" "vuelve a cargar la tabla que falta"
# Rangos nuevos de Cloudflare que nft rechaza: la tabla de antes sigue.
mkdir -p "$GROWTH_SYSTEM_STATE"
printf '198.51.100.0/24\n2001:db8::/32\n' >"$GROWTH_SYSTEM_STATE/cloudflare-ips"
touch "$FAKE/nft-reject"
eq "$(GROWTH_MEMORY_MB=4000 run apply --update)" 0 "nunca falla la actualización"
has "$W/out.log" "nftables no aceptó la tabla" "lo dice"
hasnt "$EDGE" "198.51.100.0/24" "la tabla de antes sigue"
rm -f "$FAKE/nft-reject"
GROWTH_MEMORY_MB=4000 run apply --update >/dev/null
has "$EDGE" "elements = { 198.51.100.0/24 }" "con la lista guardada de Cloudflare"
# Apagado desde updater.conf.
echo GROWTH_EDGE_LIMITS=0 >>"$GROWTH_ETC/updater.conf"
: >"$FAKE/calls.log"
GROWTH_MEMORY_MB=4000 run apply --update >/dev/null
has "$FAKE/calls.log" "systemctl disable --now growth-edge.service" "deshabilita la unidad"
has "$FAKE/calls.log" "nft delete table inet growth_edge" "quita la tabla"
[[ ! -e $EDGE ]] && ok || bad "borra edge.nft"
has "$W/out.log" "tope por IP en 80/443 apagado" "lo dice"
rm -rf "$W"
world "tope por IP sin nftables"
eq "$(NFT="$W/fake/no-hay-nft" GROWTH_MEMORY_MB=4000 run apply --update)" 0 "sin nft no falla"
has "$W/out.log" "nftables no está instalado" "lo dice"
[[ ! -e $GROWTH_ETC/edge.nft ]] && ok || bad "no escribe la tabla"
rm -rf "$W"
world "tope por IP con status"
eq "$(GROWTH_MEMORY_MB=4000 run status)" 0 "status"
[[ ! -e $GROWTH_ETC/edge.nft && ! -e $SYSTEMD_UNIT_DIR/growth-edge.service ]] && ok || bad "status no escribe nada"
has "$W/out.log" "nftables: se aplicaría" "status dice lo que haría"
rm -rf "$W"
T="tope por IP: la tabla de verdad"
if command -v nft >/dev/null 2>&1 && [[ $(id -u) == 0 ]]; then
    tmpnft=$(mktemp)
    sed -e 's|__CLOUDFLARE_V4__|173.245.48.0/20, 103.21.244.0/22|' -e 's|__CLOUDFLARE_V6__|2400:cb00::/32|' \
        "$REPO/infra/config/nftables/growth-edge.nft" >"$tmpnft"
    nft -c -f "$tmpnft" >/dev/null 2>&1 && ok || bad "nft -c rechaza la plantilla"
    rm -f "$tmpnft"
fi

# 10. SSH solo con llave, a pedido (0.67.0, F11): nunca deja a nadie afuera.
world "harden-ssh"
SSHCONF="$GROWTH_SSHD_CONF_DIR/10-growth.conf"
eq "$(run harden-ssh)" 1 "sin llaves no hace nada"
has "$W/out.log" "No se cambió SSH" "lo dice"
[[ ! -e $SSHCONF ]] && ok || bad "sin llaves no escribe la configuración"
echo "# comentario ssh-ed25519 AAAA" >"$W/authorized_keys"
eq "$(run harden-ssh)" 1 "una llave comentada no cuenta"
echo "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExample dueno@equipo" >>"$W/authorized_keys"
touch "$FAKE/sshd-bad"
eq "$(run harden-ssh)" 1 "sshd -t falla: no cambia nada"
[[ ! -e $SSHCONF ]] && ok || bad "quita la configuración rechazada"
hasnt "$FAKE/calls.log" "systemctl reload ssh" "no recarga con una configuración rechazada"
rm -f "$FAKE/sshd-bad"
eq "$(run harden-ssh)" 0 "con llave"
has "$SSHCONF" "PasswordAuthentication no" "sin contraseñas"
has "$SSHCONF" "PermitRootLogin prohibit-password" "root solo con llave"
has "$FAKE/calls.log" "sshd -t" "revisa antes"
has "$FAKE/calls.log" "systemctl reload ssh.service" "recarga sin cortar la sesión"
rm -rf "$W"

# Plantilla: los marcadores y las anteriores guardadas para reconocer los Caddyfile sin editar.
T="plantilla"
for m in __DOMAIN__ __EMAIL_LINE__ __TRUSTED_PROXIES__ __CLOUDFLARE_ONLY__; do has "$REPO/infra/caddy/Caddyfile" "$m" "marcador $m"; done
[[ $(find "$REPO/infra/caddy/history" -name '*.Caddyfile' | wc -l) -ge 2 ]] && ok || bad "plantillas anteriores en caddy/history"

# Archivos compilados del panel (0.84.0): quien tiene abierta la versión anterior los sigue encontrando después de actualizar.
world "archivos compilados de la versión anterior"
build() { # build <versión> <archivo…>: una versión con su panel compilado
    local v=$1 f
    shift
    mkdir -p "$GROWTH_ROOT/releases/$v/hub/public/build/assets"
    echo "{\"v\":\"$v\"}" >"$GROWTH_ROOT/releases/$v/hub/public/build/manifest.json"
    for f in "$@"; do echo "$f de $v" >"$GROWTH_ROOT/releases/$v/hub/public/build/assets/$f"; done
}
assets() { find "$GROWTH_ROOT/releases/$1/hub/public/build/assets" -mindepth 1 -printf '%f\n' | LC_ALL=C sort | tr '\n' ' '; }
build 0.82.0 app-82.js comun-X.js
build 0.83.0 app-83.js perfil-83.css comun-X.js
build 0.84.0 app-84.js comun-X.js
mkdir -p "$GROWTH_ROOT/releases/0.81.0/hub" "$GROWTH_ROOT/releases/0.85.0.partial/hub/public/build/assets"
echo a-medias >"$GROWTH_ROOT/releases/0.85.0.partial/hub/public/build/assets/app-85.js"
ln -s /etc/passwd "$GROWTH_ROOT/releases/0.83.0/hub/public/build/assets/enlace.js"
echo x >"$GROWTH_ROOT/releases/0.83.0/hub/public/build/assets/raro nombre.js"
eq "$(run carry-assets 0.84.0)" 0 "código de salida"
eq "$(assets 0.84.0)" "app-82.js app-83.js app-84.js comun-X.js perfil-83.css " "los de las versiones anteriores, sin enlaces ni nombres raros ni versiones a medias"
eq "$(cat "$GROWTH_ROOT/releases/0.84.0/hub/public/build/assets/comun-X.js")" "comun-X.js de 0.84.0" "los suyos no se pisan"
eq "$(cat "$GROWTH_ROOT/releases/0.84.0/hub/public/build/manifest.json")" '{"v":"0.84.0"}' "su manifiesto queda igual"
eq "$(stat -c %i "$GROWTH_ROOT/releases/0.84.0/hub/public/build/assets/app-83.js")" "$(stat -c %i "$GROWTH_ROOT/releases/0.83.0/hub/public/build/assets/app-83.js")" "el mismo archivo en disco: no ocupa el doble"
eq "$(run carry-assets 0.84.0)" 0 "se puede repetir"
eq "$(sort "$GROWTH_ROOT/releases/0.84.0/.carried-assets" | tr '\n' ' ')" "app-82.js app-83.js perfil-83.css " "anota lo que trajo, una vez"
# La siguiente solo toma los propios de cada versión que sigue instalada: no se acumulan para siempre.
rm -rf "$GROWTH_ROOT/releases/0.82.0" "$GROWTH_ROOT/releases/0.83.0"
build 0.85.0 app-85.js comun-X.js
eq "$(run carry-assets 0.85.0)" 0 "la siguiente versión"
eq "$(assets 0.85.0)" "app-84.js app-85.js comun-X.js " "sin los que la anterior había traído"
# Lo que no se entiende no hace nada.
for v in ../x 0.84 "" 9.9.9; do eq "$(run carry-assets "$v")" "$([[ $v == 9.9.9 ]] && echo 0 || echo 2)" "carry-assets «$v»"; done
# El actualizador que ya está instalado en los servidores no conoce «carry-assets»: lo hace «apply --update».
world "archivos compilados con un actualizador anterior"
build 0.83.0 app-83.js
build 0.84.0 app-84.js
ln -sfn releases/0.84.0 "$GROWTH_ROOT/current"
eq "$(GROWTH_MEMORY_MB=8000 run apply --update)" 0 "código de salida"
eq "$(assets 0.84.0)" "app-83.js app-84.js " "trae los de la versión anterior"

# «reload-env» (0.84.0): después de restaurar el .env de una copia o de cambiarlo a mano (infra/backup/RESTAURACION.md).
world "reload-env"
mkdir -p "$GROWTH_ROOT/releases/0.84.0/hub/bootstrap/cache"
: >"$GROWTH_ROOT/releases/0.84.0/hub/artisan"
ln -s "$GROWTH_ROOT/releases/0.84.0" "$GROWTH_ROOT/current"
eq "$(GROWTH_MEMORY_MB=8000 run apply --update)" 0 "la actualización de antes"
sed -i 's/^REDIS_PASSWORD=.*/REDIS_PASSWORD=claveDeLaCopia0123456789/' "$GROWTH_ROOT/shared/.env"
: >"$FAKE/calls.log"
eq "$(GROWTH_MEMORY_MB=8000 run reload-env)" 0 "código de salida"
has "$GROWTH_REDIS_CONF_DIR/redis-queue.conf" "claveDeLaCopia0123456789" "Redis con la contraseña del .env"
has "$FAKE/calls.log" "systemctl restart redis-server@queue.service" "Redis se reinicia: con la contraseña de antes la app no entraría"
has "$FAKE/calls.log" "artisan config:cache" "rearma la caché de configuración aunque ninguna variable cambiara aquí"
has "$FAKE/calls.log" "systemctl restart growth.target" "y levanta los servicios (también si estaban detenidos)"
eq "$(tail -n1 "$FAKE/calls.log")" "systemctl restart growth.target" "al final de todo"
hasnt "$W/out.log" "claveDeLaCopia0123456789" "sin mostrar contraseñas"
rm -f "$GROWTH_ROOT/shared/.env"
: >"$FAKE/calls.log"
eq "$(GROWTH_MEMORY_MB=8000 run reload-env)" 1 "sin .env no toca nada"
hasnt "$FAKE/calls.log" "restart" "ni reinicia"
rm -rf "$W"

# La llave de los paquetes de Redis (0.96.1): la de antes fue anulada. Llaves de prueba, sin red; gpg falso con los números
# de las de verdad (el archivo dice cuál es).
redis_world() { # redis_world <nombre> <llave instalada> <lo que entrega Redis>
    world "$1"
    mkdir -p "$W/etc/apt/keyrings"
    printf '%s\n' "$2" >"$GROWTH_REDIS_KEYRING"
    printf '%s\n' "$3" >"$W/fake/redis-key"
    cat >"$W/fake/gpg" <<'EOF'
#!/usr/bin/env bash
f=${*: -1}
case " $* " in
    *" --show-keys "*) grep -q '^llave ' "$f" && printf 'pub:-:4096:1:%s:0:::-:::scSC:\n' "$(cut -d' ' -f2 "$f")" ;;
    *" --dearmor "*) cp "$f" "${*: -2:1}" ;;
esac
EOF
    printf '#!/usr/bin/env bash\n[[ -s $FAKE/redis-key ]] || exit 22\nout=""; prev=""\nfor a in "$@"; do [[ $prev == -o ]] && out=$a; prev=$a; done\n[[ ${*: -1} == https://packages.redis.io/keys/deb ]] && cp "$FAKE/redis-key" "$out"\n' >"$W/fake/curl"
    chmod 0755 "$W/fake/gpg" "$W/fake/curl"
}
OLD_KEY="llave 5F4349D6BF53AA0C" NEW_KEY="llave 1DAFBC586C45B649"
redis_world "llave de Redis anulada" "$OLD_KEY" "$NEW_KEY"
eq "$(PATH="$W/fake:$PATH" GROWTH_MEMORY_MB=8000 run apply --update)" 0 "código de salida"
eq "$(cat "$GROWTH_REDIS_KEYRING")" "$NEW_KEY" "queda la nueva"
has "$W/out.log" "llave nueva de sus paquetes" "y lo cuenta"
redis_world "llave de Redis al día" "$NEW_KEY" "otra cosa"
eq "$(PATH="$W/fake:$PATH" GROWTH_MEMORY_MB=8000 run apply --update)" 0 "código de salida"
eq "$(cat "$GROWTH_REDIS_KEYRING")" "$NEW_KEY" "no se toca"
for bad_answer in "" "<html>error</html>" "$OLD_KEY"; do
    redis_world "llave de Redis: respuesta «$bad_answer»" "$OLD_KEY" "$bad_answer"
    [[ -n $bad_answer ]] || : >"$W/fake/redis-key"
    eq "$(PATH="$W/fake:$PATH" GROWTH_MEMORY_MB=8000 run apply --update)" 0 "la actualización sigue"
    eq "$(cat "$GROWTH_REDIS_KEYRING")" "$OLD_KEY" "no la cambia por algo que no es una llave"
    has "$W/out.log" "no se pudo bajar la nueva" "y avisa"
done

# La memoria de respaldo que crea el instalador (0.96.2): solo la función, con programas de mentira.
world "memoria de respaldo al instalar"
swap_case() { # swap_case <MB de RAM> [HAY=…|CONT=0|LIBRE=…|MAL=1]: corre make_swap dos veces y dice cómo quedó
    rm -f "$W/swapfile" "$W/90-growth-swap.conf"
    : >"$W/fstab"
    env MEM_MB="$1" "${@:2}" GROWTH_SWAPFILE="$W/swapfile" GROWTH_FSTAB="$W/fstab" GROWTH_SYSCTL_DIR="$W" bash -euo pipefail -c '
        warn() { echo "AVISO $*"; }; info() { :; }; sysctl() { :; }; mkswap() { :; }
        fallocate() { : >"$3"; }
        swapon() { if [ "$1" = --show ]; then printf %s "${HAY:-}"; else return "${MAL:-0}"; fi; }
        systemd-detect-virt() { return "${CONT:-1}"; }
        df() { printf "Avail\n%s\n" "${LIBRE:-33000}"; }
        eval "$(sed -n "/^make_swap() {/,/^}/p" "$0")"
        make_swap; make_swap' "$REPO/infra/install.sh" >"$W/out.log" 2>&1 || echo "falló"
    if [[ -e $W/swapfile ]]; then echo "creada $(wc -l <"$W/fstab")"; else echo "no $(wc -l <"$W/fstab")"; fi
}
eq "$(swap_case 3814)" "creada 1" "4 GB sin swap: se crea, y una sola vez"
has "$W/90-growth-swap.conf" "vm.swappiness = 10" "solo como respaldo"
eq "$(swap_case 7700)" "no 0" "8 GB: no hace falta"
eq "$(swap_case 3814 HAY=/dev/sda2)" "no 0" "ya tenía: no se toca"
eq "$(swap_case 3814 CONT=0)" "no 0" "en un contenedor no se puede"
eq "$(swap_case 3814 LIBRE=9000)" "no 0" "sin espacio en el disco"
has "$W/out.log" "hacen falta 16 GB" "dice por qué"
eq "$(swap_case 3814 MAL=1)" "no 0" "si el sistema no deja, no queda nada a medias"
rm -rf "$W"

printf '\ngrowth-system: %d comprobaciones bien, %d mal.\n' "$PASS" "$FAILS"
((FAILS == 0))
