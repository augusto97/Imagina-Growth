#!/usr/bin/env bash
# Pruebas de las copias (infra/backup) con comandos falsos: no necesitan MariaDB, ClickHouse, rclone ni
# Better Stack. Corre en el CI (job backup-scripts) y en cualquier máquina con bash, tar y zstd:
#   bash infra/tests/backup/run.sh
# Las condiciones de check() van entre comillas simples a propósito (se evalúan después de correr el script),
# por eso SC2016 y SC2034 no aplican.
# shellcheck disable=SC2016,SC2034
# shellcheck source-path=SCRIPTDIR
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
BACKUP=$(cd "$HERE/../../backup" && pwd)
# shellcheck source=fakes.sh
. "$HERE/fakes.sh"

PASS=0
FAIL=0
CURRENT=""

ok() { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  \033[31m✗\033[0m %s\n' "$1"; }
check() { if eval "$2"; then ok "$1"; else bad "$1 ($2)"; fi; }
called() { grep -qF -- "$1" "$CALLS"; }

setup() {
    CURRENT=$1
    printf '\n\033[1m%s\033[0m\n' "$CURRENT"
    # La carpeta de la prueba sale de /tmp del sistema (no del TMPDIR de la prueba anterior, que ya no existe).
    # Si mktemp falla, se detiene todo: con TMPROOT vacío los comandos falsos irían a /bin.
    unset TMPDIR
    TMPROOT=$(mktemp -d /tmp/growth-backup-test.XXXXXX) || { echo "no se pudo crear la carpeta temporal" >&2; exit 2; }
    case $TMPROOT in /tmp/growth-backup-test.*) ;; *) echo "carpeta temporal inesperada: «$TMPROOT»" >&2; exit 2 ;; esac
    [ -d "$TMPROOT" ] || exit 2
    export TMPROOT
    export FAKEBIN=$TMPROOT/bin CALLS=$TMPROOT/calls.log FAKE_REMOTE=$TMPROOT/remote FAKE_DATADIR=$TMPROOT/datadir
    export GROWTH_BACKUP_DIR=$TMPROOT/backups GROWTH_BACKUP_CONF=$TMPROOT/backup.conf GROWTH_ENV_FILE=$TMPROOT/.env
    export CLICKHOUSE_CLIENT=$FAKEBIN/clickhouse-client MARIADBD=$FAKEBIN/mariadbd
    export GROWTH_MYSQL_USER=- GROWTH_CLICKHOUSE_OWNER=-
    # Donde las copias dejan su resultado para el panel (shared/state).
    export GROWTH_STATE_DIR=$TMPROOT/state
    # Los archivos de la app (shared/storage/app): no existen salvo que la prueba los cree.
    export GROWTH_FILES_DIR=$TMPROOT/files
    # Lo que viaja con las llaves (0.84.0): /etc/growth y las llaves de OAuth de shared/storage. PHP de esta máquina.
    export GROWTH_ETC=$TMPROOT/etc GROWTH_STORAGE_DIR=$TMPROOT/storage PHP=${GROWTH_TEST_PHP:-php}
    unset FAKE_FAIL FAKE_RCLONE_ERR FAKE_BINLOGS FAKE_RESTORED_COUNT_contacts FAKE_CH_RESTORED_EVENTS GROWTH_BACKUP_DOW FAKE_CURL_EXIT RCLONE_CONFIG
    unset FAKE_REMOTE_TYPE FAKE_NO_DATA FAKE_ALIAS_TO FAKE_ENC_ROWS FAKE_ENC_USERS
    make_fakes
    export PATH="$FAKEBIN:$ORIG_PATH"
    : >"$CALLS"
    mkdir -p "$FAKE_REMOTE/growth" "$FAKE_DATADIR" "$GROWTH_BACKUP_DIR" "$TMPROOT/tmp" "$GROWTH_STATE_DIR" "$GROWTH_ETC/backup-ssh" "$GROWTH_STORAGE_DIR"
    export TMPDIR=$TMPROOT/tmp
    for n in 1 2 3; do echo "binlog $n" >"$FAKE_DATADIR/mariadb-bin.00000$n"; done
    cat >"$GROWTH_BACKUP_CONF" <<'CONF'
# /etc/growth/backup.conf de prueba
GROWTH_BACKUP_REMOTE=remote:growth
GROWTH_BACKUP_KEEP_DAYS=30
BETTERSTACK_HEARTBEAT_BACKUP_MARIADB=https://uptime.example/api/v1/heartbeat/MARIADB
BETTERSTACK_HEARTBEAT_BACKUP_CLICKHOUSE=https://uptime.example/api/v1/heartbeat/CLICKHOUSE
BETTERSTACK_HEARTBEAT_BACKUP_VERIFY=https://uptime.example/api/v1/heartbeat/VERIFY
CONF
    cat >"$GROWTH_ENV_FILE" <<'ENV'
APP_NAME="Imagina Growth"
MAIL_FROM_NAME=Imagina Growth <hola@growth.test>
DB_DATABASE=igr
CLICKHOUSE_DATABASE=igr
CLICKHOUSE_USERNAME=igr
CLICKHOUSE_PASSWORD="s3cr&t<\"x>"
APP_KEY=base64:TExBVkVERUxBQVBQREVQUlVFQkExMjM0NTY3ODkwMTI=
IGR_BLIND_INDEX_KEY=base64:SU5ESUNFQ0lFR09ERVBSVUVCQTEyMzQ1Njc4OTAxMjM=
ENV
}

# Una fila cifrada como las guarda la app (Crypt::encryptString y App\Support\Pii\BlindIndex), con las llaves del .env de la prueba.
#   enc_row TIPO ESPACIO VALOR [APP_KEY] [IGR_BLIND_INDEX_KEY]
enc_row() {
    "$PHP" -r '
        [, $kind, $ws, $value, $app, $index] = $argv;
        $key = base64_decode(substr($app, 7)); $iv = random_bytes(16);
        $enc = openssl_encrypt($value, "aes-256-cbc", $key, 0, $iv); $iv64 = base64_encode($iv);
        $payload = base64_encode(json_encode(["iv" => $iv64, "value" => $enc, "mac" => hash_hmac("sha256", $iv64.$enc, $key), "tag" => ""]));
        $wk = hash_hkdf("sha256", base64_decode(substr($index, 7)), 32, "igr-blind-index", $ws);
        $norm = $kind === "email" ? strtolower(trim($value)) : $value;
        echo $kind, "\t", $ws, "\t", $payload, "\t", $kind === "secret" ? "NULL" : hash_hmac("sha256", $kind.":".$norm, $wk), "\n";
    ' "$1" "$2" "$3" "${4:-$(dotenv_get "$GROWTH_ENV_FILE" APP_KEY)}" "${5:-$(dotenv_get "$GROWTH_ENV_FILE" IGR_BLIND_INDEX_KEY)}"
}
# Ni las llaves, ni un dato del cliente, ni una clave de /etc/growth en estos archivos.
no_keys_in() {
    local f
    for f in "$@"; do
        [ -e "$f" ] || continue
        if grep -qF -e "TExBVkVERUxB" -e "SU5ESUNFQ0lF" -e "PRIVATE KEY" -e "ana@cliente.test" -e "+573001234567" "$f"; then return 1; fi
    done
    return 0
}

teardown() {
    pkill -f "growth-fake-mariadbd" 2>/dev/null || true
    case ${TMPROOT:-} in /tmp/growth-backup-test.?*) rm -rf "$TMPROOT" ;; esac
    unset TMPDIR
}

