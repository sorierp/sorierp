#!/bin/bash
# maravento.com
#
################################################################################
#
# sorirespaldo -- respaldo de la base de datos y la configuración de SORI
# FILE: herramientas/sorirespaldo.sh
#
# USO:
# COMANDO                              ACCION
# sudo bash sorirespaldo.sh              Crear un respaldo ahora
# sudo bash sorirespaldo.sh --instalar   Registrar la entrada de cron mensual
# sudo bash sorirespaldo.sh --desinstalar Quitar la entrada de cron (conserva los archivos)
#
# REGISTRO: /var/log/sori.log
#
################################################################################

set -euo pipefail

# verificar root
if [ "$(command -p id -u)" != "0" ]; then
    echo "$(command -p date '+%Y-%m-%d %H:%M:%S') ERROR: Este script debe ejecutarse como root -abortar" >&2
    exit 1
fi

# ------------------------------------------------------------------------------
# REQUISITOS
# ------------------------------------------------------------------------------

# PATH para cron
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

# registro
archivo_log="/var/log/sori.log"
registrar() {
    local mensaje_log="$(date '+%Y-%m-%d %H:%M:%S') $1"
    echo "$mensaje_log" >> "$archivo_log" 2>/dev/null || true
    if [[ "$1" == ERROR:* ]]; then
        echo "$mensaje_log" >&2
    else
        echo "$mensaje_log"
    fi
}

# evitar ejecuciones simultáneas
bloqueo_script="/var/lock/$(basename "$0" .sh).lock"
(umask 077; : >> "$bloqueo_script") || {
    echo "$(date '+%Y-%m-%d %H:%M:%S') ERROR: no se puede abrir $(basename "$bloqueo_script") -abortar" >&2
    exit 1
}
exec 200>"$bloqueo_script"
if ! flock -n 200; then
    registrar "ERROR: el script $(basename "$0") ya se está ejecutando -abortar"
    exit 1
fi

# dependencias
for paquete_dep in zip coreutils findutils util-linux cron diffutils grep mariadb-client; do
    if [[ "$(dpkg-query -W -f='${Status}' "$paquete_dep" 2>/dev/null)" != *"ok installed"* ]]; then
        registrar "ERROR: la dependencia '$paquete_dep' no está instalada -abortar"
        exit 1
    fi
done

# ------------------------------------------------------------------------------
# VARIABLES
# ------------------------------------------------------------------------------

sori_entorno="/etc/sori/sori.env"
ruta_instalada="/var/www/sori/herramientas/$(basename "$0")"

# ------------------------------------------------------------------------------
# FUNCIONES
# ------------------------------------------------------------------------------

# Mensual es el mínimo, no una recomendación: existe para que un
# sistema sin tocar tenga siempre una copia reciente. Ejecútelo a mano antes de cualquier cambio.
# CRON_D
# Reemplaza una tarea; conserva las demás tareas del proyecto y serializa a quienes escriben.
cron_d_fijar() (
    local patron="$1" linea="$2"
    local archivo_cron="/etc/cron.d/sori"
    local cron_temporal cron_estado

    [ -n "$patron" ] || return 1
    [ ! -L "$archivo_cron" ] || return 1
    [ ! -e "$archivo_cron" ] || [ -f "$archivo_cron" ] || return 1
    [ ! -L "${archivo_cron}.lock" ] || return 1
    (umask 077; : >> "${archivo_cron}.lock") || return 1
    exec 201>"${archivo_cron}.lock" || return 1
    flock -x 201 || return 1
    if [ -e "${archivo_cron}.update-disabled" ] && [ "${UPDATE_CRON_OWNER:-}" != "$$" ]; then
        return 1
    fi

    cron_temporal=$(mktemp "${archivo_cron}.XXXXXX") || return 1
    trap 'rm -f -- "$cron_temporal"' EXIT
    if [ -f "$archivo_cron" ]; then
        grep -vF -- "$patron" "$archivo_cron" > "$cron_temporal" || {
            cron_estado=$?
            [ "$cron_estado" -eq 1 ] || return 1
        }
    fi
    if [ -n "$linea" ]; then
        printf '%s\n' "$linea" >> "$cron_temporal" || return 1
    fi
    if [ -s "$cron_temporal" ]; then
        chmod 644 "$cron_temporal" && chown root:root "$cron_temporal" || return 1
        mv -fT -- "$cron_temporal" "$archivo_cron" || return 1
    else
        rm -f -- "$archivo_cron" || return 1
    fi
)

