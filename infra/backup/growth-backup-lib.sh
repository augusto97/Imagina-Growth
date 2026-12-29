#!/usr/bin/env bash
# Funciones comunes de las copias de Imagina Growth (docs/despliegue.md §6).
# La cargan growth-backup-mariadb, growth-backup-clickhouse, growth-backup-verify y growth-backup-dispatch
# con `source`. Solo se agregan funciones: una versión anterior de esos scripts tiene que seguir funcionando con
# esta librería (growth-system la instala junto al despachador si falta, antes que growth-update los reemplace).
#
# Reglas:
# - Los archivos de configuración (.env de la app y /etc/growth/backup.conf) se leen con un lector
#   dotenv propio: nunca con `source`, porque un valor como `MAIL_FROM=Nombre <correo>` sin comillas
#   rompe bash y un valor con `$(…)` se ejecutaría.
# - Ningún secreto se escribe en los logs.
# - Todas las rutas se pueden cambiar por variables de entorno, para las pruebas.

GROWTH_BACKUP_CONF=${GROWTH_BACKUP_CONF:-/etc/growth/backup.conf}
GROWTH_ENV_FILE=${GROWTH_ENV_FILE:-/opt/growth/shared/.env}
GROWTH_BACKUP_DIR=${GROWTH_BACKUP_DIR:-/var/lib/growth-backups}
# Donde el panel lee el resultado de cada copia (backup-job-<tarea>.json); lo escribe root (job_status).
GROWTH_STATE_DIR=${GROWTH_STATE_DIR:-/opt/growth/shared/state}
# Los archivos de la app (fotos y documentos de la bandeja, fotos de reseñas, imágenes de las landing, documentos de
# «Lo que sabe», PDF de reportes y facturas, logos): los sube growth-backup-mariadb después de la base (0.10.1).
GROWTH_FILES_DIR=${GROWTH_FILES_DIR:-/opt/growth/shared/storage/app}
# Lo que viaja con las llaves de los datos (keys_pack, 0.84.0): la configuración de los programas de root y, de
# shared/storage, las llaves con las que se firman los permisos de las apps conectadas (OAuth).
GROWTH_ETC=${GROWTH_ETC:-/etc/growth}
GROWTH_STORAGE_DIR=${GROWTH_STORAGE_DIR:-/opt/growth/shared/storage}

