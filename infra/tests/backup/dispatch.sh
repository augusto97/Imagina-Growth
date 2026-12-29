#!/usr/bin/env bash
# Pruebas de growth-backup-dispatch (Plataforma → Copias de seguridad, docs/despliegue.md §6) con rclone,
# ssh-keygen, ssh-keyscan y systemctl falsos: pedidos válidos e inválidos, permisos 0600, la llave generada una
# sola vez, el estado sin secretos y los symlinks que no se siguen. Sin root, sin red y sin Storage Box:
#   bash infra/tests/backup/dispatch.sh        (también lo corre infra/tests/backup/run.sh)
# shellcheck disable=SC2016,SC2015,SC2034  # las comprobaciones van entre comillas simples (se evalúan después); «A && ok || bad» es la forma
# shellcheck source-path=SCRIPTDIR
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
DISPATCH=$(cd "$HERE/../../backup" && pwd)/growth-backup-dispatch

PASS=0
FAIL=0
ok() { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  \033[31m✗\033[0m %s\n' "$1"; }
check() { if eval "$2"; then ok "$1"; else bad "$1 ($2)"; fi; }
called() { grep -qF -- "$1" "$CALLS"; }
st() { jq -r "$1" "$STATE/backup-status.json" 2>/dev/null; }
mode() { stat -c %a "$1" 2>/dev/null; }

ENC='frase de cifrado larga y secreta'
PW='Clave#del$Storage"Box'
HB_M='https://uptime.betterstack.com/api/v1/heartbeat/HBmariadb12345'
HB_C='https://uptime.betterstack.com/api/v1/heartbeat/HBclickhouse678'

make_fakes() {
    case ${FAKEBIN:-} in /tmp/growth-dispatch-test.?*/bin) ;; *) echo "FAKEBIN inválido" >&2; exit 2 ;; esac
    mkdir -p "$FAKEBIN"
    # rclone: anota cada llamada (nunca la entrada), el modo de su configuración, y simula el Storage Box en
    # $FAKE_REMOTE (growth-backup:… y growth-install:…). FAKE_RCLONE_ERR hace fallar la conexión con ese mensaje
    # (FAKE_RCLONE_ERR_CMD: solo ese comando) y FAKE_RCLONE_VERSION dice qué versión es.
    cat >"$FAKEBIN/rclone" <<'SH'
#!/usr/bin/env bash
cfg=""; args=()
while [ $# -gt 0 ]; do
  case $1 in
    --config) cfg=$2; shift ;;
    --contimeout|--timeout|--retries|--low-level-retries|--max-depth) shift ;;
    --*) ;;
    *) args+=("$1") ;;
  esac
  shift
done
echo "rclone ${args[*]}" >>"$CALLS"
[ -n "$cfg" ] && echo "config-mode $(stat -c %a "$cfg") ${cfg##*/}" >>"$CALLS"
if [ "${args[0]}" = obscure ]; then
  IFS= read -r line
  printf 'OBS%s\n' "$(printf '%s' "$line" | base64 -w0 | tr '+/' '-_' | tr -d '=')"
  exit 0
fi
if [ "${args[0]}" = version ]; then echo "rclone v${FAKE_RCLONE_VERSION:-1.60.1-DEV}"; echo "- os/version: ubuntu 24.04"; exit 0; fi
# FAKE_RCLONE_ERR_CFG=install: solo falla con la configuración de un solo uso (la de la contraseña).
if [ -n "${FAKE_RCLONE_ERR:-}" ]; then
  fail=1
  if [ "${FAKE_RCLONE_ERR_CFG:-}" = install ]; then case ${cfg##*/} in .install.*) ;; *) fail=0 ;; esac; fi
  if [ -n "${FAKE_RCLONE_ERR_CMD:-}" ] && [ "${args[0]}" != "$FAKE_RCLONE_ERR_CMD" ]; then fail=0; fi
  if [ $fail = 1 ]; then echo "ERROR : $FAKE_RCLONE_ERR" >&2; exit 1; fi
fi
map() { case $1 in growth-backup:*) echo "$FAKE_REMOTE/crypt/${1#growth-backup:}" ;; growth-install:*|growth-storagebox:*) echo "$FAKE_REMOTE/sftp/${1#*:}" ;; *) echo "$FAKE_REMOTE/other/${1#*:}" ;; esac; }
case ${args[0]} in
  # Como el de verdad, en varias escrituras: con «grep -q» detrás y pipefail, la segunda fallaba al azar (0.84.0).
  listremotes) if [ -f "$FAKE_STATE/remotes" ]; then cat "$FAKE_STATE/remotes"; sleep 0.02; echo "zz-destino:" || exit 1; fi ;;
  # config show REMOTO: la sección de su configuración sin la contraseña (la de --config o, a mano, $FAKE_STATE/rclone.conf).
  config) awk -v s="[${args[2]}]" '/^\[/ { on = ($0 == s) } on && NF { sub(/^password = .*/, "password = *** ENCRYPTED ***"); print; n++ } END { exit n ? 0 : 1 }' "${cfg:-$FAKE_STATE/rclone.conf}" ;;
  mkdir) mkdir -p "$(map "${args[1]}")" ;;
  rcat) p=$(map "${args[1]}"); mkdir -p "$(dirname "$p")"; cat >"$p" ;;
  deletefile) rm -f "$(map "${args[1]}")" ;;
  cat) p=$(map "${args[1]}"); [ -f "$p" ] || { echo "ERROR : object not found" >&2; exit 3; }; cat "$p" ;;
  lsf) ls "$(map "${args[1]}")" 2>/dev/null; true ;;
  lsjson) p=$(map "${args[1]}"); [ -d "$p" ] || { echo "ERROR : : error listing: directory not found" >&2; exit 3; }; echo '[]' ;;
  about) echo '{"total":1099511627776,"used":1000,"free":1099511626776}' ;;
esac
SH
    # ssh-keygen: genera una llave de mentira (y cuenta cuántas veces), da su huella o la pública.
    cat >"$FAKEBIN/ssh-keygen" <<'SH'
#!/usr/bin/env bash
echo "ssh-keygen $*" >>"$CALLS"
[ -n "${FAKE_KEYGEN_FAIL:-}" ] && exit 1
f=""; comment=""; mode=gen
while [ $# -gt 0 ]; do
  case $1 in -f) f=$2; shift ;; -C) comment=$2; shift ;; -l) mode=fp ;; -lf) mode=fp; f=$2; shift ;; -y) mode=pub ;; esac
  shift
done
case $mode in
  gen) echo "GEN" >>"$FAKE_STATE/keygen-count"
       printf -- '-----BEGIN OPENSSH PRIVATE KEY-----\nfalsa-%s\n-----END OPENSSH PRIVATE KEY-----\n' "$RANDOM" >"$f"
       echo "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFalsa$RANDOM $comment" >"$f.pub" ;;
  fp) [ -s "$f" ] || exit 1; echo "256 SHA256:huellaFalsa${f##*/} x (ED25519)" ;;
  pub) echo "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIDerivada growth" ;;
esac
SH
    # ssh-keyscan: la llave del servidor; FAKE_KEYSCAN=refused|silent simula que no responde.
    cat >"$FAKEBIN/ssh-keyscan" <<'SH'
#!/usr/bin/env bash
echo "ssh-keyscan $*" >>"$CALLS"
host=${*: -1}; port=22
while [ $# -gt 0 ]; do case $1 in -p) port=$2; shift ;; esac; shift; done
case ${FAKE_KEYSCAN:-ok} in
  refused) echo "connect (\`$host'): Connection refused" >&2; exit 0 ;;
  silent) exit 0 ;;
esac
echo "# $host:$port SSH-2.0-OpenSSH"
echo "[$host]:$port ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIServidor"
SH
    # systemctl: anota; is-enabled según $FAKE_STATE/enabled; show ActiveState según $FAKE_STATE/active-<unidad>.
    cat >"$FAKEBIN/systemctl" <<'SH'
#!/usr/bin/env bash
echo "systemctl $*" >>"$CALLS"
case $1 in
  is-enabled) grep -qx "$2" "$FAKE_STATE/enabled" 2>/dev/null && echo enabled || echo disabled ;;
  enable) for u in "$@"; do case $u in enable|--*) ;; *) echo "$u" >>"$FAKE_STATE/enabled" ;; esac; done ;;
  show) cat "$FAKE_STATE/active-${*: -1}" 2>/dev/null || echo inactive ;;
  start) [ -z "${FAKE_START_FAIL:-}" ] || exit 1 ;;