ORIG_PATH=$PATH

# ── Lector dotenv ──────────────────────────────────────────────────────────────
setup "El lector de .env no ejecuta nada y entiende los valores raros"
# shellcheck source=../../backup/growth-backup-lib.sh
. "$BACKUP/growth-backup-lib.sh"
cat >"$TMPROOT/raro.env" <<'ENV'
# comentario
MAIL_FROM=Nombre <correo@x.co>
SPACED = valor con espacios
QUOTED="a b#c"
SINGLE='literal $HOME y "comillas"'
INLINE=valor # comentario
HASHNOSPACE=abc#def
export EXPORTED=si
EMPTY=
ESCAPED="dice \"hola\" y \\ barra"
EQUALS=a=b=c
CMD=$(touch /tmp/growth-no-debe-existir)
MULTI="linea uno
linea dos"
DUP=primero
DUP=segundo
WIN=crlf
ENV
printf 'WIN=crlf\r\n' >>"$TMPROOT/raro.env"
rm -f /tmp/growth-no-debe-existir
check "valor con < y > sin comillas" '[ "$(dotenv_get "$TMPROOT/raro.env" MAIL_FROM)" = "Nombre <correo@x.co>" ]'
check "espacios alrededor del = y al final" '[ "$(dotenv_get "$TMPROOT/raro.env" SPACED)" = "valor con espacios" ]'
check "comillas dobles con # adentro" '[ "$(dotenv_get "$TMPROOT/raro.env" QUOTED)" = "a b#c" ]'
check "comillas simples literales" '[ "$(dotenv_get "$TMPROOT/raro.env" SINGLE)" = "literal \$HOME y \"comillas\"" ]'
check "comentario al final" '[ "$(dotenv_get "$TMPROOT/raro.env" INLINE)" = "valor" ]'
check "# sin espacio es parte del valor" '[ "$(dotenv_get "$TMPROOT/raro.env" HASHNOSPACE)" = "abc#def" ]'
check "export" '[ "$(dotenv_get "$TMPROOT/raro.env" EXPORTED)" = "si" ]'
check "vacío" '[ -z "$(dotenv_get "$TMPROOT/raro.env" EMPTY)" ]'
check "escapes en comillas dobles" '[ "$(dotenv_get "$TMPROOT/raro.env" ESCAPED)" = "dice \"hola\" y \\ barra" ]'
check "varios = en el valor" '[ "$(dotenv_get "$TMPROOT/raro.env" EQUALS)" = "a=b=c" ]'
check "\$(…) se lee como texto y no se ejecuta" '[ "$(dotenv_get "$TMPROOT/raro.env" CMD)" = "\$(touch /tmp/growth-no-debe-existir)" ] && [ ! -e /tmp/growth-no-debe-existir ]'
check "varias líneas entre comillas" '[ "$(dotenv_get "$TMPROOT/raro.env" MULTI)" = "linea uno
linea dos" ]'
check "la última definición gana" '[ "$(dotenv_get "$TMPROOT/raro.env" DUP)" = "segundo" ]'
check "fin de línea de Windows" '[ "$(dotenv_get "$TMPROOT/raro.env" WIN)" = "crlf" ]'
check "clave que no está: vacío" '[ -z "$(dotenv_get "$TMPROOT/raro.env" NO_EXISTE)" ]'
check "archivo que no existe: vacío y sin error" '[ -z "$(dotenv_get "$TMPROOT/no-existe.env" X)" ]'
teardown

# ── MariaDB ────────────────────────────────────────────────────────────────────
setup "MariaDB: copia, manifiesto, binlogs, subida y heartbeat"
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
code=$?
STAMP=$(find "$FAKE_REMOTE/growth/mariadb" -maxdepth 1 -name '*.tar.zst' -printf '%f\n' | head -n 1)
check "termina bien" '[ $code -eq 0 ]'
check "la copia comprimida llegó al remoto" '[ -n "$STAMP" ]'
check "la copia trae el datadir preparado" 'tar -I zstd -tf "$FAKE_REMOTE/growth/mariadb/$STAMP" | grep "/prepared$" >/dev/null'
check "el manifiesto llegó con los conteos de antes y después" 'grep -q "\"before\":{\"tables\":120,\"workspaces\":10,\"users\":10,\"contacts\":10,\"orders\":10}" "$FAKE_REMOTE/growth/mariadb/${STAMP%.tar.zst}.manifest.json"'
check "binlogs cerrados copiados y subidos, sin el activo" '[ -f "$FAKE_REMOTE/growth/mariadb/binlogs/mariadb-bin.000001" ] && [ -f "$FAKE_REMOTE/growth/mariadb/binlogs/mariadb-bin.000002" ] && [ ! -e "$FAKE_REMOTE/growth/mariadb/binlogs/mariadb-bin.000003" ]'
check "no queda el datadir de trabajo" '[ -z "$(find "$GROWTH_BACKUP_DIR/mariadb" -mindepth 1 -maxdepth 1 -type d ! -name binlogs)" ]'
check "avisa al heartbeat" 'called "curl https://uptime.example/api/v1/heartbeat/MARIADB" && ! called "/MARIADB/fail"'
check "no escribe la URL del heartbeat en el log" '! grep -q "uptime.example" "$TMPROOT/out.log"'
check "permisos: carpeta común 0711 (ClickHouse y mysql entran a su subcarpeta), copias de MariaDB 0700" \
    '[ "$(stat -c %a "$GROWTH_BACKUP_DIR")" = 711 ] && [ "$(stat -c %a "$GROWTH_BACKUP_DIR/mariadb")" = 700 ]'