# Valor de KEY en un archivo dotenv, o vacío si no está. Admite `export KEY=…`, espacios alrededor del
# `=`, comentarios, comillas dobles (con \" \\ \n \t y varias líneas), comillas simples literales y
# valores sin comillas (el `#` precedido de espacio empieza un comentario). No expande variables ni
# ejecuta nada.
#   dotenv_get ARCHIVO CLAVE
dotenv_get() {
    local file=$1 want=$2 line key value rest quote out found=0 found_value=""
    [ -r "$file" ] || return 0
    while IFS= read -r line || [ -n "$line" ]; do
        line=${line%$'\r'}
        # Quita espacios iniciales.
        line=${line#"${line%%[![:space:]]*}"}
        [ -z "$line" ] && continue
        [ "${line:0:1}" = "#" ] && continue
        if [[ $line == export[[:space:]]* ]]; then
            line=${line#export}
            line=${line#"${line%%[![:space:]]*}"}
        fi
        [[ $line == *=* ]] || continue
        key=${line%%=*}
        key=${key%"${key##*[![:space:]]}"}
        [[ $key =~ ^[A-Za-z_][A-Za-z0-9_.]*$ ]] || continue
        rest=${line#*=}
        rest=${rest#"${rest%%[![:space:]]*}"}
        quote=${rest:0:1}
        if [ "$quote" = '"' ]; then
            # Comillas dobles: hasta la comilla de cierre no escapada (puede abarcar varias líneas).
            rest=${rest:1}
            out=""
            local i ch nx closed=0
            while :; do
                i=0
                while [ $i -lt ${#rest} ]; do
                    ch=${rest:$i:1}
                    if [ "$ch" = "\\" ] && [ $((i + 1)) -lt ${#rest} ]; then
                        nx=${rest:$((i + 1)):1}
                        case $nx in
                            n) out+=$'\n' ;;
                            t) out+=$'\t' ;;
                            r) out+=$'\r' ;;
                            '"' | "\\" | '$') out+=$nx ;;
                            *) out+="\\$nx" ;;
                        esac
                        i=$((i + 2))
                        continue
                    fi
                    if [ "$ch" = '"' ]; then
                        closed=1
                        break
                    fi
                    out+=$ch
                    i=$((i + 1))
                done
                [ $closed -eq 1 ] && break
                # Sigue en la línea siguiente.
                if IFS= read -r rest; then
                    rest=${rest%$'\r'}
                    out+=$'\n'
                else
                    break
                fi
            done
            value=$out
        elif [ "$quote" = "'" ]; then
            rest=${rest:1}
            value=${rest%%\'*}
        else
            # Sin comillas: un ` #` empieza un comentario; se quitan los espacios del final.
            value=$rest
            if [[ $value =~ ^(.*[^[:space:]])?[[:space:]]+#.*$ ]]; then
                value=${BASH_REMATCH[1]}
            elif [ "${value:0:1}" = "#" ]; then
                value=""
            fi
            value=${value%"${value##*[![:space:]]}"}
        fi
        if [ "$key" = "$want" ]; then
            # La última definición gana, como en phpdotenv con variables repetidas.
            printf -v found_value '%s' "$value"
            found=1
        fi
    done <"$file"
    if [ $found -eq 1 ]; then
        printf '%s' "$found_value"
    fi
}

# Valor de la configuración: primero la variable de entorno (pruebas o un override del servicio), después
# /etc/growth/backup.conf, después el valor por defecto.
#   conf KEY [DEFECTO]
conf() {
    local key=$1 default=${2:-} value
    value=${!key-}
    if [ -z "$value" ]; then
        value=$(dotenv_get "$GROWTH_BACKUP_CONF" "$key")
    fi
    printf '%s' "${value:-$default}"
}

# Valor del .env de la app (credenciales de ClickHouse, nombre de la base…).
appenv() {
    local key=$1 default=${2:-} value
    value=$(dotenv_get "$GROWTH_ENV_FILE" "$key")
    printf '%s' "${value:-$default}"
}

log() {
    printf '[%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*"
}

die() {
    JOB_ERROR=$*
    log "ERROR: $*" >&2
    exit 1
}

# Como die, con el código que muestra el panel (Plataforma → Copias de seguridad).
#   die_code CÓDIGO MENSAJE
die_code() {
    JOB_CODE=$1
    shift
    die "$@"
}

# Aviso a un heartbeat de Better Stack. Sin URL configurada no hace nada. Nunca imprime la URL (es un
# secreto: quien la tenga puede marcar la copia como hecha).
#   heartbeat URL [fail]
heartbeat() {
    local url=$1 kind=${2:-ok}
    [ -n "$url" ] || return 0
    if [ "$kind" = "fail" ]; then
        url="${url%/}/fail"
    fi
    if curl -fsS -m 10 --retry 3 -o /dev/null "$url"; then
        log "Heartbeat de Better Stack enviado ($kind)."
    else
        log "No se pudo avisar al heartbeat de Better Stack ($kind)." >&2
    fi
}

require() {
    local cmd
    for cmd in "$@"; do
        command -v "$cmd" >/dev/null 2>&1 || die_code missing_tool "falta el comando «$cmd»"
    done
}

# ¿El remoto de rclone (la parte antes de «:») existe en su configuración? La plantilla de backup.conf de las
# versiones anteriores traía uno de ejemplo que en un servidor sin configurar no existe: así el panel dice «sin
# destino» y no «no se pudo subir». Una ruta local (sin «:») no se revisa. La lista se lee entera antes de buscar: con
# pipefail, «rclone listremotes | grep -q» fallaba al azar (grep termina en la primera línea y rclone recibe SIGPIPE al
# escribir la segunda), y esa noche la copia terminaba en «sin destino» (0.84.0).
#   remote_exists REMOTO [CONFIGURACIÓN DE RCLONE]
remote_exists() {
    local list args=()
    case $1 in *:*) ;; *) return 0 ;; esac
    [ -z "${2:-}" ] || args=(--config "$2")
    list=$("${RCLONE:-rclone}" "${args[@]}" listremotes 2>/dev/null) || true
    grep -qxF -- "${1%%:*}:" <<<"$list"
}

# ¿Lo que se guarda en ese remoto queda cifrado con la frase? (0.84.0). Solo si es un remoto `crypt` de rclone que también
# cifra el contenido (`no_data_encryption` solo cifra los nombres); un alias u otro remoto que envuelve a uno se sigue hasta
# el final. Una carpeta local, un remoto que no existe o lo que no se entiende cuenta como sin cifrar. `rclone config show`
# nunca muestra la contraseña.
#   remote_encrypted REMOTO [CONFIGURACIÓN DE RCLONE]
remote_encrypted() {
    local remote=$1 name info type i args=()
    [ -z "${2:-}" ] || args=(--config "$2")
    for i in 1 2 3 4 5; do
        case $remote in :* | /*) return 1 ;; *:*) ;; *) return 1 ;; esac
        name=${remote%%:*}
        case $name in *[,/]*) return 1 ;; esac
        info=$("${RCLONE:-rclone}" "${args[@]}" config show "$name" 2>/dev/null) || return 1
        type=$(remote_field "$info" type)
        case $type in
            crypt)
                [ -n "$(remote_field "$info" password)" ] && [ "$(remote_field "$info" no_data_encryption)" != true ]
                return
                ;;
            alias | chunker | compress | hasher | cache) remote=$(remote_field "$info" remote) ;;
            *) return 1 ;;
        esac
    done
    return 1
}
# Un valor de lo que imprime `rclone config show`: remote_field TEXTO CLAVE
remote_field() {
    printf '%s\n' "$1" | sed -n "s/^$2 *= *//p" | head -n 1
}

# Las llaves de los datos en un archivo, para que una copia se pueda leer en otro servidor (0.84.0): el .env de la app
# (APP_KEY e IGR_BLIND_INDEX_KEY, y las contraseñas de las bases que trae la copia), la configuración de /etc/growth y las
# llaves de OAuth. Nunca se imprime nada de adentro y solo sale hacia un destino cifrado (remote_encrypted).
#   keys_pack ARCHIVO COPIA        código 1 si falta una llave o no se pudo armar
keys_pack() {
    local out=$1 stamp=$2 dir f
    [ -n "$(appenv APP_KEY)" ] && [ -n "$(appenv IGR_BLIND_INDEX_KEY)" ] && [ ! -L "$GROWTH_ENV_FILE" ] || return 1
    dir=$(mktemp -d) || return 1
    if (
        umask 077
        mkdir "$dir/$stamp" && cat "$GROWTH_ENV_FILE" >"$dir/$stamp/env" || exit 1
        # Con sus permisos y sin seguir enlaces: solo carpetas y archivos comunes.
        if [ -d "$GROWTH_ETC" ]; then
            cp -a "$GROWTH_ETC" "$dir/$stamp/etc-growth" || exit 1
            find "$dir/$stamp/etc-growth" ! -type f ! -type d -delete || exit 1
        fi
        for f in oauth-private.key oauth-public.key; do
            if [ -f "$GROWTH_STORAGE_DIR/$f" ] && [ ! -L "$GROWTH_STORAGE_DIR/$f" ]; then
                cat "$GROWTH_STORAGE_DIR/$f" >"$dir/$stamp/$f" || exit 1
            fi
        done
        tar -C "$dir" -I 'zstd -3 -q' -cf "$out" "$stamp"
    ); then
        rm -rf "$dir"
        return 0
    fi
    rm -rf "$dir" "$out"
    return 1
}

# Quita de una carpeta local los archivos (no carpetas) que coinciden con PATRÓN y tienen más de N minutos.
#   prune_local CARPETA PATRÓN MINUTOS
prune_local() {
    local dir=$1 pattern=$2 minutes=$3
    [ -d "$dir" ] || return 0
    find "$dir" -maxdepth 1 -type f -name "$pattern" -mmin "+$minutes" -print -delete | while IFS= read -r f; do
        log "Borrada la copia local vieja $(basename "$f")."
    done
}

# Número entero o vacío (para los conteos que devuelven las bases).
int_or_empty() {
    local v=${1//[[:space:]]/}
    if [[ $v =~ ^[0-9]+$ ]]; then
        printf '%s' "$v"
    fi
    return 0
}

# ¿VALOR está entre A y B (en cualquier orden)?
#   in_range VALOR A B
in_range() {
    local v=$1 a=$2 b=$3 lo hi
    if [ "$a" -le "$b" ]; then lo=$a hi=$b; else lo=$b hi=$a; fi
    [ "$v" -ge "$lo" ] && [ "$v" -le "$hi" ]
}

# Escapa un valor para XML (configuración temporal de clickhouse-client). Ojo: en bash 5.2 un `&` sin escapar
# en el reemplazo de ${var//…/…} significa «lo que coincidió»; por eso va como \&.
xml_escape() {
    local s=$1
    s=${s//&/\&amp;}
    s=${s//</\&lt;}
    s=${s//>/\&gt;}
    s=${s//\"/\&quot;}
    s=${s//\'/\&apos;}
    printf '%s' "$s"
}

# Archivo temporal (0600) con la conexión de clickhouse-client; imprime su ruta. La contraseña nunca va en la
# línea de comandos (se vería en `ps`).
#   ch_config HOST PUERTO USUARIO CONTRASEÑA
ch_config() {
    local file
    file=$(mktemp)
    chmod 0600 "$file"
    printf '<config><host>%s</host><port>%s</port><user>%s</user><password>%s</password></config>\n' \
        "$(xml_escape "$1")" "$(xml_escape "$2")" "$(xml_escape "$3")" "$(xml_escape "$4")" >"$file"
    printf '%s' "$file"
}

# ── El destino de las copias (0.80.0: Storage Box u otro SFTP, S3 y compatibles, o Google Drive) ─────────────

# Lo que dice backup.conf del destino (sin secretos). Sin GROWTH_BACKUP_TYPE es SFTP, como antes de la 0.80.0.
DEST_TYPE="" DEST_HOST="" DEST_PORT="" DEST_USER="" DEST_AUTH="" DEST_PROVIDER="" DEST_BUCKET="" DEST_REGION=""
DEST_ENDPOINT="" DEST_PATH=""
# shellcheck disable=SC2034 # DEST_USER lo usa growth-backup-dispatch
load_destination() {
    DEST_TYPE=$(conf GROWTH_BACKUP_TYPE sftp)
    DEST_HOST="" DEST_PORT="" DEST_USER="" DEST_AUTH="" DEST_PROVIDER="" DEST_BUCKET="" DEST_REGION="" DEST_ENDPOINT=""
    case $DEST_TYPE in
        s3)
            DEST_PROVIDER=$(conf GROWTH_BACKUP_S3_PROVIDER)
            DEST_BUCKET=$(conf GROWTH_BACKUP_S3_BUCKET)
            DEST_REGION=$(conf GROWTH_BACKUP_S3_REGION)
            DEST_ENDPOINT=$(conf GROWTH_BACKUP_S3_ENDPOINT)
            DEST_PATH=$(conf GROWTH_BACKUP_S3_PATH)
            ;;
        drive) DEST_PATH=$(conf GROWTH_BACKUP_DRIVE_PATH) ;;
        *)
            DEST_TYPE=sftp
            DEST_HOST=$(conf GROWTH_BACKUP_SFTP_HOST)
            DEST_PORT=$(conf GROWTH_BACKUP_SFTP_PORT)
            DEST_USER=$(conf GROWTH_BACKUP_SFTP_USER)
            DEST_PATH=$(conf GROWTH_BACKUP_SFTP_PATH)
            DEST_AUTH=$(conf GROWTH_BACKUP_SFTP_AUTH)
            ;;
    esac
}

# El nombre del destino para los mensajes, de forma que sirva después de «a», «de» y «en».
dest_label() {
    case $DEST_TYPE in
        s3)
            case $DEST_PROVIDER in
                aws) printf 'Amazon S3' ;;
                r2) printf 'Cloudflare R2' ;;
                b2) printf 'Backblaze B2' ;;
                wasabi) printf 'Wasabi' ;;
                spaces) printf 'DigitalOcean Spaces' ;;
                hetzner) printf 'Hetzner Object Storage' ;;
                gcs) printf 'Google Cloud Storage' ;;
                *) printf 'tu almacenamiento S3' ;;
            esac
            ;;
        drive) printf 'Google Drive' ;;
        *)
            case $DEST_HOST in
                *.your-storagebox.de) printf 'tu Storage Box' ;;
                '') printf 'tu destino de copias' ;;
                *) printf 'tu servidor SFTP' ;;
            esac
            ;;
    esac
}