registrar_cron() {
        # Primero se despliega a sí mismo: la entrada de cron debe apuntar a una ruta que exista,
        # sin importar si se ejecutó desde el repositorio o desde su ubicación final.
    local ruta_script
    ruta_script="$(readlink -f "$0")"
    if [ "$ruta_script" != "$ruta_instalada" ]; then
        if ! mkdir -p "$(dirname "$ruta_instalada")"; then
            registrar "ERROR: no se puede crear $(dirname "$ruta_instalada") -abortar"
            exit 1
        fi
        install -m 644 -o root -g root "$(dirname "$ruta_script")/sorientorno.sh" "$(dirname "$ruta_instalada")/sorientorno.sh" \
            || { registrar "ERROR: no se puede desplegar sorientorno.sh -abortar"; exit 1; }
        cmp -s -- "$(dirname "$ruta_script")/sorientorno.sh" "$(dirname "$ruta_instalada")/sorientorno.sh" \
            || { registrar "ERROR: origen y destino no coinciden: sorientorno.sh -abortar"; exit 1; }
        install -m 750 -o root -g root "$ruta_script" "$ruta_instalada" \
            || { registrar "ERROR: no se puede desplegar $(basename "$ruta_instalada") -abortar"; exit 1; }
        cmp -s -- "$ruta_script" "$ruta_instalada" \
            || { registrar "ERROR: origen y destino no coinciden: $(basename "$ruta_instalada") -abortar"; exit 1; }
        registrar "INFO: desplegado en $ruta_instalada"
    fi

    cron_d_fijar "$ruta_instalada" "@monthly root $ruta_instalada" || { registrar "ERROR: no se puede escribir el cron del proyecto -abortar"; return 1; }
    registrar "INFO: sorirespaldo cron de respaldo registrado, corre @monthly"
}

quitar_cron() {
    cron_d_fijar "$ruta_instalada" "" || { registrar "ERROR: no se puede escribir el cron del proyecto -abortar"; return 1; }
    registrar "INFO: sorirespaldo cron de respaldo eliminado, se conservan los archivos"
}

# ------------------------------------------------------------------------------
# ENTORNO
# ------------------------------------------------------------------------------

# PERMISOS
# Propietario y modo de cada .env que lee este script
especificaciones_entorno=("$sori_entorno root:www-data 640")
for especificacion_entorno in "${especificaciones_entorno[@]}"; do
    read -r ruta_entorno propietario_esperado permisos_esperados <<< "$especificacion_entorno"
    if [ ! -f "$ruta_entorno" ]; then
        registrar "ERROR: $(basename "$ruta_entorno") no existe -abortar"
        exit 1
    fi
    propietario_actual=$(stat -c '%U:%G' "$ruta_entorno" 2>/dev/null)
    permisos_actuales=$(stat -c '%a' "$ruta_entorno" 2>/dev/null)
    if [[ "$propietario_actual" != "$propietario_esperado" ]] \
       || [[ "$permisos_actuales" != "$permisos_esperados" ]]; then
        if chown "$propietario_esperado" "$ruta_entorno" 2>/dev/null \
           && chmod "$permisos_esperados" "$ruta_entorno" 2>/dev/null; then
            registrar "INFO: $(basename "$ruta_entorno") permisos corregidos -corregido"
        else
            registrar "ERROR: no se pueden corregir los permisos de $(basename "$ruta_entorno") -abortar"
            exit 1
        fi
    fi
done
unset especificaciones_entorno especificacion_entorno ruta_entorno propietario_esperado permisos_esperados
unset propietario_actual permisos_actuales

# CARGAR_CONF
if ! source "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/sorientorno.sh" 2>/dev/null; then
    registrar "ERROR: no se puede cargar sorientorno.sh -abortar"
    exit 1
fi
claves_entorno='RESPALDO_DIR'
# CARGAR
cargar_entorno_sori "$sori_entorno" "$claves_entorno" || { registrar "ERROR: no se puede cargar sori.env -abortar"; exit 1; }

dir_respaldo="/etc/bak/sori"
if [[ "${RESPALDO_DIR:-}" != "$dir_respaldo" ]] \
   || [[ "$(readlink -m -- "$dir_respaldo")" != "$dir_respaldo" ]]; then
    registrar "ERROR: RESPALDO_DIR debe ser $dir_respaldo -abortar"
    exit 1
fi
zip_respaldo="${dir_respaldo}/sorirespaldo_$(date +%Y%m%d_%H%M%S).zip"

# Inicio
case "${1:-}" in
    --instalar)
        registrar "INFO: sorirespaldo inicio..."
        registrar_cron || exit 1
        registrar "INFO: sorirespaldo listo"
        exit 0
        ;;
    --desinstalar)
        registrar "INFO: sorirespaldo inicio..."
        quitar_cron || exit 1
        registrar "INFO: sorirespaldo listo"
        exit 0
        ;;
    "")
        registrar "INFO: sorirespaldo inicio..."
        ;;
    *)
        registrar "ERROR: opción no válida -abortar"
        echo "Uso: $(basename "$0") [--instalar|--desinstalar]"
        echo "Sin argumentos: crea un respaldo"
        exit 1
        ;;
esac

# ------------------------------------------------------------------------------
# RESPALDO
# ------------------------------------------------------------------------------

if ! install -d -m 700 -o root -g root "$dir_respaldo"; then
    registrar "ERROR: no se puede crear RESPALDO_DIR desde $(basename "$sori_entorno") -abortar"
    exit 1
fi