J=$GROWTH_STATE_DIR/backup-job-mariadb.json
check "deja el resultado para el panel: bien, con la copia y su tamaño (0644)" \
    '[ "$(jq -r .state "$J")" = succeeded ] && [ "$(jq -r .name "$J")" = "$STAMP" ] && [ "$(jq -r .size_bytes "$J")" -gt 0 ] && [ "$(jq -r .last_success.name "$J")" = "$STAMP" ] && [ "$(stat -c %a "$J")" = 644 ]'
check "el resultado no trae el heartbeat" '! grep -q "uptime.example" "$J"'
# Una corrida que falla después: el panel ve la falla en palabras y sigue viendo la última copia buena.
export FAKE_FAIL=mariadb-backup
"$BACKUP/growth-backup-mariadb" >/dev/null 2>&1
check "la falla dice en qué paso, y conserva la última copia buena" \
    '[ "$(jq -r .state "$J")" = failed ] && [ "$(jq -r .code "$J")" = dump_failed ] && jq -r .message "$J" | grep -q "base de datos" && [ "$(jq -r .last_success.name "$J")" = "$STAMP" ]'
unset FAKE_FAIL
teardown

setup "Archivos de la app: van después de la base, sin los temporales, y lo borrado se guarda y vence"
mkdir -p "$GROWTH_FILES_DIR/private/inbox/WS1/in/2026/12" "$GROWTH_FILES_DIR/private/reviews/WS1" "$GROWTH_FILES_DIR/public/agency" \
    "$GROWTH_FILES_DIR/private/imports/WS1" "$GROWTH_FILES_DIR/private/exports/WS1"
echo "foto" >"$GROWTH_FILES_DIR/private/inbox/WS1/in/2026/12/foto.jpg"
echo "audio" >"$GROWTH_FILES_DIR/private/inbox/WS1/in/2026/12/nota.ogg"
echo "reseña" >"$GROWTH_FILES_DIR/private/reviews/WS1/r1.jpg"
echo "logo" >"$GROWTH_FILES_DIR/public/agency/logo.png"
echo "csv cifrado" >"$GROWTH_FILES_DIR/private/imports/WS1/i1.csv.enc"
echo "export cifrado" >"$GROWTH_FILES_DIR/private/exports/WS1/e1.json.enc"
# Una papelera vieja (más de 30 días por su nombre) y una reciente en el remoto.
OLD=$(date -u -d '-40 days' +%Y%m%dT%H%M%SZ)
RECENT=$(date -u -d '-3 days' +%Y%m%dT%H%M%SZ)
mkdir -p "$FAKE_REMOTE/growth/files/deleted/$OLD/private" "$FAKE_REMOTE/growth/files/deleted/$RECENT/private"
echo "viejo" >"$FAKE_REMOTE/growth/files/deleted/$OLD/private/x.jpg"
echo "reciente" >"$FAKE_REMOTE/growth/files/deleted/$RECENT/private/y.jpg"
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
code=$?
F=$FAKE_REMOTE/growth/files
check "termina bien" '[ $code -eq 0 ]'
check "la bandeja, las reseñas y lo público llegaron al remoto" \
    '[ "$(cat "$F/current/private/inbox/WS1/in/2026/12/foto.jpg")" = foto ] && [ -f "$F/current/private/inbox/WS1/in/2026/12/nota.ogg" ] && [ -f "$F/current/private/reviews/WS1/r1.jpg" ] && [ -f "$F/current/public/agency/logo.png" ]'
check "los temporales cifrados (importaciones, exportaciones) no viajan" '[ ! -e "$F/current/private/imports" ] && [ ! -e "$F/current/private/exports" ]'
check "los archivos van después de la copia de la base" \
    '[ "$(grep -n "^rclone sync" "$CALLS" | head -n1 | cut -d: -f1)" -gt "$(grep -n "^rclone copy" "$CALLS" | head -n1 | cut -d: -f1)" ]'
check "lo dice en el log con cuántos archivos" 'grep -q "Archivos de la app al día .*(4 archivos)" "$TMPROOT/out.log"'
check "la papelera vencida se borra y la reciente se queda" '[ ! -e "$F/deleted/$OLD" ] && [ -f "$F/deleted/$RECENT/private/y.jpg" ]'
# Al día siguiente: la app borró una foto (datos de un contacto) y cambió el logo.
rm "$GROWTH_FILES_DIR/private/inbox/WS1/in/2026/12/foto.jpg"
echo "logo nuevo" >"$GROWTH_FILES_DIR/public/agency/logo.png"
: >"$CALLS"
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
code=$?
DELETED=$(find "$F/deleted" -mindepth 1 -maxdepth 1 -type d ! -name "$RECENT" -printf '%f\n' | head -n1)
check "la segunda copia termina bien" '[ $code -eq 0 ]'
check "lo borrado sale de la réplica y queda en la papelera de esa copia" \
    '[ ! -e "$F/current/private/inbox/WS1/in/2026/12/foto.jpg" ] && [ "$(cat "$F/deleted/$DELETED/private/inbox/WS1/in/2026/12/foto.jpg")" = foto ]'
check "lo cambiado se actualiza y la versión anterior queda en la papelera" \
    '[ "$(cat "$F/current/public/agency/logo.png")" = "logo nuevo" ] && [ "$(cat "$F/deleted/$DELETED/public/agency/logo.png")" = logo ]'
teardown

setup "Archivos de la app: si no se pueden subir, el panel lo dice y avisa a /fail"
mkdir -p "$GROWTH_FILES_DIR/private/inbox"
echo "foto" >"$GROWTH_FILES_DIR/private/inbox/f.jpg"
export FAKE_FAIL=rclone-sync
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
code=$?
J=$GROWTH_STATE_DIR/backup-job-mariadb.json
check "termina con error" '[ $code -ne 0 ]'
check "la base sí se subió" '[ -n "$(find "$FAKE_REMOTE/growth/mariadb" -maxdepth 1 -name "*.tar.zst")" ]'
check "el panel ve en qué paso falló y por qué" \
    '[ "$(jq -r .state "$J")" = failed ] && [ "$(jq -r .code "$J")" = files_failed ] && jq -r .message "$J" | grep -q "archivos de la app"'
check "avisa a /fail" 'called "/MARIADB/fail"'
unset FAKE_FAIL
teardown