# El error de rclone (o de ssh-keyscan) en palabras, sin secretos. Usa el destino cargado (load_destination) y lo que se
# estaba haciendo: la misma negativa (403) se arregla distinto si fue al escribir, al leer o al borrar.
#   explain_error ARCHIVO [write | read | delete]      deja ERR_CODE y ERR_MSG
ERR_CODE=""
ERR_MSG=""
explain_error() {
    local err low step=${2:-write} label
    err=$(tr '\n\r' '  ' <"$1" 2>/dev/null | tr -cd '[:print:]' | tail -c 1500)
    low=${err,,}
    label=$(dest_label)
    ERR_CODE="" ERR_MSG=""
    case $DEST_TYPE in
        s3) explain_s3_error "$low" "$step" "$label" ;;
        drive) explain_drive_error "$low" "$step" "$label" ;;
        *) explain_sftp_error "$low" "$label" ;;
    esac
    [ -z "$ERR_CODE" ] || return 0
    case $low in
        *"no such host"* | *"name or service not known"* | *"server misbehaving"* | *"name resolution"* | *"could not resolve"*)
            ERR_CODE=host_not_found
            ERR_MSG="El servidor no encontró la dirección de $label. Vuelve a probar en unos minutos." ;;
        *"connection refused"* | *"i/o timeout"* | *"timed out"* | *"deadline exceeded"* | *"no route to host"* | *"network is unreachable"* | *"timeout awaiting"*)
            ERR_CODE=timeout
            ERR_MSG="${label^} no respondió a tiempo. Vuelve a probar en unos minutos." ;;
        *"unable to authenticate"* | *"no supported methods remain"*)
            ERR_CODE=auth_failed
            ERR_MSG="${label^} no aceptó el usuario, la llave o la contraseña." ;;
        *"permission denied"*)
            ERR_CODE=permission_denied
            ERR_MSG="${label^} no deja escribir en la carpeta${DEST_PATH:+ «$DEST_PATH»}." ;;
        *quota* | *"no space"* | *"disk full"*)
            ERR_CODE=no_space
            ERR_MSG="${label^} no tiene espacio." ;;
        *"bad password"* | *"failed to authenticate decrypted"* | *"not an encrypted file"*)
            ERR_CODE=encryption_mismatch
            ERR_MSG="En esa carpeta hay copias cifradas con otra frase de cifrado. Usa otra carpeta o la frase de antes." ;;
        *)
            # Lo que no se conoce se muestra tal cual, sin fechas ni cadenas largas (podrían ser una clave o un permiso).
            err=$(printf '%s' "$err" | sed -E 's/[A-Za-z0-9_+=-]{24,}/…/g; s#[0-9]{4}/[0-9]{2}/[0-9]{2} [0-9:]{8} +([A-Z]+ *: *)?##g')
            ERR_CODE=unknown
            ERR_MSG="No se pudo conectar con $label.${err:+ Detalle: ${err:0:300}}" ;;
    esac
}