# Los archivos del proyecto y la configuración del sistema se listan de forma explícita
# para poder restaurar el estado del proyecto. Las bases de datos entran como volcados SQL.
lista_respaldo=()
for item_respaldo in \
    /etc/sori \
    /etc/cron.d/sori \
    /etc/apache2/sites-available/sori.conf \
    /etc/apache2/sites-enabled/sori.conf \
    /var/www/sori
do
    if [ -e "$item_respaldo" ]; then
        lista_respaldo+=("$item_respaldo")
    else
        registrar "INFO: $(basename "$item_respaldo") no está presente"
    fi
done

if (( ${#lista_respaldo[@]} == 0 )); then
    registrar "ERROR: no se encuentran las rutas de instalación de SORI -abortar"
    exit 1
fi

# Vuelca la base de control y cada base de datos de cliente. Los volcados esperan en una
# carpeta temporal que se elimina en cualquier salida.
dir_volcado="$(mktemp -d /var/tmp/sorirespaldo.XXXXXX)" || {
    registrar "ERROR: no se puede crear la carpeta de volcados -abortar"
    exit 1
}
trap 'rm -rf -- "$dir_volcado"' EXIT
mapfile -t lista_bd < <(mariadb -N -e "SHOW DATABASES" 2>/dev/null \
    | grep -E '^sori(_[a-z][a-z0-9]{1,29})?$')
if (( ${#lista_bd[@]} == 0 )); then
    registrar "ERROR: no se encuentran las bases de datos de SORI -abortar"
    exit 1
fi
for bd_nombre in "${lista_bd[@]}"; do
    if ! (umask 077; mariadb-dump --single-transaction --routines --triggers \
            --events --default-character-set=utf8mb4 --databases "$bd_nombre" \
            > "${dir_volcado}/${bd_nombre}.sql") 2>/dev/null; then
        registrar "ERROR: no se puede volcar la base de datos $bd_nombre -abortar"
        exit 1
    fi
done
registrar "INFO: ${#lista_bd[@]} bases de datos volcadas"
lista_respaldo+=("$dir_volcado")

# Se arma con el nombre .part para que zip siempre empiece desde cero y para que una
# ejecución fallida solo pueda borrar su propio trabajo. El archivo toma su nombre final
# cuando zip termina bien, lo que además evita que la retención vea uno parcial.
parte_respaldo="${zip_respaldo}.part"
trap 'rm -f -- "$parte_respaldo"; rm -rf -- "$dir_volcado"; registrar "ERROR: respaldo interrumpido -abortar"; exit 130' INT
if (
    umask 077
    if [[ -t 2 ]] && salida_zip=$(mktemp); then
        printf 'Comprimiendo' >&2
        while sleep 1; do printf '.' >&2; done &
        pid_progreso=$!
        trap '
            kill "$pid_progreso" 2>/dev/null || true
            wait "$pid_progreso" 2>/dev/null || true
            printf "\n" >&2
            cat -- "$salida_zip" >&2
            rm -f -- "$salida_zip"
        ' EXIT
        zip -r -q -y "$parte_respaldo" "${lista_respaldo[@]}" >"$salida_zip" 2>&1
    else
        zip -r -q -y "$parte_respaldo" "${lista_respaldo[@]}"
    fi
); then
    trap - INT
    chmod 600 "$parte_respaldo"
    if ! mv -fT -- "$parte_respaldo" "$zip_respaldo"; then
        rm -f "$parte_respaldo"
        registrar "ERROR: no se puede renombrar a $(basename "$zip_respaldo") -abortar"
        exit 1
    fi
    registrar "INFO: respaldo escrito en $(basename "$zip_respaldo")"

    if [[ "$(readlink -m -- "$dir_respaldo")" != "$dir_respaldo" ]]; then
        registrar "ERROR: RESPALDO_DIR debe ser $dir_respaldo -abortar"
        exit 1
    fi
    # conservar solo las últimas 3
    patron_respaldo=".*/sorirespaldo_[0-9]{8}_[0-9]{6}[.]zip"
    retencion_ok=1
    find "$dir_respaldo" -mindepth 1 -maxdepth 1 -regextype posix-extended \
        \( ! -type f -o ! -regex "$patron_respaldo" \) -exec rm -rf -- {} + || retencion_ok=0
    find "$dir_respaldo" -mindepth 1 -maxdepth 1 -regextype posix-extended \
        -type f -regex "$patron_respaldo" -print0 |
        sort -z | head -z -n -3 | xargs -0 -r rm -f -- || retencion_ok=0
    (( retencion_ok )) || registrar "ADVERTENCIA: retención de respaldos incompleta -alerta"
else
    estado_zip=$?
    trap - INT
    rm -f "$parte_respaldo"
    registrar "ERROR: falló zip ($estado_zip): $(basename "$zip_respaldo") -abortar"
    exit 1
fi

# ------------------------------------------------------------------------------
# FIN
# ------------------------------------------------------------------------------

registrar "INFO: sorirespaldo listo"