# 0.80.0: el motivo que da el destino llega al panel, con el nombre del destino.
setup "La copia nocturna dice por qué falló el destino"
J=$GROWTH_STATE_DIR/backup-job-mariadb.json
why() { # why TIPO COMANDO ERROR CÓDIGO PALABRAS
    local want=$4 words=$5
    sed -i '/^GROWTH_BACKUP_TYPE\|^GROWTH_BACKUP_S3/d' "$GROWTH_BACKUP_CONF"
    printf 'GROWTH_BACKUP_TYPE=%s\nGROWTH_BACKUP_S3_PROVIDER=aws\nGROWTH_BACKUP_S3_BUCKET=copias\n' "$1" >>"$GROWTH_BACKUP_CONF"
    export FAKE_FAIL=rclone-$2 FAKE_RCLONE_ERR=$3
    "$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
    check "$1, $2: ${3:0:40}… → $4" '[ "$(jq -r .state "$J")" = failed ] && [ "$(jq -r .code "$J")" = "$want" ] && jq -r .message "$J" | grep -qF -- "$words" && ! grep -q "Storage Box" "$J"'
}
why drive copy 'googleapi: Error 403: The user has exceeded their Drive storage quota, storageQuotaExceeded' no_space 'La cuenta de Google Drive no tiene espacio'
why drive copy 'oauth2: cannot fetch token: 400 invalid_grant' drive_reconnect 'Vuelve a conectar la cuenta'
why s3 copy 'AccessDenied: Access Denied status code: 403' permission_denied 'No se pudo subir la copia a Amazon S3.'
why s3 delete 'AccessDenied: Access Denied status code: 403' delete_denied 'pero no borrar'
why s3 copy 'algo que no se conoce' upload_failed 'No se pudo subir la copia a Amazon S3.'
check "el error completo queda en el journal" 'grep -q "algo que no se conoce" "$TMPROOT/out.log"'
check "sin archivos temporales con el error" '[ -z "$(ls -A "$TMPDIR")" ]'
unset FAKE_FAIL FAKE_RCLONE_ERR
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
check "y al volver el destino, la copia sale bien" '[ "$(jq -r .state "$J")" = succeeded ] && [ -z "$(ls -A "$TMPDIR")" ]'
teardown

setup "Archivos de la app: sin la carpeta (instalación nueva), la copia sigue bien"
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
code=$?
check "termina bien y lo dice" '[ $code -eq 0 ] && grep -q "Sin archivos de la app" "$TMPROOT/out.log"'
check "no llama a rclone sync" '! called "rclone sync"'
teardown

setup "MariaDB: si mariadb-backup falla, avisa a /fail y no deja basura"
export FAKE_FAIL=mariadb-backup
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
code=$?
check "termina con error" '[ $code -ne 0 ]'
check "avisa a /fail" 'called "curl https://uptime.example/api/v1/heartbeat/MARIADB/fail"'
check "no sube nada" '[ -z "$(find "$FAKE_REMOTE/growth" -type f)" ]'
check "no deja carpetas ni archivos a medias" '[ -z "$(find "$GROWTH_BACKUP_DIR/mariadb" -mindepth 1 -maxdepth 1 ! -name binlogs)" ]'
teardown

setup "MariaDB: sin remoto configurado también avisa a /fail"
sed -i '/GROWTH_BACKUP_REMOTE/d' "$GROWTH_BACKUP_CONF"
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
code=$?
check "termina con error" '[ $code -ne 0 ]'
check "explica qué falta" 'grep -q "falta GROWTH_BACKUP_REMOTE" "$TMPROOT/out.log"'
check "avisa a /fail" 'called "/MARIADB/fail"'
check "el panel ve «sin destino»" '[ "$(jq -r .code "$GROWTH_STATE_DIR/backup-job-mariadb.json")" = not_configured ]'
teardown

setup "Un remoto que no existe en rclone (la plantilla vieja) es «sin destino», no una subida fallida"
sed -i 's/^GROWTH_BACKUP_REMOTE=.*/GROWTH_BACKUP_REMOTE=storagebox-crypt:growth/' "$GROWTH_BACKUP_CONF"
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
code=$?
check "termina con error antes de copiar" '[ $code -ne 0 ] && ! called "mariadb-backup"'
check "lo explica y el panel ve not_configured" 'grep -q "no existe en la configuración de rclone" "$TMPROOT/out.log" && [ "$(jq -r .code "$GROWTH_STATE_DIR/backup-job-mariadb.json")" = not_configured ]'
"$BACKUP/growth-backup-clickhouse" >/dev/null 2>&1
check "ClickHouse igual" '[ "$(jq -r .code "$GROWTH_STATE_DIR/backup-job-clickhouse.json")" = not_configured ]'
teardown

setup "El resultado para el panel nunca sigue un symlink ni hace fallar la copia"
echo intacto >"$TMPROOT/victima"
ln -s "$TMPROOT/victima" "$GROWTH_STATE_DIR/backup-job-mariadb.json"
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
code=$?
check "la copia termina bien" '[ $code -eq 0 ]'
check "el archivo apuntado no cambió y el resultado quedó en su lugar" '[ "$(cat "$TMPROOT/victima")" = intacto ] && [ ! -L "$GROWTH_STATE_DIR/backup-job-mariadb.json" ] && [ "$(jq -r .state "$GROWTH_STATE_DIR/backup-job-mariadb.json")" = succeeded ]'
rm -f "$GROWTH_STATE_DIR/backup-job-mariadb.json"
mkdir "$GROWTH_STATE_DIR/backup-job-mariadb.json"
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
check "si no se puede escribir (una carpeta en su lugar), la copia sigue bien" '[ $? -eq 0 ] && called "/MARIADB"'
teardown

setup "Con la configuración del panel, rclone usa la suya (GROWTH_RCLONE_CONFIG)"
printf '[growth-backup]\ntype = crypt\n' >"$TMPROOT/backup-rclone.conf"
printf 'GROWTH_RCLONE_CONFIG=%s\n' "$TMPROOT/backup-rclone.conf" >>"$GROWTH_BACKUP_CONF"
cat >>"$FAKEBIN/rclone" <<'SH'
echo "RCLONE_CONFIG=${RCLONE_CONFIG:-}" >>"$CALLS"
SH
"$BACKUP/growth-backup-mariadb" >/dev/null 2>&1
check "rclone recibe RCLONE_CONFIG del panel" 'called "RCLONE_CONFIG=$TMPROOT/backup-rclone.conf"'
teardown