explain_sftp_error() { # explain_sftp_error ERROR ETIQUETA
    # Un destino puesto a mano no dice cuál es su servidor: sus errores van sin nombre ni puerto (explain_error).
    [ -n "$DEST_HOST" ] || return 0
    case $1 in
        *"no such host"* | *"name or service not known"* | *"server misbehaving"* | *"name resolution"* | *"could not resolve"*)
            ERR_CODE=host_not_found
            ERR_MSG="No se encontró el servidor «$DEST_HOST». Revisa el nombre (en Hetzner: uXXXXXX.your-storagebox.de)." ;;
        *"connection refused"*)
            ERR_CODE=connection_refused
            ERR_MSG="El servidor rechazó la conexión en el puerto $DEST_PORT."
            case $DEST_HOST in
                *.your-storagebox.de) ERR_MSG+=" En el Storage Box, activa SSH y usa el puerto 23." ;;
                *) ERR_MSG+=" Revisa el puerto y que tenga SSH activado." ;;
            esac ;;
        *knownhosts* | *"key mismatch"* | *"host key"*)
            ERR_CODE=host_key_changed
            ERR_MSG="La identidad del servidor cambió desde que se guardó la configuración. Si cambiaste de servidor, guarda el destino otra vez." ;;
        *"unable to authenticate"* | *"no supported methods remain"* | *"auth fail"* | *"authentication fail"*)
            ERR_CODE=auth_failed
            if [ "$DEST_AUTH" = password ]; then
                ERR_MSG="${2^} no aceptó el usuario o la contraseña."
            else
                ERR_MSG="${2^} no aceptó la llave SSH. Agrégala allá (o instálala con su contraseña) y vuelve a probar."
            fi ;;
        *"i/o timeout"* | *"timed out"* | *"deadline exceeded"* | *"no route to host"* | *"network is unreachable"*)
            ERR_CODE=timeout
            ERR_MSG="El servidor no respondió a tiempo. Revisa el nombre, el puerto y que ${2} acepte conexiones de afuera." ;;
    esac
}