esac
exit 0
SH
    chmod +x "$FAKEBIN"/*
}

setup() {
    printf '\n\033[1m%s\033[0m\n' "$1"
    unset TMPDIR FAKE_RCLONE_ERR FAKE_RCLONE_ERR_CFG FAKE_RCLONE_ERR_CMD FAKE_RCLONE_VERSION FAKE_KEYSCAN FAKE_KEYGEN_FAIL FAKE_START_FAIL
    W=$(mktemp -d /tmp/growth-dispatch-test.XXXXXX) || exit 2
    case $W in /tmp/growth-dispatch-test.*) ;; *) exit 2 ;; esac
    export FAKEBIN=$W/bin CALLS=$W/calls.log FAKE_REMOTE=$W/remote FAKE_STATE=$W/fake
    export GROWTH_ROOT=$W/opt/growth GROWTH_ETC=$W/etc/growth GROWTH_BACKUP_WORK=$W/var/lib/growth-backup
    export GROWTH_STATE_DIR=$GROWTH_ROOT/shared/state
    unset GROWTH_BACKUP_CONF GROWTH_RCLONE_CONF GROWTH_BACKUP_SSH_DIR RCLONE_CONFIG
    export RCLONE=$FAKEBIN/rclone SSH_KEYGEN=$FAKEBIN/ssh-keygen SSH_KEYSCAN=$FAKEBIN/ssh-keyscan SYSTEMCTL=$FAKEBIN/systemctl
    STATE=$GROWTH_STATE_DIR
    CONF=$GROWTH_ETC/backup.conf
    RCONF=$GROWTH_ETC/backup-rclone.conf
    make_fakes
    mkdir -p "$STATE" "$GROWTH_ETC" "$FAKE_REMOTE" "$FAKE_STATE"
    chmod 1775 "$STATE"
    : >"$CALLS"
    : >"$FAKE_STATE/enabled"
}
teardown() { case ${W:-} in /tmp/growth-dispatch-test.?*) rm -rf "$W" ;; esac; }

# request JSON: deja el pedido como lo haría la app (0600) y corre el despachador.
request() {
    local tmp
    tmp=$(mktemp "$STATE/.tmp.XXXXXX")
    printf '%s' "$1" >"$tmp"
    chmod 0600 "$tmp"
    mv -f "$tmp" "$STATE/backup-request.json"
}
dispatch() { "$DISPATCH" >"$W/out.log" 2>&1; echo $?; }

configure_json() { # configure_json [auth] [con frase] [heartbeats JSON]
    local auth=${1:-key} enc=${2:-si} hb=${3:-"{\"mariadb\":\"$HB_M\",\"clickhouse\":null,\"verify\":\"\"}"} secrets
    secrets=$(jq -n --arg enc "$ENC" --arg pw "$PW" --arg auth "$auth" --arg withenc "$enc" \
        '{encryption_password: (if $withenc == "si" then $enc else null end), password: (if $auth == "password" then $pw else null end)}')
    jq -n --arg auth "$auth" --argjson hb "$hb" --argjson secrets "$secrets" \
        '{id: "bkp_A1b2C3d4e5", action: "configure", requested_by: "usr_01ABC", requested_at: "2026-11-20T10:00:00Z",
          config: {host: "u123456.your-storagebox.de", port: 23, user: "u123456", path: "imagina-growth", auth: $auth,
                   keep_days: 30, heartbeats: $hb}, secrets: $secrets}'
}
# S3 y Google Drive (0.80.0). Los valores son de mentira.
S3_KEY='AKIAEJEMPLO12345WXYZ'
S3_SECRET='secretoS3/de+prueba0123456789abcdefXY'
G_SECRET='GOCSPX-secretoDeLaApp123'
G_ACCESS='ya29.permisoDeEntrada_123456'
G_REFRESH='1//0gPermisoLargo-abcdef_123456'
R2_HOST='0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com'
s3_json() { # s3_json [filtro de jq]: Amazon S3 con claves y frase
    configure_json key | jq --arg k "$S3_KEY" --arg s "$S3_SECRET" '.config = {type: "s3", provider: "aws", bucket: "copias-growth", path: "growth",
        region: "us-east-1", endpoint: null, keep_days: 30, heartbeats: .config.heartbeats}
        | .secrets += {access_key: $k, secret_key: $s}' | jq "${1:-.}"
}
drive_json() { # drive_json [filtro de jq]
    configure_json key | jq '.config = {type: "drive", path: "Imagina Growth – Copias", keep_days: 30, heartbeats: .config.heartbeats}' | jq "${1:-.}"
}
connect_json() { # connect_json [filtro de jq]: el permiso que consiguió el panel
    jq -n --arg s "$G_SECRET" --arg a "$G_ACCESS" --arg r "$G_REFRESH" '{id: "bkp_G1o2o3g4", action: "connect_drive", requested_by: "usr_01ABC",
        config: {client_id: "123456-abc.apps.googleusercontent.com", account: "copias@imagina.test"},
        secrets: {client_secret: $s, access_token: $a, refresh_token: $r, expires_at: "2026-12-22T10:00:00Z"}}' | jq "${1:-.}"
}
no_secrets_in() { # no_secrets_in ARCHIVO…: ni la frase, ni la contraseña, ni las claves, ni los heartbeats, ni lo «obscured»
    local f
    for f in "$@"; do
        [ -e "$f" ] || continue
        if grep -qF -e "$ENC" -e "$PW" -e "HBmariadb12345" -e "HBclickhouse678" -e "OBS" -e "PRIVATE KEY" \
            -e "$S3_KEY" -e "$S3_SECRET" -e "$G_SECRET" -e "$G_ACCESS" -e "$G_REFRESH" "$f"; then return 1; fi
    done
    return 0
}

# ── configure con llave ──────────────────────────────────────────────────────────
setup "Guardar el destino con llave SSH: archivos 0600, llave nueva, prueba y estado sin secretos"
printf '# a mano\nGROWTH_BACKUP_LOCAL_DAYS=5\nCLICKHOUSE_BACKUP_USER=respaldo\nCLICKHOUSE_BACKUP_PASSWORD="con \\"comillas\\" y $dolar"\n' >"$CONF"
chmod 0600 "$CONF"
request "$(configure_json key)"
code=$(dispatch)
check "termina bien" '[ "$code" = 0 ]'
check "el pedido se tomó y no queda copia en la carpeta de trabajo" '[ ! -e "$STATE/backup-request.json" ] && [ ! -e "$GROWTH_BACKUP_WORK/request.json" ]'
check "backup.conf 0600 con el remoto cifrado del panel" '[ "$(mode "$CONF")" = 600 ] && grep -qx "GROWTH_BACKUP_REMOTE=growth-backup:growth" "$CONF" && grep -qx "GROWTH_RCLONE_CONFIG=$RCONF" "$CONF"'
check "destino, retención y heartbeat en backup.conf" 'grep -qx "GROWTH_BACKUP_SFTP_HOST=u123456.your-storagebox.de" "$CONF" && grep -qx "GROWTH_BACKUP_KEEP_DAYS=30" "$CONF" && grep -qx "BETTERSTACK_HEARTBEAT_BACKUP_MARIADB=$HB_M" "$CONF" && grep -qx "BETTERSTACK_HEARTBEAT_BACKUP_VERIFY=" "$CONF"'
check "conserva lo que se puso a mano (días locales y usuario de ClickHouse)" 'grep -qx "GROWTH_BACKUP_LOCAL_DAYS=5" "$CONF" && grep -q "^CLICKHOUSE_BACKUP_USER=\"respaldo\"$" "$CONF"'
# shellcheck source=../../backup/growth-backup-lib.sh
. "$(dirname "$DISPATCH")/growth-backup-lib.sh"
check "lo conservado se lee igual (comillas y \$ escapados)" '[ "$(dotenv_get "$CONF" CLICKHOUSE_BACKUP_PASSWORD)" = "con \"comillas\" y \$dolar" ]'
check "rclone.conf 0600: sftp con la llave, known_hosts y crypt encima de la carpeta" '[ "$(mode "$RCONF")" = 600 ] && grep -qx "key_file = $GROWTH_ETC/backup-ssh/id_ed25519" "$RCONF" && grep -qx "known_hosts_file = $GROWTH_ETC/backup-ssh/known_hosts" "$RCONF" && grep -qx "remote = growth-storagebox:imagina-growth" "$RCONF" && ! grep -q "^pass =" "$RCONF"'
check "la frase de cifrado solo «obscured» (nunca en claro)" 'grep -q "^password = OBS" "$RCONF" && ! grep -qF "$ENC" "$RCONF" "$CONF"'
check "llave SSH generada: carpeta 0700, privada 0600" '[ "$(mode "$GROWTH_ETC/backup-ssh")" = 700 ] && [ "$(mode "$GROWTH_ETC/backup-ssh/id_ed25519")" = 600 ] && [ "$(wc -l <"$FAKE_STATE/keygen-count")" = 1 ]'
check "known_hosts del servidor (puerto 23), 0600" 'grep -q "^\[u123456.your-storagebox.de\]:23 ssh-ed25519" "$GROWTH_ETC/backup-ssh/known_hosts" && [ "$(mode "$GROWTH_ETC/backup-ssh/known_hosts")" = 600 ]'
check "probó la conexión de punta a punta (carpeta, escribir y borrar)" 'called "rclone mkdir growth-backup:growth" && called "rclone rcat growth-backup:growth/.prueba-de-conexion-" && called "rclone deletefile growth-backup:growth/.prueba-de-conexion-" && [ -z "$(ls -A "$FAKE_REMOTE/crypt/growth")" ]'
check "rclone siempre con su configuración 0600" '! grep "^config-mode" "$CALLS" | grep -qv "^config-mode 600"'
check "encendió los horarios de las copias" 'called "systemctl enable --now growth-backup-mariadb.timer growth-backup-clickhouse.timer growth-backup-verify.timer"'
check "estado 0644 y de root (dueño del proceso)" '[ "$(mode "$STATE/backup-status.json")" = 644 ] && [ -O "$STATE/backup-status.json" ]'
check "estado: destino y pedido bien" '[ "$(st .managed)" = true ] && [ "$(st .destination.host)" = u123456.your-storagebox.de ] && [ "$(st .destination.port)" = 23 ] && [ "$(st .destination.auth)" = key ] && [ "$(st .last_request.state)" = succeeded ] && [ "$(st .last_request.id)" = bkp_A1b2C3d4e5 ]'
check "estado: las copias van cifradas con la frase (0.84.0)" '[ "$(st .encrypted)" = true ]'
check "estado: la prueba funcionó y dice el espacio libre" '[ "$(st .last_test.ok)" = true ] && [ "$(st .last_test.free_bytes)" = 1099511626776 ]'
check "estado: de los secretos y heartbeats solo si están" '[ "$(st .secrets.encryption)" = true ] && [ "$(st .secrets.password)" = false ] && [ "$(st .heartbeats.mariadb)" = true ] && [ "$(st .heartbeats.clickhouse)" = false ] && [ "$(st .timers_enabled)" = true ]'
check "estado: la llave pública y las huellas (nunca la privada)" '[ "$(st ".ssh_key.public | startswith(\"ssh-ed25519 \")")" = true ] && [ "$(st .ssh_key.fingerprint)" != null ] && [ "$(st .host_key.fingerprint)" != null ]'
check "ningún secreto en el estado, en la carpeta de trabajo ni en la salida" 'no_secrets_in "$STATE"/* "$GROWTH_BACKUP_WORK"/* "$W/out.log"'
check "ningún secreto en la línea de comandos de nadie" 'no_secrets_in "$CALLS"'
PUB1=$(cat "$GROWTH_ETC/backup-ssh/id_ed25519.pub")

# Otra vez: la llave no se regenera; null conserva el heartbeat, "" lo quita, sin frase se conserva la anterior.
OBS1=$(grep '^password' "$RCONF")
request "$(configure_json key no '{"mariadb":null,"clickhouse":"'"$HB_C"'","verify":null}')"
code=$(dispatch)
check "segunda vez: bien" '[ "$code" = 0 ] && [ "$(st .last_request.state)" = succeeded ]'
check "la llave no se regenera" '[ "$(wc -l <"$FAKE_STATE/keygen-count")" = 1 ] && [ "$(cat "$GROWTH_ETC/backup-ssh/id_ed25519.pub")" = "$PUB1" ]'
check "sin frase nueva se conserva la de antes" '[ "$(grep "^password" "$RCONF")" = "$OBS1" ]'
check "null conserva el heartbeat; uno nuevo se agrega" 'grep -qx "BETTERSTACK_HEARTBEAT_BACKUP_MARIADB=$HB_M" "$CONF" && grep -qx "BETTERSTACK_HEARTBEAT_BACKUP_CLICKHOUSE=$HB_C" "$CONF"'
request "$(configure_json key no '{"mariadb":"","clickhouse":null,"verify":null}')"
dispatch >/dev/null
check "\"\" quita el heartbeat" 'grep -qx "BETTERSTACK_HEARTBEAT_BACKUP_MARIADB=" "$CONF" && [ "$(st .heartbeats.mariadb)" = false ] && [ "$(st .heartbeats.clickhouse)" = true ]'
teardown

# ── configure con contraseña ────────────────────────────────────────────────────
setup "Guardar con contraseña: queda solo del lado de root"
request "$(configure_json password)"
code=$(dispatch)
check "termina bien" '[ "$code" = 0 ] && [ "$(st .last_request.state)" = succeeded ]'
check "rclone.conf con la contraseña «obscured» y sin llave" 'grep -q "^pass = OBS" "$RCONF" && ! grep -q "^key_file" "$RCONF" && [ "$(st .secrets.password)" = true ] && [ "$(st .destination.auth)" = password ]'
check "la contraseña nunca en claro: ni en archivos, ni en el estado, ni en llamadas" 'no_secrets_in "$STATE"/* "$CALLS" "$W/out.log" && ! grep -qF "$PW" "$CONF" "$RCONF"'
check "sin llave SSH si no se usa" '[ ! -e "$GROWTH_ETC/backup-ssh/id_ed25519" ]'
OBS_PASS=$(grep '^pass =' "$RCONF")
request "$(configure_json password no | jq '.secrets.password = null')"
dispatch >/dev/null
check "sin contraseña nueva se conserva la guardada" '[ "$(grep "^pass =" "$RCONF")" = "$OBS_PASS" ] && [ "$(st .last_request.state)" = succeeded ]'
teardown

setup "Faltan secretos la primera vez: no se guarda nada"
request "$(configure_json key no)"
dispatch >/dev/null
check "sin frase de cifrado: falla y lo dice" '[ "$(st .last_request.state)" = failed ] && [ "$(st .last_request.code)" = encryption_required ]'
check "no escribió backup.conf ni rclone.conf" '[ ! -e "$CONF" ] && [ ! -e "$RCONF" ]'
request "$(configure_json password | jq '.secrets.password = null')"
dispatch >/dev/null
check "con contraseña pero sin ella: password_required" '[ "$(st .last_request.code)" = password_required ] && [ ! -e "$CONF" ]'
teardown

# ── Pedidos inválidos ────────────────────────────────────────────────────────────
INVALID=(
    'host|.config.host = "u1.example.com; rm -rf /"|invalid_host'
    'host con opción|.config.host = "-oProxyCommand=id"|invalid_host'
    'host con espacio|.config.host = "u1 .example.com"|invalid_host'
    'puerto 0|.config.port = 0|invalid_port'
    'puerto 70000|.config.port = 70000|invalid_port'
    'puerto como texto|.config.port = "23"|invalid_port'
    'usuario con $()|.config.user = "u1$(id)"|invalid_user'
    'carpeta ..|.config.path = "../etc"|invalid_path'
    'carpeta absoluta|.config.path = "/etc/growth"|invalid_path'
    'carpeta .ssh|.config.path = ".ssh"|invalid_path'
    'carpeta con salto de línea|.config.path = "a\nb"|invalid_request'
    'días 0|.config.keep_days = 0|invalid_keep_days'
    'días 400|.config.keep_days = 400|invalid_keep_days'
    'forma de entrar|.config.auth = "agent"|invalid_auth'
    'heartbeat http|.config.heartbeats.mariadb = "http://uptime.betterstack.com/api/v1/heartbeat/abcdefgh12"|invalid_heartbeat'
    'heartbeat de otro sitio|.config.heartbeats.mariadb = "https://evil.example/api/v1/heartbeat/abcdefgh12"|invalid_heartbeat'
    'heartbeat como número|.config.heartbeats.verify = 5|invalid_heartbeat'
    'contraseña con salto de línea|.secrets.encryption_password = "frase larga\npass = x"|invalid_encryption'
    'frase corta|.secrets.encryption_password = "corta"|invalid_encryption'
    'tipo desconocido|.config.type = "ftp"|invalid_type'
    'tipo que no es texto|.config.type = 3|invalid_type'
    'acción desconocida|.action = "rm"|invalid_request'
    'id inválido|.id = "../../etc/passwd"|invalid_request'
    'solicitante inválido|.requested_by = "usr_1 $(id)"|invalid_request'
)
for row in "${INVALID[@]}"; do
    IFS='|' read -r label filter want <<<"$row"
    setup "Pedido inválido: $label"
    request "$(configure_json key | jq "$filter")"
    code=$(dispatch)
    check "termina sin error del servicio" '[ "$code" = 0 ]'
    check "rechazado con $want" '[ "$(st .last_request.state)" = failed ] && [ "$(st .last_request.code)" = "$want" ]'
    check "no tocó la configuración ni llamó a nada" '[ ! -e "$CONF" ] && [ ! -e "$RCONF" ] && ! called "rclone mkdir" && ! called "ssh-keyscan"'
    check "el pedido se descartó" '[ ! -e "$STATE/backup-request.json" ] && [ ! -e "$GROWTH_BACKUP_WORK/request.json" ]'
    teardown
done

for raw in 'no es json' '["configure"]' "$(head -c 40000 /dev/zero | tr '\0' 'x')"; do
    setup "Pedido inválido: ${raw:0:20}"
    request "$raw"
    dispatch >/dev/null
    check "rechazado" '[ "$(st .last_request.state)" = failed ] && [ "$(st .last_request.code)" = invalid_request ] && [ ! -e "$CONF" ]'
    teardown
done

setup "Un symlink como pedido no se sigue"
echo '{"id":"bkp_A1b2C3d4e5","action":"refresh","requested_by":"usr_1","secreto":"NO-DEBE-SALIR"}' >"$W/secreto.json"
ln -s "$W/secreto.json" "$STATE/backup-request.json"
dispatch >/dev/null
check "rechazado" '[ "$(st .last_request.code)" = invalid_request ]'
check "el archivo apuntado sigue igual y no se filtró" '[ -f "$W/secreto.json" ] && grep -q NO-DEBE-SALIR "$W/secreto.json" && ! grep -rq NO-DEBE-SALIR "$STATE" "$GROWTH_BACKUP_WORK"'
check "no quedó nada en la carpeta de trabajo" '[ ! -e "$GROWTH_BACKUP_WORK/request.json" ] && [ ! -L "$GROWTH_BACKUP_WORK/request.json" ]'
teardown

setup "Una carpeta o un FIFO como pedido se rechazan"
mkdir "$STATE/backup-request.json"
dispatch >/dev/null
check "carpeta: rechazada" '[ "$(st .last_request.code)" = invalid_request ] && [ ! -e "$STATE/backup-request.json" ]'
mkfifo "$STATE/backup-request.json"
timeout 10 "$DISPATCH" >/dev/null 2>&1
check "FIFO: rechazado sin quedarse esperando" '[ $? -ne 124 ] && [ "$(st .last_request.code)" = invalid_request ]'
teardown

setup "El estado como symlink no se sigue"
echo intacto >"$W/victima"
ln -s "$W/victima" "$STATE/backup-status.json"
request '{"id":"bkp_A1b2C3d4e5","action":"refresh","requested_by":"usr_1"}'
dispatch >/dev/null
check "el archivo apuntado no cambió" '[ "$(cat "$W/victima")" = intacto ]'
check "el estado quedó en su lugar, como archivo" '[ ! -L "$STATE/backup-status.json" ] && [ "$(st .last_request.state)" = succeeded ]'
teardown

# ── Probar la conexión ───────────────────────────────────────────────────────────
setup "Probar la conexión: bien, y los errores en palabras"
request '{"id":"bkp_T1e2s3t4","action":"test","requested_by":"usr_1"}'
dispatch >/dev/null
check "sin destino: lo dice" '[ "$(st .last_request.code)" = not_configured ]'
request "$(configure_json key)"
dispatch >/dev/null
request '{"id":"bkp_T1e2s3t4","action":"test","requested_by":"usr_1"}'
dispatch >/dev/null
check "funciona" '[ "$(st .last_request.state)" = succeeded ] && [ "$(st .last_test.ok)" = true ]'
for row in 'ssh: handshake failed: ssh: unable to authenticate, attempted methods [none publickey]|auth_failed|llave' \
    'dial tcp 1.2.3.4:23: connect: connection refused|connection_refused|puerto 23' \
    'dial tcp: lookup u123456.your-storagebox.de: no such host|host_not_found|No se encontró' \
    'ssh: handshake failed: knownhosts: key mismatch|host_key_changed|identidad' \
    'dial tcp 1.2.3.4:23: i/o timeout|timeout|no respondió' \
    'sftp: "permission denied" (SSH_FX_PERMISSION_DENIED)|permission_denied|escribir'; do
    IFS='|' read -r err want words <<<"$row"
    export FAKE_RCLONE_ERR=$err
    request '{"id":"bkp_T1e2s3t4","action":"test","requested_by":"usr_1"}'
    dispatch >/dev/null
    check "«${err:0:40}…» → $want" '[ "$(st .last_request.state)" = failed ] && [ "$(st .last_test.ok)" = false ] && [ "$(st .last_test.code)" = "$want" ] && st .last_test.message | grep -q "$words"'
done
unset FAKE_RCLONE_ERR
teardown

setup "Guardar con un servidor que no responde: se guarda y la prueba lo explica"
export FAKE_KEYSCAN=refused
request "$(configure_json key)"
dispatch >/dev/null
check "guardado" '[ "$(st .last_request.state)" = succeeded ] && [ -f "$CONF" ]'
check "la prueba dice que rechazó la conexión" '[ "$(st .last_test.ok)" = false ] && [ "$(st .last_test.code)" = connection_refused ]'
check "sin known_hosts a medias" '[ ! -s "$GROWTH_ETC/backup-ssh/known_hosts" ] && ! called "rclone mkdir"'
export FAKE_KEYSCAN=silent
request '{"id":"bkp_T1e2s3t4","action":"test","requested_by":"usr_1"}'
dispatch >/dev/null
check "sin respuesta: no respondió a tiempo" '[ "$(st .last_test.code)" = timeout ]'
unset FAKE_KEYSCAN
request '{"id":"bkp_T1e2s3t4","action":"test","requested_by":"usr_1"}'
dispatch >/dev/null
check "cuando vuelve a responder, la prueba anota su identidad y funciona" '[ -s "$GROWTH_ETC/backup-ssh/known_hosts" ] && [ "$(st .last_test.ok)" = true ]'
teardown

# ── Copia ahora ──────────────────────────────────────────────────────────────────
setup "Hacer una copia ahora"
request '{"id":"bkp_R1u2n3n4","action":"backup_now","requested_by":"usr_1"}'
dispatch >/dev/null
check "sin destino: lo dice y no arranca nada" '[ "$(st .last_request.code)" = not_configured ] && ! called "systemctl start"'
request "$(configure_json key)"
dispatch >/dev/null
request '{"id":"bkp_R1u2n3n4","action":"backup_now","requested_by":"usr_1"}'
dispatch >/dev/null
check "arranca las dos copias sin esperar" 'called "systemctl start --no-block growth-backup-mariadb.service growth-backup-clickhouse.service" && [ "$(st .last_request.state)" = succeeded ]'
check "las deja «en cola» para el panel (0644)" '[ "$(jq -r .state "$STATE/backup-job-mariadb.json")" = queued ] && [ "$(jq -r .state "$STATE/backup-job-clickhouse.json")" = queued ] && [ "$(mode "$STATE/backup-job-mariadb.json")" = 644 ]'
: >"$CALLS"
echo activating >"$FAKE_STATE/active-growth-backup-mariadb.service"
request '{"id":"bkp_R1u2n3n4","action":"backup_now","requested_by":"usr_1"}'
dispatch >/dev/null
check "con una copia en curso: no arranca otra" '[ "$(st .last_request.code)" = already_running ] && ! called "systemctl start"'
teardown

# ── Qué copias hay (0.97.0) ─────────────────────────────────────────────────────
setup "La lista de copias para restaurar"
request '{"id":"bkp_C1o2p3i4","action":"list_copies","requested_by":"usr_1"}'
dispatch >/dev/null
check "sin destino: lo dice" '[ "$(st .last_request.code)" = not_configured ] && [ ! -e "$STATE/backup-copies.json" ]'
request "$(configure_json key)"
dispatch >/dev/null
check "al conectar el destino, la lista ya queda publicada" '[ "$(jq -c "[.copies, .error]" "$STATE/backup-copies.json")" = "[[],null]" ]'
request '{"id":"bkp_C1o2p3i4","action":"list_copies","requested_by":"usr_1"}'
dispatch >/dev/null
check "la actualiza y lo dice" '[ "$(st .last_request.state)" = succeeded ] && [ "$(st .last_request.action)" = list_copies ] && [ "$(mode "$STATE/backup-copies.json")" = 644 ]'
request '{"id":"bkp_C1o2p3i4","action":"list_copies","requested_by":"usr_1"}'
FAKE_RCLONE_ERR="ssh: handshake failed: unable to authenticate" FAKE_RCLONE_ERR_CMD=lsjson dispatch >/dev/null
check "si el destino no contesta, el pedido falla con el motivo" '[ "$(st .last_request.state)" = failed ] && [ "$(st .last_request.code)" != null ] && [ "$(jq -r .error.code "$STATE/backup-copies.json")" = "$(st .last_request.code)" ]'
teardown

# ── Instalar la llave con la contraseña ──────────────────────────────────────────
setup "Instalar la llave en el Storage Box con su contraseña (que no se guarda)"
request "$(configure_json key)"
dispatch >/dev/null
mkdir -p "$FAKE_REMOTE/sftp/.ssh"
echo "ssh-rsa AAAAotra otra@pc" >"$FAKE_REMOTE/sftp/.ssh/authorized_keys"
install_req=$(jq -n --arg pw "$PW" '{id: "bkp_K1e2y3s4", action: "install_key", requested_by: "usr_1", secrets: {password: $pw}}')
request "$install_req"
dispatch >/dev/null
check "instalada y probada con la llave" '[ "$(st .last_request.state)" = succeeded ] && [ "$(st .last_test.ok)" = true ]'
check "authorized_keys conserva las otras llaves y suma la nueva" 'grep -qx "ssh-rsa AAAAotra otra@pc" "$FAKE_REMOTE/sftp/.ssh/authorized_keys" && grep -qxF "$(cat "$GROWTH_ETC/backup-ssh/id_ed25519.pub")" "$FAKE_REMOTE/sftp/.ssh/authorized_keys"'
check "la configuración de un solo uso con la contraseña se borró" '[ -z "$(find "$GROWTH_BACKUP_WORK" -name ".install.*")" ] && ! grep -q "^pass =" "$RCONF"'
check "la contraseña no quedó en ningún lado" 'no_secrets_in "$STATE"/* "$CALLS" "$W/out.log" "$GROWTH_BACKUP_WORK"/* && ! grep -qF "$PW" "$CONF" "$RCONF"'
request "$install_req"
dispatch >/dev/null
check "otra vez: no la duplica" '[ "$(grep -c "AAAAC3NzaC1lZDI1NTE5AAAAIFalsa" "$FAKE_REMOTE/sftp/.ssh/authorized_keys")" = 1 ]'
export FAKE_RCLONE_ERR='ssh: handshake failed: ssh: unable to authenticate' FAKE_RCLONE_ERR_CFG=install
request "$install_req"
dispatch >/dev/null
check "contraseña equivocada: lo dice" '[ "$(st .last_request.state)" = failed ] && [ "$(st .last_request.code)" = auth_failed ] && st .last_request.message | grep -q "contraseña"'
unset FAKE_RCLONE_ERR FAKE_RCLONE_ERR_CFG
request '{"id":"bkp_K1e2y3s4","action":"install_key","requested_by":"usr_1","secrets":{}}'
dispatch >/dev/null
check "sin contraseña: password_required" '[ "$(st .last_request.code)" = password_required ]'
teardown

# ── Errores inesperados, candado y varios pedidos ────────────────────────────────
setup "Un error inesperado deja el pedido como fallido"
export FAKE_KEYGEN_FAIL=1
request "$(configure_json key)"
code=$(dispatch)
check "el servicio termina con error" '[ "$code" != 0 ]'
check "el panel ve el pedido fallido, en palabras" '[ "$(st .last_request.state)" = failed ] && [ "$(st .last_request.code)" = internal ] && [ ! -e "$GROWTH_BACKUP_WORK/request.json" ]'
teardown

setup "Con el candado tomado no hace nada; después atiende los pedidos en orden"
mkdir -p "$GROWTH_BACKUP_WORK"
request '{"id":"bkp_L1o2c3k4","action":"refresh","requested_by":"usr_1"}'
flock "$GROWTH_BACKUP_WORK/dispatch.lock" sleep 3 &
sleep 0.5
code=$(dispatch)
check "con el candado: sale bien sin tocar el pedido" '[ "$code" = 0 ] && [ -e "$STATE/backup-request.json" ]'
wait
dispatch >/dev/null
check "sin candado: lo atiende" '[ ! -e "$STATE/backup-request.json" ] && [ "$(st .last_request.id)" = bkp_L1o2c3k4 ] && [ "$(st .last_request.action)" = refresh ]'
teardown

setup "Configuración a mano: solo cuenta si su remoto existe en rclone"
printf 'GROWTH_BACKUP_REMOTE=storagebox-crypt:growth\nGROWTH_BACKUP_LOCAL_DAYS=3\n' >"$CONF"
"$DISPATCH" >/dev/null 2>&1
check "la plantilla vieja (remoto de ejemplo que no existe) no cuenta como configurada" '[ "$(st .configured)" = false ] && [ "$(st .manual_remote)" = null ]'
request '{"id":"bkp_M1a2n3u4","action":"backup_now","requested_by":"usr_1"}'
dispatch >/dev/null
check "y no lanza copias" '[ "$(st .last_request.code)" = not_configured ] && ! called "systemctl start"'
printf 'storagebox:\nstoragebox-crypt:\n' >"$FAKE_STATE/remotes"
"$DISPATCH" >/dev/null 2>&1
check "con el remoto en rclone: configurada a mano, sin destino del panel" '[ "$(st .configured)" = true ] && [ "$(st .managed)" = false ] && [ "$(st .manual_remote)" = storagebox-crypt:growth ] && [ "$(st .destination)" = null ]'
# ¿Va cifrado? (0.84.0): de eso depende que las llaves de los datos viajen con las copias.
check "a mano y sin poder comprobar el cifrado: dice que no va cifrado" '[ "$(st .encrypted)" = false ]'
printf '[storagebox-crypt]\ntype = crypt\nremote = storagebox:copias\npassword = OBSx\n' >"$FAKE_STATE/rclone.conf"
dispatch >/dev/null
check "a mano sobre un remoto crypt: va cifrado" '[ "$(st .encrypted)" = true ] && no_secrets_in "$STATE/backup-status.json"'
printf '[storagebox-crypt]\ntype = sftp\nhost = caja.test\n' >"$FAKE_STATE/rclone.conf"
dispatch >/dev/null
check "a mano sobre un remoto sin cifrar: no" '[ "$(st .encrypted)" = false ]'
request '{"id":"bkp_M1a2n3u4","action":"test","requested_by":"usr_1"}'
dispatch >/dev/null
check "la prueba usa ese remoto tal cual, con la configuración de rclone de root" 'called "rclone mkdir storagebox-crypt:growth" && ! grep -q "^config-mode" "$CALLS" && [ "$(st .last_test.ok)" = true ]'
request "$(configure_json key)"
dispatch >/dev/null
check "guardar desde el panel la reemplaza y conserva los días locales" '[ "$(st .managed)" = true ] && grep -qx "GROWTH_BACKUP_REMOTE=growth-backup:growth" "$CONF" && grep -qx "GROWTH_BACKUP_LOCAL_DAYS=3" "$CONF"'
teardown

setup "Sin ssh-keyscan en el servidor: lo dice en palabras"
export SSH_KEYSCAN=$W/no-existe/ssh-keyscan
request "$(configure_json key)"
dispatch >/dev/null
check "missing_tool con el nombre del programa" '[ "$(st .last_request.code)" = missing_tool ] && st .last_request.message | grep -q "ssh-keyscan" && [ ! -e "$CONF" ]'
teardown

# ── S3 y compatibles (0.80.0) ────────────────────────────────────────────────────
setup "Pedido sin tipo: SFTP, como antes de la 0.80.0"
request "$(configure_json key)"
dispatch >/dev/null
check "queda como SFTP en la configuración y en el estado" 'grep -qx "GROWTH_BACKUP_TYPE=sftp" "$CONF" && [ "$(st .destination.type)" = sftp ] && [ "$(st .destination | jq -r keys_unsorted[0])" = type ]'
# Una configuración escrita por la versión anterior no trae el tipo: sigue siendo SFTP del panel.
sed -i '/^GROWTH_BACKUP_TYPE=/d' "$CONF"
"$DISPATCH" >/dev/null 2>&1
check "backup.conf sin tipo (de una versión anterior): sigue configurado" '[ "$(st .managed)" = true ] && [ "$(st .destination.type)" = sftp ] && [ "$(st .destination.host)" = u123456.your-storagebox.de ]'
teardown

setup "Amazon S3: configuración, prueba y estado sin secretos"
request "$(s3_json)"
code=$(dispatch)
check "termina bien" '[ "$code" = 0 ] && [ "$(st .last_request.state)" = succeeded ] && [ "$(st .last_test.ok)" = true ]'
check "rclone.conf 0600: s3 privado, sin crear el bucket, y crypt encima de la carpeta" '[ "$(mode "$RCONF")" = 600 ] && grep -qx "type = s3" "$RCONF" && grep -qx "provider = AWS" "$RCONF" && grep -qx "region = us-east-1" "$RCONF" && grep -qx "acl = private" "$RCONF" && grep -qx "no_check_bucket = true" "$RCONF" && ! grep -q "^endpoint" "$RCONF" && grep -qx "remote = growth-s3:copias-growth/growth" "$RCONF"'
check "backup.conf 0600: el mismo remoto cifrado de siempre, con el tipo y sin claves" '[ "$(mode "$CONF")" = 600 ] && grep -qx "GROWTH_BACKUP_REMOTE=growth-backup:growth" "$CONF" && grep -qx "GROWTH_BACKUP_TYPE=s3" "$CONF" && grep -qx "GROWTH_BACKUP_S3_BUCKET=copias-growth" "$CONF" && ! grep -q SFTP "$CONF" && ! grep -qF -e "$S3_KEY" -e "$S3_SECRET" "$CONF"'
check "la prueba escribe, lista, lee y borra" 'called "rclone rcat growth-backup:growth/.prueba-de-conexion-" && called "rclone lsf growth-backup:growth" && called "rclone cat growth-backup:growth/.prueba-de-conexion-" && called "rclone deletefile growth-backup:growth/.prueba-de-conexion-" && [ -z "$(ls -A "$FAKE_REMOTE/crypt/growth")" ]'
check "sin llave SSH ni known_hosts, y sin preguntar el espacio (S3 no lo dice)" '[ ! -e "$GROWTH_ETC/backup-ssh/id_ed25519" ] && ! called ssh-keyscan && ! called "rclone about" && [ "$(st .last_test.free_bytes)" = null ]'
check "estado: destino, y de la clave solo el final" '[ "$(st ".destination | [.type,.provider,.bucket,.path,.region,.endpoint,.access_key_hint,.keep_days] | map(tostring) | join(\" \")")" = "s3 aws copias-growth growth us-east-1 null WXYZ 30" ] && [ "$(st .secrets.s3)" = true ] && [ "$(st .drive)" = null ]'
check "ningún secreto en el estado, la carpeta de trabajo, la salida ni las llamadas" 'no_secrets_in "$STATE"/* "$GROWTH_BACKUP_WORK"/* "$W/out.log" "$CALLS"'
request "$(s3_json '.secrets = {} | .config.keep_days = 15')"
dispatch >/dev/null
check "sin claves nuevas se conservan las guardadas (mismo servicio)" '[ "$(st .last_request.state)" = succeeded ] && grep -qxF "access_key_id = $S3_KEY" "$RCONF" && grep -qxF "secret_access_key = $S3_SECRET" "$RCONF" && grep -q "^password = OBS" "$RCONF" && [ "$(st .destination.keep_days)" = 15 ]'
BEFORE=$(cat "$RCONF")
request "$(s3_json '.secrets = {} | .config += {provider: "r2", endpoint: "'"$R2_HOST"'"}')"
dispatch >/dev/null
check "otro servicio pide sus claves y no toca lo guardado" '[ "$(st .last_request.code)" = s3_keys_required ] && [ "$(cat "$RCONF")" = "$BEFORE" ] && [ "$(st .destination.provider)" = aws ]'
teardown

setup "Cada servicio de S3 con el nombre que conoce la versión de rclone"
s3_case() { # s3_case SERVICIO DIRECCIÓN REGIÓN VERSIÓN NOMBRE LÍNEA_DE_REGIÓN
    local svc=$1 host=$2 name=$5 region_line=$6
    export FAKE_RCLONE_VERSION=$4
    request "$(s3_json ".config += {provider: \"$1\", endpoint: \"$2\", region: $3}")"
    dispatch >/dev/null
    check "$1 con rclone $4: provider = $5" '[ "$(st .last_request.state)" = succeeded ] && grep -qx "provider = $name" "$RCONF" && grep -qxF "endpoint = https://$host" "$RCONF" && [ "$(grep "^region" "$RCONF")" = "$region_line" ] && [ "$(st .destination.provider)" = "$svc" ]'
}
s3_case r2 "$R2_HOST" null 1.60.1-DEV Cloudflare 'region = auto'
s3_case r2 "${R2_HOST/.r2/.eu.r2}" null 1.58.0 Other 'region = auto'
s3_case b2 s3.us-east-005.backblazeb2.com '"us-east-005"' 1.72.0 Other 'region = us-east-005'
s3_case wasabi s3.us-east-1.wasabisys.com '"us-east-1"' 1.60.1-DEV Wasabi 'region = us-east-1'
s3_case spaces nyc3.digitaloceanspaces.com '"nyc3"' 1.60.1-DEV DigitalOcean ''
s3_case hetzner nbg1.your-objectstorage.com '"nbg1"' 1.60.1-DEV Other 'region = nbg1'
s3_case hetzner nbg1.your-objectstorage.com '"nbg1"' 1.72.0 Hetzner 'region = nbg1'
s3_case gcs storage.googleapis.com null 1.60.1-DEV Other ''
s3_case gcs storage.googleapis.com null 1.63.1 GCS ''
s3_case other minio.empresa.com.co '"us-east-1"' 1.60.1-DEV Other 'region = us-east-1'
teardown

S3_INVALID=(
    'servicio desconocido|.config.provider = "dropbox"|invalid_provider'
    'bucket con barra|.config.bucket = "copias/otra"|invalid_bucket'
    'bucket con ..|.config.bucket = "copias..growth"|invalid_bucket'
    'bucket que no es texto|.config.bucket = ["a"]|invalid_bucket'
    'bucket con salto de línea|.config.bucket = "copias\n[otra]"|invalid_request'
    'carpeta ..|.config.path = "../otra"|invalid_path'
    'región con espacios|.config.region = "us east"|invalid_region'
    'región con salto de línea|.config.region = "us-east-1\nacl = public-read"|invalid_request'
    'sin región|.config.region = null|invalid_region'
    'Amazon con dirección|.config.endpoint = "s3.amazonaws.com"|invalid_endpoint'
    'otro sin dirección|.config += {provider: "other", endpoint: null}|invalid_endpoint'
    'dirección con https|.config += {provider: "other", endpoint: "https://s3.ejemplo.com"}|invalid_endpoint'
    'dirección con puerto|.config += {provider: "other", endpoint: "s3.ejemplo.com:9000"}|invalid_endpoint'
    'dirección con carpeta|.config += {provider: "other", endpoint: "s3.ejemplo.com/a"}|invalid_endpoint'
    'dirección con corchetes|.config += {provider: "other", endpoint: "[::1]"}|invalid_endpoint'
    'dirección con salto de línea|.config += {provider: "other", endpoint: "s3.ejemplo.com\n[growth-backup]"}|invalid_request'
    'IP privada|.config += {provider: "other", endpoint: "10.0.0.5"}|invalid_endpoint'
    'IP pública|.config += {provider: "other", endpoint: "8.8.8.8"}|invalid_endpoint'
    'IP en hexadecimal|.config += {provider: "other", endpoint: "0x7f.0.0.0x1"}|invalid_endpoint'
    'localhost|.config += {provider: "other", endpoint: "localhost"}|invalid_endpoint'
    'subdominio de localhost|.config += {provider: "other", endpoint: "s3.localhost"}|invalid_endpoint'
    'nombre interno|.config += {provider: "other", endpoint: "metadata.google.internal"}|invalid_endpoint'
    'R2 con dirección de otro|.config += {provider: "r2", endpoint: "s3.ejemplo.com"}|invalid_endpoint'
    'Backblaze con dirección parecida|.config += {provider: "b2", endpoint: "s3.us-east-005.backblazeb2.com.ejemplo.com"}|invalid_endpoint'
    'clave con salto de línea|.secrets.access_key = "AKIA1234\nendpoint = https://malo.example"|invalid_s3_keys'
    'clave secreta con espacios|.secrets.secret_key = "con espacios adentro"|invalid_s3_keys'
    'solo la clave de acceso|.secrets.secret_key = null|s3_keys_required'
    'sin claves|.secrets.access_key = null \| .secrets.secret_key = null|s3_keys_required'
    'sin frase de cifrado|.secrets.encryption_password = null|encryption_required'
    'días 0|.config.keep_days = 0|invalid_keep_days'
)
setup "Pedidos inválidos de S3: no se guarda nada"
for row in "${S3_INVALID[@]}"; do
    label=${row%%|*} want=${row##*|}
    filter=${row#*|} filter=${filter%|*} filter=${filter//\\|/|}
    request "$(s3_json "$filter")"
    code=$(dispatch)
    check "$label → $want" '[ "$code" = 0 ] && [ "$(st .last_request.state)" = failed ] && [ "$(st .last_request.code)" = "$want" ] && [ ! -e "$CONF" ] && [ ! -e "$RCONF" ] && ! called "rclone rcat" && no_secrets_in "$W/out.log" "$STATE"/*'
done
teardown

setup "S3: los errores de la prueba, en palabras y con el nombre del servicio"
request "$(s3_json)"
dispatch >/dev/null
s3_error() { # s3_error COMANDO ERROR CÓDIGO PALABRAS
    local want=$3 words=$4
    export FAKE_RCLONE_ERR_CMD=$1 FAKE_RCLONE_ERR=$2
    request '{"id":"bkp_T1e2s3t4","action":"test","requested_by":"usr_1"}'
    dispatch >/dev/null
    check "$1: «${2:0:45}…» → $3" '[ "$(st .last_request.state)" = failed ] && [ "$(st .last_test.ok)" = false ] && [ "$(st .last_test.code)" = "$want" ] && st .last_test.message | grep -qF -- "$words" && ! st .last_test.message | grep -q "Storage Box"'
}
s3_error rcat 'InvalidAccessKeyId: The AWS Access Key Id you provided does not exist in our records.' s3_key_invalid 'Amazon S3 no reconoce la clave de acceso'
s3_error rcat 'SignatureDoesNotMatch: The request signature we calculated does not match the signature you provided.' s3_secret_invalid 'clave secreta no corresponde'
s3_error rcat 'NoSuchBucket: The specified bucket does not exist' bucket_not_found 'No existe el bucket «copias-growth» en Amazon S3'
s3_error rcat 'AccessDenied: Access Denied status code: 403' permission_denied 'no tiene permiso para guardar'
s3_error cat 'AccessDenied: Access Denied status code: 403' read_denied 'no ver ni leer'
s3_error lsf 'AccessDenied: Access Denied status code: 403' read_denied 'no ver ni leer'
s3_error deletefile 'AccessDenied: Access Denied status code: 403' delete_denied 'pero no borrar'
s3_error rcat "AuthorizationHeaderMalformed: The authorization header is malformed; the region 'us-east-1' is wrong; expecting 'us-west-2'" region_wrong 'no está en la región «us-east-1»'
s3_error rcat 'PermanentRedirect: The bucket you are attempting to access must be addressed using the specified endpoint.' region_wrong 'Cambia la región'
s3_error rcat 'RequestTimeTooSkewed: The difference between the request time and the current time is too large.' clock_skew 'reloj de este servidor'
s3_error rcat 'RequestError: send request failed caused by: dial tcp: lookup s3.us-east-9.amazonaws.com: no such host' host_not_found 'No existe la región «us-east-1»'
s3_error rcat 'dial tcp 1.2.3.4:443: i/o timeout' timeout 'Amazon S3 no respondió a tiempo'
s3_error rcat "algo raro con $S3_SECRET adentro" unknown 'No se pudo conectar con Amazon S3'
check "el error desconocido no muestra cadenas largas (podrían ser una clave)" 'no_secrets_in "$STATE"/* && st .last_test.message | grep -q "algo raro con"'
unset FAKE_RCLONE_ERR FAKE_RCLONE_ERR_CMD
teardown

setup "Google Cloud Storage con un rclone viejo: guarda pero no puede leer, y lo dice"
export FAKE_RCLONE_ERR_CMD=cat FAKE_RCLONE_ERR='SignatureDoesNotMatch: The request signature we calculated does not match'
request "$(s3_json '.config += {provider: "gcs", endpoint: "storage.googleapis.com", region: null}')"
dispatch >/dev/null
check "gcs_rclone_old, con la versión que hace falta" '[ "$(st .last_test.code)" = gcs_rclone_old ] && st .last_test.message | grep -q "1.63"'
check "no deja el archivo de prueba" 'called "rclone deletefile growth-backup:growth/.prueba-de-conexion-"'
teardown

setup "S3 sin las herramientas de SSH: no hacen falta"
export SSH_KEYSCAN=$W/no-existe/ssh-keyscan
request "$(s3_json)"
dispatch >/dev/null
check "guardado y probado" '[ "$(st .last_request.state)" = succeeded ] && [ "$(st .last_test.ok)" = true ]'
teardown

# ── Google Drive (0.80.0) ────────────────────────────────────────────────────────
setup "Google Drive: conectar la cuenta y guardar el destino"
request "$(drive_json)"
dispatch >/dev/null
check "sin cuenta conectada: lo dice y no guarda" '[ "$(st .last_request.code)" = drive_not_connected ] && [ ! -e "$CONF" ]'
request "$(connect_json)"
code=$(dispatch)
check "la cuenta queda conectada" '[ "$code" = 0 ] && [ "$(st .last_request.state)" = succeeded ] && [ "$(st .drive.account)" = copias@imagina.test ] && [ "$(st .drive.connected_at)" != null ]'
check "todavía no hay destino: conectar no cambia a dónde van las copias" '[ "$(st .configured)" = false ] && [ ! -e "$CONF" ]'
check "rclone.conf 0600: solo ve lo que crea y no usa la papelera" '[ "$(mode "$RCONF")" = 600 ] && grep -qx "type = drive" "$RCONF" && grep -qx "scope = drive.file" "$RCONF" && grep -qx "use_trash = false" "$RCONF" && grep -qx "client_id = 123456-abc.apps.googleusercontent.com" "$RCONF" && grep -qxF "client_secret = $G_SECRET" "$RCONF"'
check "el permiso con la forma que espera rclone" '[ "$(sed -n "s/^token = //p" "$RCONF" | jq -r "[.access_token,.token_type,.refresh_token,.expiry] | join(\" \")")" = "$G_ACCESS Bearer $G_REFRESH 2026-12-22T10:00:00Z" ]'
check "comprobó que Google responde" 'called "rclone lsf growth-drive:"'
check "ningún secreto en el estado, la carpeta de trabajo, la salida ni las llamadas" 'no_secrets_in "$STATE"/* "$GROWTH_BACKUP_WORK"/* "$W/out.log" "$CALLS"'
request "$(drive_json)"
dispatch >/dev/null
check "guardado: crypt encima de la carpeta, con su nombre visible" '[ "$(st .last_request.state)" = succeeded ] && [ "$(st .last_test.ok)" = true ] && grep -qxF "remote = growth-drive:Imagina Growth – Copias" "$RCONF" && [ "$(mode "$RCONF")" = 600 ]'
check "backup.conf se lee igual (espacios y guion largo)" '[ "$(dotenv_get "$CONF" GROWTH_BACKUP_DRIVE_PATH)" = "Imagina Growth – Copias" ] && grep -qx "GROWTH_BACKUP_TYPE=drive" "$CONF"'
check "estado: destino, cuenta y espacio libre" '[ "$(st .destination.type)" = drive ] && [ "$(st .destination.path)" = "Imagina Growth – Copias" ] && [ "$(st .drive.account)" = copias@imagina.test ] && [ "$(st .last_test.free_bytes)" = 1099511626776 ] && called "rclone about growth-drive:"'
# rclone renueva el permiso y reescribe el archivo: guardar otra vez no puede devolver el viejo.
sed -i 's|^token = .*|token = {"access_token":"ya29.RENOVADO_por_rclone","token_type":"Bearer","refresh_token":"1//0gPermisoLargo-abcdef_123456","expiry":"2027-01-01T00:00:00Z"}|; s|^use_trash = false|use_trash = false\nroot_folder_id = 0ABCraiz|' "$RCONF"
request "$(drive_json '.config.keep_days = 10 | .secrets = {}')"
dispatch >/dev/null
check "guardar otra vez conserva el permiso que renovó rclone" 'grep -q "^token = .*ya29.RENOVADO_por_rclone" "$RCONF" && grep -qx "root_folder_id = 0ABCraiz" "$RCONF" && [ "$(grep -c "^\[growth-drive\]" "$RCONF")" = 1 ] && [ "$(st .destination.keep_days)" = 10 ]'
# Volver a conectar con el destino ya en Drive: cambia el permiso, conserva lo demás y prueba el destino.
OBS1=$(grep '^password' "$RCONF")
: >"$CALLS"
request "$(connect_json '.secrets.refresh_token = "1//0gOtroPermiso-999999" | .config.account = "otra@imagina.test"')"
dispatch >/dev/null
check "reconectar: permiso y cuenta nuevos, el resto igual" 'grep -q "^token = .*OtroPermiso-999999" "$RCONF" && ! grep -q RENOVADO "$RCONF" && [ "$(grep "^password" "$RCONF")" = "$OBS1" ] && grep -qxF "remote = growth-drive:Imagina Growth – Copias" "$RCONF" && [ "$(st .drive.account)" = otra@imagina.test ]'
check "y prueba las copias con el permiso nuevo" 'called "rclone rcat growth-backup:growth/.prueba-de-conexion-" && [ "$(st .last_test.ok)" = true ]'
echo activating >"$FAKE_STATE/active-growth-backup-mariadb.service"
request "$(connect_json)"
dispatch >/dev/null
check "con una copia en curso no se cambia el permiso (rclone podría pisarlo)" '[ "$(st .last_request.code)" = already_running ] && grep -q "OtroPermiso-999999" "$RCONF"'
teardown

setup "Google Drive: permisos incompletos y carpetas inválidas"
for row in 'sin permiso largo|.secrets.refresh_token = null' 'client_id de otro lado|.config.client_id = "malo.example.com"' \
    'secreto con salto de línea|.secrets.client_secret = "abcdefgh\nscope = drive"' 'permiso con comillas|.secrets.access_token = "ya29\",\"x\":\"1234"' \
    'fecha rara|.secrets.expires_at = "mañana"'; do
    request "$(connect_json "${row#*|}")"
    dispatch >/dev/null
    check "${row%%|*} → invalid_drive_token" '[ "$(st .last_request.code)" = invalid_drive_token ] && [ ! -e "$RCONF" ]'
done
request "$(connect_json '.config.account = "no es un correo"')"
dispatch >/dev/null
check "una cuenta que no es un correo no se muestra (pero conecta)" '[ "$(st .last_request.state)" = succeeded ] && [ "$(st .drive.account)" = null ]'
for bad_path in '../otra' '/raiz' 'a//b' ' espacio' 'con [corchetes]' 'a: b' '#hoja' 'termina '; do
    request "$(drive_json ".config.path = \"$bad_path\"")"
    dispatch >/dev/null
    check "carpeta «$bad_path» → invalid_path" '[ "$(st .last_request.code)" = invalid_path ] && [ ! -e "$CONF" ]'
done
request "$(drive_json '.config.path = "a\n[otra]"')"
dispatch >/dev/null
check "carpeta con salto de línea → invalid_request" '[ "$(st .last_request.code)" = invalid_request ] && [ ! -e "$CONF" ]'
request "$(drive_json '.config.path = "Año 2026/Copias (tienda)"')"
dispatch >/dev/null
check "acentos, paréntesis y subcarpetas, sí" '[ "$(st .last_request.state)" = succeeded ] && [ "$(st .destination.path)" = "Año 2026/Copias (tienda)" ]'
teardown

setup "Google Drive: los errores en palabras"
request "$(connect_json)"
dispatch >/dev/null
request "$(drive_json)"
dispatch >/dev/null
for row in "couldn't list directory: googleapi: Error 403: Google Drive API has not been used in project 123 before or it is disabled., accessNotConfigured|drive_api_off|Google Drive API" \
    "googleapi: Error 403: The user's Drive storage quota has been exceeded., storageQuotaExceeded|no_space|no tiene espacio" \
    'googleapi: Error 403: User rate limit exceeded., userRateLimitExceeded|daily_limit|750 GB' \
    'googleapi: Error 403: The daily limit exceeded, uploadLimitExceeded|daily_limit|límite de subida' \
    "couldn't fetch token - maybe it has expired? oauth2: cannot fetch token: 400 Bad Request Response: {error: invalid_grant, Token has been expired or revoked.}|drive_reconnect|Vuelve a conectar" \
    'oauth2: cannot fetch token: 401 Unauthorized Response: {error: invalid_client}|drive_app_invalid|Ajustes → Google' \
    'googleapi: Error 403: The user does not have sufficient permissions for this file., insufficientFilePermissions|permission_denied|otra cuenta' \
    'dial tcp: lookup www.googleapis.com: no such host|host_not_found|Google Drive'; do
    IFS='|' read -r err want words <<<"$row"
    export FAKE_RCLONE_ERR=$err
    request '{"id":"bkp_T1e2s3t4","action":"test","requested_by":"usr_1"}'
    dispatch >/dev/null
    check "«${err:0:50}…» → $want" '[ "$(st .last_test.ok)" = false ] && [ "$(st .last_test.code)" = "$want" ] && st .last_test.message | grep -q "$words" && ! st .last_test.message | grep -q "Storage Box"'
done
unset FAKE_RCLONE_ERR
teardown

setup "Conectar Google Drive con la API apagada: queda conectado y dice qué falta"
export FAKE_RCLONE_ERR='googleapi: Error 403: Google Drive API has not been used in project 123 before or it is disabled., accessNotConfigured'
request "$(connect_json)"
dispatch >/dev/null
check "la cuenta queda y el pedido dice qué activar" '[ "$(st .drive.account)" = copias@imagina.test ] && [ "$(st .last_request.state)" = failed ] && [ "$(st .last_request.code)" = drive_api_off ] && grep -q "^token = " "$RCONF"'
teardown

# ── Cambiar de destino ───────────────────────────────────────────────────────────
setup "Cambiar de destino conserva la frase de cifrado y suelta los secretos del anterior"
request "$(configure_json password)"
dispatch >/dev/null
OBS1=$(grep '^password' "$RCONF")
echo active >"$FAKE_STATE/active-growth-backup-clickhouse.service"
request "$(s3_json '.secrets.encryption_password = null')"
dispatch >/dev/null
check "con una copia en curso no cambia" '[ "$(st .last_request.code)" = already_running ] && [ "$(st .destination.type)" = sftp ] && grep -q "^type = sftp" "$RCONF"'
request "$(configure_json password no | jq '.secrets.password = null | .config.keep_days = 7')"
dispatch >/dev/null
check "pero sí deja cambiar los días del mismo destino" '[ "$(st .last_request.state)" = succeeded ] && [ "$(st .destination.keep_days)" = 7 ]'
rm "$FAKE_STATE/active-growth-backup-clickhouse.service"
request "$(s3_json '.secrets.encryption_password = null')"
dispatch >/dev/null
check "de Storage Box a S3: misma frase, sin la contraseña del Storage Box" '[ "$(st .destination.type)" = s3 ] && [ "$(grep "^password" "$RCONF")" = "$OBS1" ] && ! grep -q "growth-storagebox" "$RCONF" "$CONF" && [ "$(st .secrets.password)" = false ]'
check "no borra nada del destino anterior" '! called "rclone purge" && ! called "rclone delete "'
request "$(connect_json)"
dispatch >/dev/null
check "conectar Google Drive con el destino en S3 no toca S3" '[ "$(st .destination.type)" = s3 ] && grep -qxF "secret_access_key = $S3_SECRET" "$RCONF" && [ "$(st .drive.account)" = copias@imagina.test ]'
request "$(drive_json '.secrets.encryption_password = null')"
dispatch >/dev/null
check "de S3 a Google Drive: misma frase, sin las claves de S3" '[ "$(st .destination.type)" = drive ] && [ "$(grep "^password" "$RCONF")" = "$OBS1" ] && ! grep -q "growth-s3" "$RCONF" && [ "$(st .secrets.s3)" = false ]'
request "$(configure_json key no)"
dispatch >/dev/null
check "de Google Drive al Storage Box: el permiso de Google no se queda guardado" '[ "$(st .destination.type)" = sftp ] && [ "$(grep "^password" "$RCONF")" = "$OBS1" ] && ! grep -q "token" "$RCONF" && [ "$(st .drive)" = null ]'
teardown

printf '\nDespachador: %d pruebas: %d bien, %d mal\n' $((PASS + FAIL)) "$PASS" "$FAIL"
[ "$FAIL" -eq 0 ]