setup "MariaDB: la retención borra solo lo viejo (local 2 días, remoto 30)"
mkdir -p "$GROWTH_BACKUP_DIR/mariadb/binlogs" "$FAKE_REMOTE/growth/mariadb"
touch -d '5 days ago' "$GROWTH_BACKUP_DIR/mariadb/20260101T031500Z.tar.zst" "$GROWTH_BACKUP_DIR/mariadb/20260101T031500Z.manifest.json"
touch -d '1 day ago' "$GROWTH_BACKUP_DIR/mariadb/20260104T031500Z.tar.zst"
touch -d '40 days ago' "$FAKE_REMOTE/growth/mariadb/20251101T031500Z.tar.zst"
touch -d '10 days ago' "$FAKE_REMOTE/growth/mariadb/20251201T031500Z.tar.zst"
touch -d '40 days ago' "$FAKE_REMOTE/growth/mariadb/notas.txt"
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
check "local de 5 días: borrada" '[ ! -e "$GROWTH_BACKUP_DIR/mariadb/20260101T031500Z.tar.zst" ] && [ ! -e "$GROWTH_BACKUP_DIR/mariadb/20260101T031500Z.manifest.json" ]'
check "local de 1 día: se queda" '[ -e "$GROWTH_BACKUP_DIR/mariadb/20260104T031500Z.tar.zst" ]'
check "remota de 40 días: borrada" '[ ! -e "$FAKE_REMOTE/growth/mariadb/20251101T031500Z.tar.zst" ]'
check "remota de 10 días: se queda" '[ -e "$FAKE_REMOTE/growth/mariadb/20251201T031500Z.tar.zst" ]'
check "un archivo ajeno del remoto no se toca" '[ -e "$FAKE_REMOTE/growth/mariadb/notas.txt" ]'
teardown

# ── Las llaves (0.84.0) ────────────────────────────────────────────────────────
# Sin APP_KEY e IGR_BLIND_INDEX_KEY, una copia se restaura pero sus datos no se pueden leer: viajan con ella, solo si el
# destino va cifrado con la frase.
etc_growth() {
    printf 'GROWTH_UPDATE_REPO=acme/growth\n' >"$GROWTH_ETC/updater.conf"
    printf -- '-----BEGIN OPENSSH PRIVATE KEY-----\nfalsa\n' >"$GROWTH_ETC/backup-ssh/id_ed25519"
    chmod 0600 "$GROWTH_ETC/backup-ssh/id_ed25519"
    printf 'llave privada de oauth\n' >"$GROWTH_STORAGE_DIR/oauth-private.key"
    printf 'llave publica de oauth\n' >"$GROWTH_STORAGE_DIR/oauth-public.key"
    echo "ajeno" >"$TMPROOT/ajeno"
    ln -s "$TMPROOT/ajeno" "$GROWTH_ETC/enlace"
}
J=""
setup "Las llaves viajan con la copia si el destino va cifrado con la frase"
J=$GROWTH_STATE_DIR/backup-job-mariadb.json
etc_growth
# Unas llaves viejas (vencidas) y otras de hace unos días.
mkdir -p "$FAKE_REMOTE/growth/config"
touch -d '40 days ago' "$FAKE_REMOTE/growth/config/20251101T031500Z.tar.zst"
touch -d '10 days ago' "$FAKE_REMOTE/growth/config/20251201T031500Z.tar.zst"
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
code=$?
NAME=$(find "$FAKE_REMOTE/growth/mariadb" -maxdepth 1 -name '*.tar.zst' -printf '%f\n' | head -n 1)
STAMP=${NAME%.tar.zst}
K=$FAKE_REMOTE/growth/config/$NAME
check "termina bien" '[ $code -eq 0 ]'
check "quedan junto a su copia, con la misma fecha" '[ -n "$STAMP" ] && [ -f "$K" ]'
mkdir -p "$TMPROOT/abierto" && tar -C "$TMPROOT/abierto" -I zstd -xpf "$K" 2>/dev/null
O=$TMPROOT/abierto/$STAMP
check "traen el .env completo" 'cmp -s "$O/env" "$GROWTH_ENV_FILE"'
check "y la configuración de /etc/growth con sus permisos" '[ "$(cat "$O/etc-growth/updater.conf")" = "GROWTH_UPDATE_REPO=acme/growth" ] && [ "$(stat -c %a "$O/etc-growth/backup-ssh/id_ed25519")" = 600 ]'
check "y las llaves de OAuth (sin ellas, las apps conectadas tendrían que entrar otra vez)" '[ -s "$O/oauth-private.key" ] && [ -s "$O/oauth-public.key" ]'
check "sin seguir enlaces a otros archivos" '[ ! -e "$O/etc-growth/enlace" ] || { [ -L "$O/etc-growth/enlace" ] && ! grep -rqs ajeno "$O" --exclude=enlace; }'
check "van después de la base y antes de los archivos de la app" '[ "$(grep -n "^rclone copyto .*remote:growth/config/" "$CALLS" | head -n1 | cut -d: -f1)" -gt "$(grep -n "^rclone copy " "$CALLS" | head -n1 | cut -d: -f1)" ]'
check "el panel sabe que quedaron" '[ "$(jq -r .keys.state "$J")" = saved ] && [ "$(jq -r .last_success.keys.state "$J")" = saved ]'
check "ninguna llave en los registros, en los comandos ni en el estado" 'no_keys_in "$TMPROOT/out.log" "$CALLS" "$J"'
check "sin restos en la carpeta temporal ni en las copias locales" '[ -z "$(ls -A "$TMPDIR")" ] && [ -z "$(find "$GROWTH_BACKUP_DIR" -name "*env*" -o -name "*key*")" ]'
check "las vencidas se borran como las copias, las recientes se quedan" '[ ! -e "$FAKE_REMOTE/growth/config/20251101T031500Z.tar.zst" ] && [ -e "$FAKE_REMOTE/growth/config/20251201T031500Z.tar.zst" ]'
# Una corrida que falla después no borra lo que ya se sabía.
export FAKE_FAIL=mariadb-backup
"$BACKUP/growth-backup-mariadb" >/dev/null 2>&1
check "si la siguiente copia falla, se sigue sabiendo que la última trae las llaves" '[ "$(jq -r .state "$J")" = failed ] && [ "$(jq -r .last_success.keys.state "$J")" = saved ]'
teardown