# Códigos de S3: https://docs.aws.amazon.com/AmazonS3/latest/API/ErrorResponses.html (los compatibles usan los mismos).
explain_s3_error() { # explain_s3_error ERROR PASO ETIQUETA
    case $1 in
        *invalidaccesskeyid* | *"access key id you provided does not exist"* | *"credential access key has length"* | *"malformed access key"* | *invalidsecurity*)
            ERR_CODE=s3_key_invalid
            ERR_MSG="${3^} no reconoce la clave de acceso. Cópiala otra vez o crea una nueva." ;;
        *signaturedoesnotmatch* | *"signature we calculated does not match"*)
            if [ "$DEST_PROVIDER" = gcs ] && [ "$2" = read ]; then
                # rclone anterior a la 1.63 firma una cabecera que Google cambia al bajar: guarda, pero no puede leer.
                ERR_CODE=gcs_rclone_old
                ERR_MSG="Google Cloud Storage recibe las copias, pero la versión de rclone de este servidor no las puede leer (hace falta la 1.63 o una más nueva). Elige otro servicio."
            else
                ERR_CODE=s3_secret_invalid
                ERR_MSG="La clave secreta no corresponde a la clave de acceso. Copia las dos otra vez o crea unas nuevas."
            fi ;;
        *nosuchbucket* | *"bucket does not exist"* | *invalidbucketname*)
            ERR_CODE=bucket_not_found
            ERR_MSG="No existe el bucket «$DEST_BUCKET» en $3. Revisa el nombre y la región, o créalo primero." ;;
        *requesttimetooskewed* | *"request time and the current time is too large"* | *"request has expired"*)
            ERR_CODE=clock_skew
            ERR_MSG="El reloj de este servidor está desfasado y $3 rechaza la firma. Corrige la hora del servidor (timedatectl set-ntp true)." ;;
        *authorizationheadermalformed* | *permanentredirect* | *illegallocationconstraint* | *bucketregionerror* | *"incorrect region"* | *movedpermanently* | *"specified endpoint"* | *invalidregion* | *"status code: 301"* | *"statuscode: 301"*)
            ERR_CODE=region_wrong
            ERR_MSG="El bucket «$DEST_BUCKET» no está en la región «${DEST_REGION:-elegida}». Cambia la región por la que muestra $3." ;;
        *quotaexceeded* | *"storage cap"* | *storagefull* | *"insufficient storage"* | *insufficientstorage*)
            ERR_CODE=no_space
            ERR_MSG="${3^} llegó a su tope de espacio." ;;
        *objectlocked* | *"object is locked"*)
            ERR_CODE=delete_denied
            ERR_MSG="El bucket «$DEST_BUCKET» tiene un bloqueo que no deja borrar: las copias viejas no se podrían quitar." ;;
        *accessdenied* | *"access denied"* | *forbidden* | *unauthorized* | *allaccessdisabled* | *"status code: 403"* | *"statuscode: 403"* | *"status code: 401"* | *"statuscode: 401"*)
            case $2 in
                read) ERR_CODE=read_denied ERR_MSG="La clave deja guardar en el bucket «$DEST_BUCKET», pero no ver ni leer lo guardado. Dale también permiso de leer y listar." ;;
                delete) ERR_CODE=delete_denied ERR_MSG="La clave deja guardar en el bucket «$DEST_BUCKET», pero no borrar: las copias viejas no se podrían quitar. Dale también permiso de borrar." ;;
                *) ERR_CODE=permission_denied ERR_MSG="La clave no tiene permiso para guardar en el bucket «$DEST_BUCKET». Revisa que las claves estén bien copiadas, que sean de ese bucket y que puedan leer y escribir." ;;
            esac ;;
        *"no such host"* | *"name or service not known"* | *"server misbehaving"* | *"name resolution"*)
            ERR_CODE=host_not_found
            if [ -n "$DEST_ENDPOINT" ]; then
                ERR_MSG="No existe la dirección «$DEST_ENDPOINT». Revisa la región o el ID de la cuenta."
            else
                ERR_MSG="No existe la región «$DEST_REGION» en $3. Revísala en los datos del bucket."
            fi ;;
        *x509* | *"tls: "* | *"rest xml"* | *serializationerror* | *"deserialization failed"* | *"expected element type"* | *"server gave http response"*)
            ERR_CODE=bad_endpoint
            ERR_MSG="La dirección «$DEST_ENDPOINT» no responde como un servicio compatible con S3 por https. Cópiala de los datos del servicio." ;;
    esac
}