plain() { # plain NOMBRE: la copia sale bien, pero sin las llaves, y lo dice
    J=$GROWTH_STATE_DIR/backup-job-mariadb.json
    "$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
    code=$?
    check "$1: la copia sale bien" '[ $code -eq 0 ] && [ "$(jq -r .state "$J")" = succeeded ]'
    check "$1: las llaves no salen del servidor" '[ -z "$(find "$TMPROOT/remote" "$TMPROOT/disco" -path "*config*" 2>/dev/null)" ] && ! grep -F "/config" "$CALLS" | grep -vF "rclone lsjson" >/dev/null'
    check "$1: lo dice en el registro y al panel" 'grep -q "no va cifrado" "$TMPROOT/out.log" && [ "$(jq -r .keys.state "$J")" = not_encrypted ] && no_keys_in "$TMPROOT/out.log" "$CALLS" "$J"'
}
setup "Si el destino no va cifrado, las llaves no se suben"
etc_growth
export FAKE_REMOTE_TYPE=sftp
plain "SFTP sin cifrar"
teardown
setup "Un remoto que solo cifra los nombres tampoco sirve"
etc_growth
export FAKE_NO_DATA=1
plain "crypt sin cifrar el contenido"
teardown
setup "Una carpeta de este servidor tampoco"
etc_growth
mkdir -p "$TMPROOT/disco"
sed -i "s#^GROWTH_BACKUP_REMOTE=.*#GROWTH_BACKUP_REMOTE=$TMPROOT/disco/growth#" "$GROWTH_BACKUP_CONF"
plain "carpeta local"
teardown
setup "Un alias se sigue hasta el remoto de verdad"
export FAKE_REMOTE_TYPE=alias FAKE_ALIAS_TO=cifrado:growth
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
check "alias de uno cifrado: se guardan" '[ "$(jq -r .keys.state "$GROWTH_STATE_DIR/backup-job-mariadb.json")" = saved ]'
rm -rf "$FAKE_REMOTE/growth/config"
export FAKE_ALIAS_TO=caja:growth
: >"$CALLS"
plain "alias de uno sin cifrar"
export FAKE_ALIAS_TO=remote:growth
: >"$CALLS"
plain "alias que se apunta a sí mismo"
teardown

setup "Si las llaves no se pueden subir, la copia lo dice y avisa a /fail, sin dejar de copiar lo demás"
J=$GROWTH_STATE_DIR/backup-job-mariadb.json
mkdir -p "$GROWTH_FILES_DIR/private/inbox" && echo foto >"$GROWTH_FILES_DIR/private/inbox/f.jpg"
export FAKE_FAIL=rclone-copyto
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
code=$?
check "termina con error" '[ $code -ne 0 ] && called "/MARIADB/fail"'
check "la base y los archivos sí quedaron" '[ -n "$(find "$FAKE_REMOTE/growth/mariadb" -maxdepth 1 -name "*.tar.zst")" ] && [ -f "$FAKE_REMOTE/growth/files/current/private/inbox/f.jpg" ]'
check "el panel dice qué faltó" '[ "$(jq -r .code "$J")" = keys_failed ] && jq -r .message "$J" | grep -q "llaves" && [ "$(jq -r .keys.state "$J")" = failed ]'
check "sin restos" '[ -z "$(ls -A "$TMPDIR")" ]'
unset FAKE_FAIL
sed -i '/^APP_KEY/d' "$GROWTH_ENV_FILE"
"$BACKUP/growth-backup-mariadb" >"$TMPROOT/out.log" 2>&1
code=$?
check "un .env sin APP_KEY no cuenta como guardado" '[ $code -ne 0 ] && [ "$(jq -r .code "$J")" = keys_failed ]'
teardown

# ── ClickHouse ─────────────────────────────────────────────────────────────────
setup "ClickHouse: completa si no hay ninguna, incremental sobre la última completa"
export GROWTH_BACKUP_DOW=3
TODAY=$(date -u +%Y%m%d)
"$BACKUP/growth-backup-clickhouse" >"$TMPROOT/out1.log" 2>&1
c1=$?
"$BACKUP/growth-backup-clickhouse" >"$TMPROOT/out2.log" 2>&1
c2=$?
check "las dos corridas terminan bien" '[ $c1 -eq 0 ] && [ $c2 -eq 0 ]'
check "primera: completa" 'called "BACKUP DATABASE \`igr\` TO Disk('"'"'backups'"'"', '"'"'full-$TODAY.zip'"'"')"'
check "segunda: incremental sobre la completa" 'called "TO Disk('"'"'backups'"'"', '"'"'incr-$TODAY.zip'"'"') SETTINGS base_backup = Disk('"'"'backups'"'"', '"'"'full-$TODAY.zip'"'"')"'
check "zips y manifiestos en el remoto" '[ -f "$FAKE_REMOTE/growth/clickhouse/full-$TODAY.zip" ] && [ -f "$FAKE_REMOTE/growth/clickhouse/incr-$TODAY.manifest.json" ]'
check "el manifiesto dice la base de la incremental" 'grep -q "\"base\":\"full-$TODAY.zip\"" "$GROWTH_BACKUP_DIR/clickhouse/incr-$TODAY.manifest.json"'
check "la contraseña va en el archivo de configuración (0600, escapada) y nunca en la línea de comandos" \
    'grep -q "<password>s3cr&amp;t&lt;&quot;x&gt;</password>" "$TMPROOT/last-ch-config.xml" && [ "$(cat "$TMPROOT/last-ch-config.mode")" = 600 ] && ! grep -q "s3cr" "$CALLS"'
check "no deja el archivo de configuración temporal" '[ -z "$(ls -A "$TMPROOT/tmp")" ]'
check "avisa al heartbeat" 'called "curl https://uptime.example/api/v1/heartbeat/CLICKHOUSE" && ! called "/CLICKHOUSE/fail"'
check "deja el resultado para el panel (la incremental, con su tamaño)" \
    '[ "$(jq -r .state "$GROWTH_STATE_DIR/backup-job-clickhouse.json")" = succeeded ] && [ "$(jq -r .name "$GROWTH_STATE_DIR/backup-job-clickhouse.json")" = "incr-$TODAY.zip" ] && [ "$(jq -r .size_bytes "$GROWTH_STATE_DIR/backup-job-clickhouse.json")" -gt 0 ]'
check "sin la contraseña de ClickHouse en el resultado" '! grep -q "s3cr" "$GROWTH_STATE_DIR/backup-job-clickhouse.json"'
teardown

setup "ClickHouse: los domingos siempre es completa"
export GROWTH_BACKUP_DOW=7
TODAY=$(date -u +%Y%m%d)
mkdir -p "$GROWTH_BACKUP_DIR/clickhouse"
echo vieja >"$GROWTH_BACKUP_DIR/clickhouse/full-20000101.zip"
"$BACKUP/growth-backup-clickhouse" >"$TMPROOT/out.log" 2>&1
check "completa aunque ya hubiera una" 'called "TO Disk('"'"'backups'"'"', '"'"'full-$TODAY.zip'"'"')" && ! called "base_backup"'
teardown

setup "ClickHouse: si el BACKUP falla, borra el zip a medias y avisa a /fail"
export GROWTH_BACKUP_DOW=3 FAKE_FAIL=ch-backup
"$BACKUP/growth-backup-clickhouse" >"$TMPROOT/out.log" 2>&1
code=$?
check "termina con error" '[ $code -ne 0 ]'
check "no queda el zip a medias" '[ -z "$(find "$GROWTH_BACKUP_DIR/clickhouse" -name "*.zip")" ]'
check "no sube nada" '[ -z "$(find "$FAKE_REMOTE/growth" -type f)" ]'
check "avisa a /fail" 'called "/CLICKHOUSE/fail"'
teardown

setup "ClickHouse: retención sin romper las incrementales"
export GROWTH_BACKUP_DOW=3
D=$GROWTH_BACKUP_DIR/clickhouse
mkdir -p "$D" "$FAKE_REMOTE/growth/clickhouse"
touch -d '20 days ago' "$D/full-20000101.zip"
touch -d '9 days ago' "$D/incr-20000110.zip"
touch -d '3 days ago' "$D/incr-20000116.zip"
touch -d '40 days ago' "$FAKE_REMOTE/growth/clickhouse/incr-19991201.zip"
touch -d '33 days ago' "$FAKE_REMOTE/growth/clickhouse/full-19991208.zip"
touch -d '40 days ago' "$FAKE_REMOTE/growth/clickhouse/full-19991201.zip"
"$BACKUP/growth-backup-clickhouse" >"$TMPROOT/out.log" 2>&1
check "la única completa se conserva aunque sea vieja (la nueva incremental depende de ella)" '[ -e "$D/full-20000101.zip" ]'
check "incremental local de 9 días: borrada; la de 3: se queda" '[ ! -e "$D/incr-20000110.zip" ] && [ -e "$D/incr-20000116.zip" ]'
check "remoto: incremental de 40 días borrada" '[ ! -e "$FAKE_REMOTE/growth/clickhouse/incr-19991201.zip" ]'
check "remoto: completa de 33 días se queda (vive una semana más)" '[ -e "$FAKE_REMOTE/growth/clickhouse/full-19991208.zip" ]'
check "remoto: completa de 40 días borrada" '[ ! -e "$FAKE_REMOTE/growth/clickhouse/full-19991201.zip" ]'
teardown

# ── Prueba de restauración ─────────────────────────────────────────────────────
setup "Restauración: baja del remoto, levanta la instancia temporal, compara y limpia"
export GROWTH_BACKUP_DOW=3
"$BACKUP/growth-backup-mariadb" >/dev/null 2>&1
"$BACKUP/growth-backup-clickhouse" >/dev/null 2>&1
"$BACKUP/growth-backup-clickhouse" >/dev/null 2>&1
# El disco local ya no tiene las copias de ClickHouse: las tiene que bajar del remoto (con su base).
rm -f "$GROWTH_BACKUP_DIR"/clickhouse/*
: >"$CALLS"
"$BACKUP/growth-backup-verify" >"$TMPROOT/out.log" 2>&1
code=$?
check "termina bien" '[ $code -eq 0 ]'
check "levantó la instancia temporal en 127.0.0.1:3307 con su socket" 'called "--port=3307" && called "--bind-address=127.0.0.1" && called "restore-check/mariadbd.sock"'
check "comparó los conteos dentro de la instancia temporal" 'called "mariadb[1] SELECT COUNT(*) FROM \`igr\`.\`contacts\`"'
check "cuenta la actividad antes de que ClickHouse una los registros repetidos" '[ "$(grep -oE "structure_only|STOP MERGES .growth_restore_check.\.events|growth_restore_check.\.events\"?$" "$CALLS" | sed "s/ .*//" | head -n 2 | tr "\n" " ")" = "structure_only STOP " ]'
check "restauró ClickHouse en la base temporal desde la incremental" 'called "RESTORE DATABASE \`igr\` AS \`growth_restore_check\` FROM Disk('"'"'backups'"'"', '"'"'incr-"'
check "bajó la incremental y su completa" 'called "rclone copyto remote:growth/clickhouse/incr-" && called "rclone copyto remote:growth/clickhouse/full-"'
check "borró la base temporal" 'called "DROP DATABASE IF EXISTS \`growth_restore_check\` SYNC"'
check "no queda la instancia temporal corriendo" '! pgrep -f "growth-fake-mariadbd" >/dev/null'
check "no queda el datadir temporal ni lo bajado" '[ ! -e "$GROWTH_BACKUP_DIR/restore-check" ] && [ -z "$(find "$GROWTH_BACKUP_DIR/clickhouse" -type f)" ]'
check "avisa al heartbeat" 'called "curl https://uptime.example/api/v1/heartbeat/VERIFY" && ! called "/VERIFY/fail"'
check "deja el resultado para el panel" '[ "$(jq -r .state "$GROWTH_STATE_DIR/backup-job-verify.json")" = succeeded ] && jq -r .name "$GROWTH_STATE_DIR/backup-job-verify.json" | grep -q "incr-"'
teardown

setup "La prueba semanal abre un dato cifrado con las llaves de esa copia"
export GROWTH_BACKUP_DOW=3 FAKE_ENC_ROWS=$TMPROOT/filas.tsv FAKE_ENC_USERS=$TMPROOT/usuarios.tsv
V=$GROWTH_STATE_DIR/backup-job-verify.json
etc_growth
{ enc_row email 01MAGNEGOCIO Ana@Cliente.test; enc_row phone 01MAGNEGOCIO +573001234567; } >"$FAKE_ENC_ROWS"
"$BACKUP/growth-backup-mariadb" >/dev/null 2>&1
"$BACKUP/growth-backup-clickhouse" >/dev/null 2>&1
KEYS=$(find "$FAKE_REMOTE/growth/config" -name '*.tar.zst' | head -n 1)
cp "$KEYS" "$TMPROOT/llaves-buenas.tar.zst"
# El servidor ya tiene otras llaves: la prueba usa las de la copia, no las suyas.
cp "$GROWTH_ENV_FILE" "$TMPROOT/env-bueno"
sed -i 's/^APP_KEY=.*/APP_KEY=base64:b3RyYWxsYXZlb3RyYWxsYXZlb3RyYWxsYXZlb3RyYTE=/' "$GROWTH_ENV_FILE"
: >"$CALLS"
verify() { "$BACKUP/growth-backup-verify" >"$TMPROOT/out.log" 2>&1; echo $?; }
code=$(verify)
check "termina bien y lo dice" '[ "$code" = 0 ] && grep -q "Esta copia se puede leer" "$TMPROOT/out.log"'
check "el panel lo ve con la fecha" '[ "$(jq -r .keys.state "$V")" = readable ] && [ "$(jq -r .last_success.keys.state "$V")" = readable ] && [ "$(jq -r .last_success.finished_at "$V")" != null ]'
check "ni una llave ni un dato en los registros, los comandos o el estado" 'no_keys_in "$TMPROOT/out.log" "$CALLS" "$V"'
check "sin restos de las llaves" '[ -z "$(ls -A "$TMPDIR")" ] && [ ! -e "$GROWTH_BACKUP_DIR/restore-check" ]'