# Motivos de Drive: https://developers.google.com/workspace/drive/api/guides/handle-errors
explain_drive_error() { # explain_drive_error ERROR PASO ETIQUETA
    case $1 in
        *invalid_client* | *unauthorized_client* | *deleted_client*)
            ERR_CODE=drive_app_invalid
            ERR_MSG="La app de Google de la plataforma cambió o ya no es válida. Revísala en Plataforma → Ajustes → Google y vuelve a conectar Google Drive." ;;
        *admin_policy_enforced* | *domainpolicy* | *"administrators have disabled drive apps"*)
            ERR_CODE=drive_admin_policy
            ERR_MSG="Quien administra ese Google Workspace no deja que esta app use Drive. Pídele que la permita o conecta otra cuenta." ;;
        *accessnotconfigured* | *service_disabled* | *"has not been used in project"*)
            ERR_CODE=drive_api_off
            ERR_MSG="Falta activar «Google Drive API» en el proyecto de Google Cloud de la plataforma (APIs y servicios → Biblioteca). Actívala, espera unos minutos y prueba otra vez." ;;
        *storagequotaexceeded* | *"storage quota has been exceeded"*)
            ERR_CODE=no_space
            ERR_MSG="La cuenta de Google Drive no tiene espacio. Libera espacio, amplía el plan o conserva menos días." ;;
        *uploadlimitexceeded* | *dailylimitexceeded* | *ratelimitexceeded* | *"rate limit exceeded"*)
            ERR_CODE=daily_limit
            ERR_MSG="Google Drive llegó a su límite de subida (750 GB al día por cuenta). Se reintenta en la próxima copia." ;;
        *insufficientfilepermissions* | *appnotauthorizedtofile*)
            ERR_CODE=permission_denied
            ERR_MSG="Google Drive no deja escribir en la carpeta «$DEST_PATH»: la creó otra app u otra cuenta. Usa otro nombre de carpeta." ;;
        *invalid_grant* | *"expired or revoked"* | *"empty token"* | *autherror* | *"invalid credentials"* | *"error 401"* | *insufficientpermissions* | *scope_insufficient* | *"insufficient authentication scopes"*)
            ERR_CODE=drive_reconnect
            ERR_MSG="El permiso de Google Drive venció o lo quitaron. Vuelve a conectar la cuenta en Plataforma → Copias de seguridad." ;;
    esac
}

# ── Lo que ve el panel (Plataforma → Copias de seguridad, docs/despliegue.md §6) ───────────────────────────