# Otras llaves en la copia (alguien las cambió): la copia se restaura, pero no se puede leer.
swap() { # swap VARIABLE VALOR: arma las llaves de la copia con otra
    local w=$TMPROOT/cambio
    rm -rf "$w" && mkdir -p "$w" && tar -C "$w" -I zstd -xpf "$TMPROOT/llaves-buenas.tar.zst"
    sed -i "s#^$1=.*#$1=$2#" "$w"/*/env
    tar -C "$w" -I zstd -cf "$KEYS" "$(ls "$w")"
}
swap APP_KEY base64:b3RyYWxsYXZlb3RyYWxsYXZlb3RyYWxsYXZlb3RyYTE=
code=$(verify)
check "con otra APP_KEY falla, avisa a /fail y lo explica" '[ "$code" != 0 ] && called "/VERIFY/fail" && [ "$(jq -r .code "$V")" = keys_mismatch ] && jq -r .message "$V" | grep -q "no abren los datos"'
check "y se conserva cuándo se pudo leer por última vez" '[ "$(jq -r .keys.state "$V")" = mismatch ] && [ "$(jq -r .last_success.keys.state "$V")" = readable ]'
swap IGR_BLIND_INDEX_KEY base64:b3RyYWxsYXZlb3RyYWxsYXZlb3RyYWxsYXZlb3RyYTE=
code=$(verify)
check "con otra IGR_BLIND_INDEX_KEY también (no se encontraría a nadie por su correo o teléfono)" '[ "$code" != 0 ] && [ "$(jq -r .code "$V")" = keys_mismatch ] && jq -r .message "$V" | grep -q "buscar"'

# Una tienda nueva, sin contactos: se abre el secreto de los dos pasos de una persona del equipo.
cp "$TMPROOT/llaves-buenas.tar.zst" "$KEYS"
: >"$FAKE_ENC_ROWS"
enc_row secret "" secreto-de-dos-pasos "$(dotenv_get "$TMPROOT/env-bueno" APP_KEY)" >"$FAKE_ENC_USERS"
code=$(verify)
check "sin contactos, basta con otro dato cifrado" '[ "$code" = 0 ] && [ "$(jq -r .keys.state "$V")" = readable ]'
: >"$FAKE_ENC_USERS"
code=$(verify)
check "sin ningún dato cifrado no afirma que se puede leer" '[ "$code" = 0 ] && [ "$(jq -r .keys.state "$V")" = no_data ] && ! grep -q "se puede leer" "$TMPROOT/out.log"'

# La primera semana, la copia puede ser de antes de la actualización: todavía no trae las llaves.
rm -f "$KEYS"
code=$(verify)
check "una copia de antes, sin llaves: la prueba sigue bien y lo dice" '[ "$code" = 0 ] && [ "$(jq -r .keys.state "$V")" = missing ]'
export FAKE_REMOTE_TYPE=sftp
code=$(verify)
check "un destino sin cifrar: igual, y dice por qué" '[ "$code" = 0 ] && [ "$(jq -r .keys.state "$V")" = not_encrypted ]'
teardown

setup "Restauración: un conteo distinto falla, avisa a /fail y limpia igual"
export GROWTH_BACKUP_DOW=3
"$BACKUP/growth-backup-mariadb" >/dev/null 2>&1
"$BACKUP/growth-backup-clickhouse" >/dev/null 2>&1
: >"$CALLS"
export FAKE_RESTORED_COUNT_contacts=999 FAKE_CH_RESTORED_EVENTS=7
"$BACKUP/growth-backup-verify" >"$TMPROOT/out.log" 2>&1
code=$?
check "termina con error" '[ $code -ne 0 ]'
check "dice qué no coincide (MariaDB y ClickHouse)" 'grep -q "MariaDB contacts: 999, se esperaba entre 10 y 10" "$TMPROOT/out.log" && grep -q "ClickHouse events: 7, se esperaba entre 1000 y 1000" "$TMPROOT/out.log"'
check "el panel ve que no coincide y qué conteo" '[ "$(jq -r .code "$GROWTH_STATE_DIR/backup-job-verify.json")" = verify_mismatch ] && jq -r .message "$GROWTH_STATE_DIR/backup-job-verify.json" | grep -q "MariaDB contacts: 999"'
check "avisa a /fail" 'called "/VERIFY/fail"'
check "apaga la instancia temporal" '! pgrep -f "growth-fake-mariadbd" >/dev/null'
check "borra el datadir temporal y la base temporal" '[ ! -e "$GROWTH_BACKUP_DIR/restore-check" ] && called "DROP DATABASE IF EXISTS \`growth_restore_check\` SYNC"'
teardown

setup "Restauración: si la instancia temporal no arranca, falla y limpia"
export GROWTH_BACKUP_DOW=3
"$BACKUP/growth-backup-mariadb" >/dev/null 2>&1
"$BACKUP/growth-backup-clickhouse" >/dev/null 2>&1
# Una copia sin preparar: el mariadbd falso se niega a arrancar.
f=$(find "$FAKE_REMOTE/growth/mariadb" -name '*.tar.zst' | head -n 1)
mkdir -p "$TMPROOT/x" && tar -C "$TMPROOT/x" -I zstd -xf "$f" && rm -f "$TMPROOT"/x/*/prepared && tar -C "$TMPROOT/x" -I zstd -cf "$f" "$(ls "$TMPROOT/x")"
"$BACKUP/growth-backup-verify" >"$TMPROOT/out.log" 2>&1
code=$?
check "termina con error" '[ $code -ne 0 ]'
check "explica que no arrancó" 'grep -q "no arrancó" "$TMPROOT/out.log"'
check "avisa a /fail y limpia" 'called "/VERIFY/fail" && [ ! -e "$GROWTH_BACKUP_DIR/restore-check" ]'
check "el panel ve que la instancia no arrancó" '[ "$(jq -r .code "$GROWTH_STATE_DIR/backup-job-verify.json")" = restore_failed ]'
teardown

printf '\n%d pruebas: %d bien, %d mal\n' $((PASS + FAIL)) "$PASS" "$FAIL"

# El despachador de Plataforma → Copias de seguridad (pedidos del panel) tiene su propio arnés.
PATH=$ORIG_PATH bash "$HERE/dispatch.sh"
DISPATCH_OK=$?
[ "$FAIL" -eq 0 ] && [ "$DISPATCH_OK" -eq 0 ]