# Configuración de rclone que escribe el panel (GROWTH_RCLONE_CONFIG en backup.conf, p. ej.
# /etc/growth/backup-rclone.conf). Sin ella, rclone usa la suya (/root/.config/rclone/rclone.conf, la de la
# configuración a mano de infra/backup/README.md).
use_rclone_config() {
    local rc
    [ -n "${RCLONE_CONFIG:-}" ] && return 0
    rc=$(conf GROWTH_RCLONE_CONFIG)
    case $rc in
        /*) if [ -f "$rc" ]; then export RCLONE_CONFIG=$rc; fi ;;
    esac
    return 0
}
use_rclone_config

# Resultado de cada tarea en shared/state/backup-job-<tarea>.json (mariadb, clickhouse, verify): estado, fechas,
# copia, tamaño y, si falló, un código y el motivo en palabras. Sin secretos. Lo escribe root con un temporal +
# rename en la carpeta «sticky» (la app lo lee, pero no lo puede reemplazar ni borrar) y nunca sigue un symlink.
# Nunca hace fallar la copia: si no se puede escribir, se sigue.
JOB_KIND=""
JOB_STARTED=""
JOB_STEP=""
JOB_CODE=""
JOB_ERROR=""
# Qué pasó con las llaves de los datos (0.84.0): saved, not_encrypted o failed en la copia de MariaDB; readable, missing,
# not_encrypted, no_data, unknown o mismatch en la prueba de restauración. Vacío: esa tarea no las toca.
JOB_KEYS=""
# El error del último rclone que falló, para decirle al panel por qué (0.80.0). Lo crea job_begin y se borra al terminar.
RCLONE_ERR=""

#   job_status ESTADO [CÓDIGO] [MENSAJE] [NOMBRE] [BYTES]        ESTADO: queued | running | succeeded | failed
job_status() {
    local state=$1 code=${2:-} message=${3:-} name=${4:-} size=${5:-} file prev=null tmp
    case $state in succeeded | failed) if [ -n "$RCLONE_ERR" ]; then rm -f "$RCLONE_ERR"; fi ;; esac
    if [ -z "$JOB_KIND" ] || [ ! -d "$GROWTH_STATE_DIR" ] || ! command -v jq >/dev/null 2>&1; then
        return 0
    fi
    file=$GROWTH_STATE_DIR/backup-job-$JOB_KIND.json
    # La última copia buena se conserva mientras corre o falla la siguiente (solo de un archivo propio).
    if [ -f "$file" ] && [ ! -L "$file" ] && [ -O "$file" ]; then
        prev=$(jq -c '.last_success | if type == "object" then . else null end' "$file" 2>/dev/null) || prev=null
        [ -n "$prev" ] || prev=null
    fi
    [[ $size =~ ^[0-9]+$ ]] || size=""
    tmp=$(mktemp "$GROWTH_STATE_DIR/.tmp.XXXXXX" 2>/dev/null) || return 0
    if jq -n --arg job "$JOB_KIND" --arg state "$state" --arg code "$code" --arg msg "$message" --arg name "$name" \
        --arg size "$size" --arg started "$JOB_STARTED" --arg at "$(date -u +%Y-%m-%dT%H:%M:%SZ)" --argjson prev "$prev" \
        --arg keys "$JOB_KEYS" '
        def nn: if . == "" then null else . end;
        ($size | if . == "" then null else tonumber end) as $bytes
        | (if $keys == "" then null else {state: $keys} end) as $k
        | {job: $job, state: $state, started_at: ($started | nn),
           finished_at: (if $state == "succeeded" or $state == "failed" then $at else null end),
           name: ($name | nn), size_bytes: $bytes, code: ($code | nn), message: ($msg | nn), keys: $k,
           last_success: (if $state == "succeeded" then {finished_at: $at, name: ($name | nn), size_bytes: $bytes, keys: $k} else $prev end)}' \
        >"$tmp" 2>/dev/null && chmod 0644 "$tmp" && mv -fT "$tmp" "$file" 2>/dev/null; then
        return 0
    fi
    rm -f "$tmp"
    return 0
}

# Empieza una tarea: anota «corriendo» para el panel.
#   job_begin TAREA
job_begin() {
    JOB_KIND=$1
    JOB_STARTED=$(date -u +%Y-%m-%dT%H:%M:%SZ)
    RCLONE_ERR=$(mktemp 2>/dev/null) || RCLONE_ERR=""
    job_status running
}

# rclone dentro de una copia: igual que rclone, y si falla deja su error en $RCLONE_ERR (un archivo, para que también
# sirva dentro de «$(…)»). El error sigue saliendo en el journal.
rclone_job() {
    local code=0
    if [ -z "$RCLONE_ERR" ]; then
        rclone "$@"
        return
    fi
    rclone "$@" 2>"$RCLONE_ERR" || code=$?
    cat "$RCLONE_ERR" >&2
    if [ "$code" -eq 0 ]; then : >"$RCLONE_ERR"; fi
    return "$code"
}

# Paso en curso: si un comando falla (set -e), el panel dice en qué paso.
#   job_step PASO        PASO: dump | compress | upload | keys | cleanup | files | download | restore
job_step() {
    JOB_STEP=$1
}

# La falla para el panel: el código de die_code (o el del paso) y el motivo (el de die, o el del paso).
#   job_failed CÓDIGO_DE_SALIDA
job_failed() {
    local exit_code=$1 code=$JOB_CODE message=$JOB_ERROR label reason=""
    load_destination
    label=$(dest_label)
    # El motivo que dio el destino (sin espacio, permiso vencido, clave equivocada…) dice qué hacer; el paso, no.
    if [ -z "$code$message" ] && [ -n "$RCLONE_ERR" ] && [ -s "$RCLONE_ERR" ]; then
        case $JOB_STEP in
            cleanup) explain_error "$RCLONE_ERR" delete ;;
            download) explain_error "$RCLONE_ERR" read ;;
            *) explain_error "$RCLONE_ERR" write ;;
        esac
        if [ "$ERR_CODE" != unknown ]; then
            code=$ERR_CODE
            reason=" $ERR_MSG"
        fi
    fi
    if [ -z "$code" ]; then
        code=${JOB_STEP:+${JOB_STEP}_failed}
        code=${code:-unknown}
    fi
    if [ -z "$message" ]; then
        case $JOB_STEP in
            dump) message="No se pudo sacar la copia de la base de datos." ;;
            compress) message="No se pudo comprimir la copia (¿falta espacio en el disco del servidor?)." ;;
            upload) message="No se pudo subir la copia a $label." ;;
            keys) message="No se pudo comprobar si las llaves abren los datos de la copia." ;;
            files) message="La base se copió, pero no se pudieron subir los archivos de la app (fotos, documentos) a $label." ;;
            cleanup) message="La copia se subió, pero no se pudieron borrar las copias viejas de $label." ;;
            download) message="No se pudo bajar la copia de $label." ;;
            restore) message="No se pudo restaurar la copia en la instancia de prueba." ;;
            *) message="La tarea terminó con un error (código $exit_code)." ;;
        esac
        message+=$reason
    fi
    job_status failed "$code" "$message"
}

# ── Las copias que se pueden restaurar (0.97.0) ────────────────────────────────────────────

# Restaura una copia de ClickHouse en otra base sin que se unan todavía los registros repetidos (0.97.0). La app guarda algunos dos veces y
# ClickHouse los une después, por su cuenta: si lo hace apenas se restauran, el conteo baja y una copia buena parece incompleta.
# Usa el ch() de quien la llama, que al terminar de contar borra la base o corre: SYSTEM START MERGES `base`.events
#   ch_restore BASE_DE_LA_COPIA BASE_NUEVA ARCHIVO.zip
ch_restore() {
    ch "RESTORE DATABASE \`$1\` AS \`$2\` FROM Disk('backups', '$3') SETTINGS structure_only = true" >&2 || return 1
    ch "SYSTEM STOP MERGES \`$2\`.events" >&2 || true # un usuario propio puede no tener este permiso
    ch "RESTORE DATABASE \`$1\` AS \`$2\` FROM Disk('backups', '$3')" >&2
}

# La hora de una copia, de su nombre: 20261228T031500Z → 2026-12-28 03:15:00 (UTC). Falla si no es uno.
#   stamp_time NOMBRE
stamp_time() {
    [[ $1 =~ ^([0-9]{4})([0-9]{2})([0-9]{2})T([0-9]{2})([0-9]{2})([0-9]{2})Z$ ]] || return 1
    date -u -d "${BASH_REMATCH[1]}-${BASH_REMATCH[2]}-${BASH_REMATCH[3]} ${BASH_REMATCH[4]}:${BASH_REMATCH[5]}:${BASH_REMATCH[6]}" '+%Y-%m-%d %H:%M:%S' 2>/dev/null
}

# Las copias del destino, de la más nueva a la más vieja, en JSON: {stamp, at, size_bytes, keys, events}. `keys`: con ella
# están las llaves que abren sus datos. `events`: la copia de la actividad (ClickHouse) más cercana, si hay una a menos de dos
# días. Una copia sin manifiesto no terminó de subir y no cuenta. Falla si no se pudo leer el destino (el error, en ARCHIVO).
#   copies_json REMOTO [ARCHIVO DE ERRORES]
copies_json() {
    local remote=$1 err=${2:-/dev/null} base keys events
    if ! base=$(TZ=UTC "${RCLONE:-rclone}" lsjson --files-only --no-mimetype "$remote/mariadb" 2>"$err"); then
        # Un destino recién puesto todavía no tiene la carpeta: no hay copias, no es un error.
        grep -qi 'directory not found' "$err" 2>/dev/null || return 1
        base='[]'
    fi
    # Sin cifrar no hay llaves, y al principio puede no haber actividad: que falte la carpeta no es un error.
    keys=$(TZ=UTC "${RCLONE:-rclone}" lsjson --files-only --no-mimetype --no-modtime "$remote/config" 2>/dev/null) || keys='[]'
    events=$(TZ=UTC "${RCLONE:-rclone}" lsjson --files-only --no-mimetype "$remote/clickhouse" 2>/dev/null) || events='[]'
    jq -cn --argjson base "${base:-[]}" --argjson keys "${keys:-[]}" --argjson events "${events:-[]}" '
        def when: sub("\\.[0-9]+"; "") | try fromdateiso8601 catch null;
        ([$base[].Name | select(endswith(".manifest.json"))]) as $manifests
        | ([$events[] | select(.Name | endswith(".manifest.json")) | .Name | sub("\\.manifest\\.json$"; ".zip")]) as $whole
        | [$events[] | select(.Name | test("^(full|incr)-[0-9-]+\\.zip$")) | select(.Name | IN($whole[])) | {name: .Name, at: (.ModTime | when)} | select(.at != null)] as $ch
        | [$base[] | select(.Name | test("^[0-9]{8}T[0-9]{6}Z\\.tar\\.zst$"))
            | (.Name | sub("\\.tar\\.zst$"; "")) as $stamp
            | select(($stamp + ".manifest.json") | IN($manifests[]))
            | ($stamp | capture("^(?<y>....)(?<m>..)(?<d>..)T(?<h>..)(?<i>..)(?<s>..)Z$") | "\(.y)-\(.m)-\(.d)T\(.h):\(.i):\(.s)Z") as $at
            | ($at | when) as $t
            | select($t != null)
            | {stamp: $stamp, at: $at, size_bytes: .Size, keys: (($stamp + ".tar.zst") | IN($keys[].Name)),
               events: ([$ch[] | . + {far: ((.at - $t) | if . < 0 then -. else . end)} | select(.far <= 172800)] | min_by(.far) | .name // null)}]
        | sort_by(.stamp) | reverse'
}

# Publica esa lista para el panel (shared/state/backup-copies.json). Nunca hace fallar a quien la llama; si no se pudo leer el
# destino, deja la que había y dice por qué.
#   copies_publish REMOTO
copies_publish() {
    local remote=$1 file=$GROWTH_STATE_DIR/backup-copies.json err tmp list code="" message="" prev=null at
    [ -d "$GROWTH_STATE_DIR" ] && command -v jq >/dev/null 2>&1 || return 0
    err=$(mktemp) || return 0
    at=$(date -u +%Y-%m-%dT%H:%M:%SZ)
    if ! list=$(copies_json "$remote" "$err"); then
        load_destination
        explain_error "$err" read
        code=${ERR_CODE:-unknown} message=$ERR_MSG list='null'
        if [ -f "$file" ] && [ ! -L "$file" ] && [ -O "$file" ]; then prev=$(jq -c 'if type == "object" then {at: .updated_at, copies: .copies} else null end' "$file" 2>/dev/null) || prev=null; fi
    fi
    rm -f "$err"
    tmp=$(mktemp "$GROWTH_STATE_DIR/.tmp.XXXXXX" 2>/dev/null) || return 0
    if jq -n --arg at "$at" --arg code "$code" --arg msg "$message" --argjson list "$list" --argjson prev "${prev:-null}" '
        if $list != null then {version: 1, updated_at: $at, copies: ($list | .[:400]), error: null}
        else {version: 1, updated_at: ($prev.at // null), copies: ($prev.copies // null), error: {code: $code, message: $msg, at: $at}} end' \
        >"$tmp" 2>/dev/null && chmod 0644 "$tmp" && mv -fT "$tmp" "$file" 2>/dev/null; then
        return 0
    fi
    rm -f "$tmp"
    return 0
}
