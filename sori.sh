#!/bin/bash
# maravento.com
#
################################################################################
#
# sori -- instalador de SORI
# FILE: sori.sh
#
# USO:
# COMANDO                                ACCION
# sudo bash sori.sh               Mostrar el menú
# sudo bash sori.sh --instalar    Instalar
# sudo bash sori.sh --actualizar  Actualizar
# sudo bash sori.sh --desinstalar Desinstalar
#
# REGISTRO: sorinstalar.log (junto al script)
#
################################################################################

set -uo pipefail

# verificar root
if [ "$(id -u)" != "0" ]; then
    echo "$(date '+%Y-%m-%d %H:%M:%S') ERROR: Este script debe ejecutarse como root -abortar" >&2
    exit 1
fi

# ------------------------------------------------------------------------------
# REQUISITOS
# ------------------------------------------------------------------------------

# registro
dir_script="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
archivo_log="${dir_script}/sorinstalar.log"
{ > "$archivo_log"; } 2>/dev/null || true
registrar() {
    local msg="$(date '+%Y-%m-%d %H:%M:%S') $1"
    echo "$msg" >> "$archivo_log" 2>/dev/null || true
    if [[ "$1" == ERROR:* ]]; then echo "$msg" >&2; else echo "$msg"; fi
}
informar() { registrar "INFO: $*"; }
advertir() { registrar "ADVERTENCIA: $*"; }
fallar()  { registrar "ERROR: $*"; }
abortar() { fallar "$*"; exit 1; }

# evitar ejecuciones simultáneas
bloqueo_script="/var/lock/$(basename "$0" .sh).lock"
(umask 077; : >> "$bloqueo_script")
exec 200>"$bloqueo_script"
if ! flock -n 200; then
    registrar "ERROR: el script $(basename "$0") ya se está ejecutando -abortar"
    exit 1
fi

# dependencias
for cmd_dep in apt-get dpkg dpkg-query systemctl openssl ss; do
    if ! command -v "$cmd_dep" >/dev/null 2>&1; then
        registrar "ERROR: la dependencia '$cmd_dep' no está instalada -abortar"
        exit 1
    fi
done

# verificar interfaces con IPv4
listar_interfaces() {
    ip -br link show 2>/dev/null | awk '$1 != "lo" {sub(/@.*/, "", $1); printf "%s %s\n", $1, ($2 == "UP") ? "UP" : "DOWN"}'
}

listar_interfaces_ipv4() {
    local interfaz estado
    while read -r interfaz estado; do
        [ "$estado" = UP ] || continue
        if ip -4 -o addr show dev "$interfaz" scope global 2>/dev/null \
            | awk '$4 != "" {found=1} END {exit !found}'; then
            printf '%s\n' "$interfaz"
        fi
    done < <(listar_interfaces)
}

verificar_interfaces_ipv4() {
    local max_intentos=24 intento=1

    while (( intento <= max_intentos )); do
        if [ -n "$(listar_interfaces_ipv4)" ]; then
            return 0
        fi
        if (( intento == 1 )); then
            registrar "INFO: esperando una interfaz con IPv4..."
        fi
        intento=$((intento + 1))
        sleep 5
    done

    registrar "ERROR: no hay interfaz con IPv4 -abortar"
    exit 1
}

# verificar internet
verificar_internet() {
    local max_intentos=24 intento=1

    while (( intento <= max_intentos )); do
        if getent hosts www.google.com >/dev/null 2>&1; then
            return 0
        fi
        if (( intento == 1 )); then
            registrar "INFO: esperando internet..."
        fi
        intento=$((intento + 1))
        sleep 5
    done

    registrar "ERROR: sin conexión a internet -abortar"
    exit 1
}

# ------------------------------------------------------------------------------
# VARIABLES
# ------------------------------------------------------------------------------

origen_web="${dir_script}/web"
origen_bd="${dir_script}/bd"
origen_herramientas="${dir_script}/herramientas"
dir_instalacion="/var/www/sori"
dir_conf="/etc/sori"
archivo_entorno="${dir_conf}/sori.env"
archivo_vhost="/etc/apache2/sites-available/sori.conf"
puerto_interfaz="10600"
bd_nombre="sori"
bd_usuario="sori"
bd_socket="/run/mysqld/mysqld.sock"
dir_respaldo="/etc/bak/sori"
# Ajustes que se escriben en sori.env con estos valores por defecto
ajustes_entorno=(SESION_TIEMPO_MAX=7200 INGRESO_INTENTOS_MAX=5 INGRESO_VENTANA_MINUTOS=10
              INGRESO_INTENTOS_DIAS=1 DETALLE_FILAS_LIMITE=500)
# Paquetes que necesita el proyecto: servidor web, PHP, base de datos, lector de Access, herramientas de respaldo
paquetes_proyecto=(apache2 libapache2-mod-php php-cli php-mysql mariadb-server mariadb-client
              mdbtools curl zip cron)

# ------------------------------------------------------------------------------
# FUNCIONES
# ------------------------------------------------------------------------------

reintentar_cmd() {
    [ "$#" -ge 2 ] || return 2
    local etiqueta_reintento="$1" intento_reintento estado_reintento
    shift
    for intento_reintento in 1 2 3; do
        if "$@"; then
            return 0
        else
            estado_reintento=$?
        fi
        [ "$intento_reintento" -lt 3 ] || return "$estado_reintento"
        if declare -F registrar >/dev/null; then
            registrar "INFO: $etiqueta_reintento: reintento $((intento_reintento + 1))/3" >&2
        else
            printf '%s INFO: %s: retry %s/3\n' \
                "$(date '+%Y-%m-%d %H:%M:%S')" "$etiqueta_reintento" \
                "$((intento_reintento + 1))" >&2
        fi
        sleep 5
    done
}

# Hace una pregunta donde Enter significa no
preguntar_no() {
    local respuesta_no
    read -r -p "$1 [s/N]: " respuesta_no
    case "${respuesta_no:-n}" in
        s|S|y|Y) return 0 ;;
        *) return 1 ;;
    esac
}

# El proyecto está instalado cuando existe cualquiera de sus rutas
esta_instalado() {
    [ -d "$dir_instalacion" ] || [ -f "$archivo_entorno" ] || [ -f "$archivo_vhost" ]
}

# Verifica que existan en el repositorio todos los archivos que necesita la copia del código
verificar_origenes() {
    local item_origen
    for item_origen in "${origen_web}/aplicacion/abono.php" \
                       "${origen_web}/aplicacion/biblioteca.php" \
                       "${origen_web}/aplicacion/compra.php" \
                       "${origen_web}/aplicacion/consultas_modulos.php" \
                       "${origen_web}/aplicacion/contabilidad.php" \
                       "${origen_web}/aplicacion/devolucion_compra.php" \
                       "${origen_web}/aplicacion/devolucion_venta.php" \
                       "${origen_web}/aplicacion/escritura.php" \
                       "${origen_web}/aplicacion/factura.php" \
                       "${origen_web}/aplicacion/informe_exportar.php" \
                       "${origen_web}/aplicacion/informes.php" \
                       "${origen_web}/aplicacion/modulos.php" \
                       "${origen_web}/aplicacion/pago_proveedor.php" \
                       "${origen_web}/aplicacion/pantallas.php" \
                       "${origen_web}/aplicacion/pedido.php" \
                       "${origen_web}/aplicacion/producto.php" \
                       "${origen_web}/aplicacion/tercero.php" \
                       "${origen_web}/aplicacion/vistas/abono_nuevo.php" \
                       "${origen_web}/aplicacion/vistas/admin.php" \
                       "${origen_web}/aplicacion/vistas/compra_nueva.php" \
                       "${origen_web}/aplicacion/vistas/contabilidad_formulario.php" \
                       "${origen_web}/aplicacion/vistas/detalle.php" \
                       "${origen_web}/aplicacion/vistas/devolucion_compra_nueva.php" \
                       "${origen_web}/aplicacion/vistas/devolucion_venta_nueva.php" \
                       "${origen_web}/aplicacion/vistas/diseno.php" \
                       "${origen_web}/aplicacion/vistas/documento_nuevo.php" \
                       "${origen_web}/aplicacion/vistas/informes.php" \
                       "${origen_web}/aplicacion/vistas/ingreso.php" \
                       "${origen_web}/aplicacion/vistas/inicio.php" \
                       "${origen_web}/aplicacion/vistas/lista.php" \
                       "${origen_web}/aplicacion/vistas/pago_proveedor_nuevo.php" \
                       "${origen_web}/aplicacion/vistas/pendiente.php" \
                       "${origen_web}/aplicacion/vistas/producto_formulario.php" \
                       "${origen_web}/aplicacion/vistas/tercero_formulario.php" \
                       "${origen_web}/publico/index.php" \
                       "${origen_web}/publico/recursos/contabilidad.js" \
                       "${origen_web}/publico/recursos/documento.js" \
                       "${origen_web}/publico/recursos/sori.css" \
                       "${origen_web}/publico/recursos/sori.js" \
                       "${origen_web}/publico/recursos/tercero.js" \
                       "${origen_bd}/esquema.sql" \
                       "${origen_bd}/control.sql" \
                       "${origen_herramientas}/sorientorno.sh" \
                       "${origen_herramientas}/sorimigrar.php" \
                       "${origen_herramientas}/sorirespaldo.sh"; do
        [ -f "$item_origen" ] || abortar "el origen no es un archivo: $(basename "$item_origen") -abortar"
    done
}

# Copia el código. Aquí nunca se tocan el .env ni las bases de datos.
copiar_codigo() {
    install -d -m 755 "$dir_instalacion" || abortar "no se puede crear $dir_instalacion -abortar"
    rm -rf "${dir_instalacion}/publicoo" "${dir_instalacion}/aplicacion" "${dir_instalacion}/bd" "${dir_instalacion}/herramientas"
    cp -a "${origen_web}/publico" "${origen_web}/aplicacion" "$origen_bd" "$origen_herramientas" "${dir_instalacion}/" \
        || abortar "no se puede copiar el código a $dir_instalacion -abortar"
    chown -R root:root "$dir_instalacion"
    chmod -R go-w "$dir_instalacion"
    chmod 750 "${dir_instalacion}/herramientas/sorirespaldo.sh" || abortar "no se pueden fijar los permisos del script de respaldo -abortar"
    informar "actualizado ${dir_instalacion}"
}

# Ejecuta SQL como administrador de la base de datos por el socket local
sql_admin() {
    mariadb "$@"
}

# Zona horaria del servidor: las fechas siguen el lugar donde trabaja la empresa
detectar_zona_horaria() {
    local zona
    zona=$(timedatectl show -p Timezone --value 2>/dev/null) || zona=""
    [[ "$zona" =~ ^[A-Za-z0-9_+-]+(/[A-Za-z0-9_+-]+)*$ ]] || abortar "no se puede detectar la zona horaria del servidor -abortar"
    echo "$zona"
}

escribir_entorno() {
    local bd_clave="$1" zona_servidor
    zona_servidor=$(detectar_zona_horaria) || exit 1
    install -d -m 750 -o root -g www-data "$dir_conf" || abortar "no se puede crear $dir_conf -abortar"
    cat > "$archivo_entorno" <<EOF
# =============================================================================
# Base de datos
BD_SOCKET=${bd_socket}
BD_NOMBRE=${bd_nombre}
BD_USUARIO=${bd_usuario}
BD_CLAVE=${bd_clave}
# =============================================================================
# Ajustes
ZONA_HORARIA=${zona_servidor}
$(printf '%s\n' "${ajustes_entorno[@]}")
# Respaldo
RESPALDO_DIR=${dir_respaldo}
# =============================================================================
EOF
    chown root:www-data "$archivo_entorno"
    chmod 640 "$archivo_entorno"
    informar "sori.env escrito"
}

escribir_vhost() {
    cat > "$archivo_vhost" <<EOF
# Interfaz de SORI. Escucha solo en la máquina local; se publica con un túnel.
Listen 127.0.0.1:${puerto_interfaz}
<VirtualHost 127.0.0.1:${puerto_interfaz}>
    ServerName localhost
    DocumentRoot ${dir_instalacion}/publico
    <Directory ${dir_instalacion}/publico>
        Options -Indexes -MultiViews
        AllowOverride None
        Require all granted
        FallbackResource /index.php
    </Directory>
    <IfModule mod_php.c>
        php_admin_flag display_errors off
        php_admin_flag expose_php off
    </IfModule>
    ErrorLog \${APACHE_LOG_DIR}/sori-error.log
    CustomLog \${APACHE_LOG_DIR}/sori-access.log combined
</VirtualHost>
EOF
    informar "sori.conf escrito"
}

recargar_apache() {
    apache2ctl configtest >/dev/null 2>&1 || abortar "falló la prueba de configuración de apache2 -abortar"
    systemctl reload apache2 || abortar "no se puede recargar apache2 -abortar"
}

# Instala los paquetes que necesita el proyecto y aún faltan
instalar_paquetes() {
    local paquetes_faltantes=() nombre_paquete comando_red
    for nombre_paquete in "${paquetes_proyecto[@]}"; do
        [ "$(dpkg-query -W -f='${db:Status-Status}' "$nombre_paquete" 2>/dev/null)" = "installed" ] || paquetes_faltantes+=("$nombre_paquete")
    done
    if [ "${#paquetes_faltantes[@]}" -gt 0 ]; then
        for comando_red in ip awk getent; do
            if ! command -v "$comando_red" >/dev/null 2>&1; then
                abortar "falta el comando de red '$comando_red' -abortar"
            fi
        done
        verificar_interfaces_ipv4
        verificar_internet
        reintentar_cmd "actualizar índice de paquetes" apt-get update -qq \
            || abortar "no se puede actualizar el índice de paquetes -abortar"
        reintentar_cmd "instalar paquetes" env DEBIAN_FRONTEND=noninteractive \
            apt-get install -y -qq "${paquetes_faltantes[@]}" \
            || abortar "falló la instalación de paquetes -abortar"
        informar "paquetes instalados: ${paquetes_faltantes[*]}"
    fi
}

hacer_instalar() {
    # ¿Ya está instalado? Se verifica antes que cualquier otra cosa
    if esta_instalado; then
        abortar "SORI ya está instalado; use --actualizar o --desinstalar -abortar"
    fi
    verificar_origenes
    if ss -ltnH "sport = :${puerto_interfaz}" | grep -q .; then
        abortar "el puerto ${puerto_interfaz} ya está en uso -abortar"
    fi

    # Paquetes
    instalar_paquetes

    # Base de datos
    systemctl is-active --quiet mariadb || systemctl enable --now mariadb \
        || abortar "no se puede iniciar mariadb -abortar"
    local bd_clave clave_admin hash_admin
    bd_clave="$(openssl rand -hex 16)"
    clave_admin="$(openssl rand -hex 8)"
    sql_admin <<EOF || abortar "no se puede crear el usuario de la base de datos -abortar"
CREATE DATABASE IF NOT EXISTS \`${bd_nombre}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE OR REPLACE USER '${bd_usuario}'@'localhost' IDENTIFIED BY '${bd_clave}';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${bd_nombre}\`.* TO '${bd_usuario}'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${bd_nombre}\\_%\`.* TO '${bd_usuario}'@'localhost';
FLUSH PRIVILEGES;
EOF
    sql_admin "$bd_nombre" < "${origen_bd}/control.sql" \
        || abortar "no se pueden crear las tablas de control -abortar"
    hash_admin="$(php -r 'echo password_hash(trim(fgets(STDIN)), PASSWORD_DEFAULT);' <<< "$clave_admin")"
    [ -n "$hash_admin" ] || abortar "no se puede cifrar la clave del administrador -abortar"
    sql_admin "$bd_nombre" <<EOF || abortar "no se puede crear el administrador -abortar"
INSERT INTO sori_usuarios (cliente_id, usuario, nombre, clave_hash, rol)
VALUES (NULL, 'admin', 'Administrador', '${hash_admin}', 'admin');
EOF
    informar "base de datos ${bd_nombre} creada"

    # Archivos y configuración
    copiar_codigo
    escribir_entorno "$bd_clave"
    bash "${dir_instalacion}/herramientas/sorirespaldo.sh" --instalar \
        || abortar "no se puede registrar el cron de respaldo -abortar"

    # Apache
    escribir_vhost
    a2ensite sori >/dev/null || abortar "no se puede habilitar el sitio -abortar"
    recargar_apache
    if ! curl -fsS -o /dev/null --retry 5 --retry-connrefused --retry-delay 1 \
            "http://127.0.0.1:${puerto_interfaz}/ingresar"; then
        abortar "la interfaz no responde en el puerto ${puerto_interfaz} -abortar"
    fi
    informar "sori instalado"
    echo "clave de admin: ${clave_admin}"
}

hacer_actualizar() {
    esta_instalado || abortar "SORI no está instalado; use --instalar -abortar"
    verificar_origenes
    [ -w "$dir_instalacion" ] || abortar "destino sin permiso de escritura: $dir_instalacion -abortar"
    [ -f "$archivo_entorno" ] || abortar "el destino no es un archivo: $(basename "$archivo_entorno") -abortar"

    instalar_paquetes
    bash "${origen_herramientas}/sorirespaldo.sh" || abortar "falló el respaldo -abortar"
    copiar_codigo
    bash "${dir_instalacion}/herramientas/sorirespaldo.sh" --instalar \
        || abortar "no se puede registrar el cron de respaldo -abortar"
    sql_admin "$bd_nombre" < "${origen_bd}/control.sql" \
        || abortar "no se pueden actualizar las tablas de control -abortar"
    recargar_apache
    informar "sori actualizado"
}

hacer_desinstalar() {
    esta_instalado || abortar "SORI no está instalado -abortar"

    if ! preguntar_no "¿Eliminar SORI?"; then
        informar "desinstalación cancelada"
        return 0
    fi

    bash "${dir_instalacion}/herramientas/sorirespaldo.sh" --desinstalar || advertir "no se puede quitar el cron de respaldo -alerta"
    a2dissite sori >/dev/null 2>&1 || true
    rm -f "$archivo_vhost"
    if apache2ctl configtest >/dev/null 2>&1; then
        systemctl reload apache2 || advertir "no se puede recargar apache2 -alerta"
    fi
    rm -rf "$dir_instalacion" "$dir_conf"

    # Los datos del cliente se eliminan solo con una confirmación aparte y explícita
    local lista_bd_cliente
    lista_bd_cliente="$(sql_admin -N -e "SHOW DATABASES LIKE '${bd_nombre}\\_%'" 2>/dev/null; \
                     sql_admin -N -e "SHOW DATABASES LIKE '${bd_nombre}'" 2>/dev/null)"
    if [ -n "$lista_bd_cliente" ]; then
        if preguntar_no "Eliminar las bases de datos ($(echo "$lista_bd_cliente" | paste -sd' ')) y el usuario ${bd_usuario}?"; then
            local item_bd
            while IFS= read -r item_bd; do
                sql_admin -e "DROP DATABASE \`${item_bd}\`" \
                    || abortar "no se puede eliminar la base de datos ${item_bd} -abortar"
            done <<< "$lista_bd_cliente"
            sql_admin -e "DROP USER IF EXISTS '${bd_usuario}'@'localhost'" || true
            informar "bases de datos eliminadas"
        else
            informar "bases de datos conservadas"
        fi
    fi
    informar "sori desinstalado"
}

# ------------------------------------------------------------------------------
# MENU
# ------------------------------------------------------------------------------

# Menú interactivo que se muestra cuando el script corre sin argumentos
mostrar_menu() {
    while true; do
        echo ""
        echo "==== Menú de instalación de SORI ===="
        echo "1) Instalar"
        echo "2) Actualizar"
        echo "3) Desinstalar"
        echo "4) Salir"
        read -r -p "Seleccione una opción [4]: " opcion_menu
        echo ""
        opcion_menu="${opcion_menu:-4}"
        case "$opcion_menu" in
            1) hacer_instalar || exit 1; break ;;
            2) hacer_actualizar || exit 1; break ;;
            3) hacer_desinstalar || exit 1; break ;;
            4) break ;;
            *) informar "opción no válida -reintentar" ;;
        esac
    done
}

# ------------------------------------------------------------------------------
# ACCIONES
# ------------------------------------------------------------------------------

informar "sorinstalar start..."

# Ejecuta la acción dada en la línea de comandos, o muestra el menú
case "${1:-}" in
    --instalar) hacer_instalar || exit 1 ;;
    --actualizar) hacer_actualizar || exit 1 ;;
    --desinstalar) hacer_desinstalar || exit 1 ;;
    "") mostrar_menu ;;
    *)
        fallar "opción no válida -abortar"
        echo "Uso: $(basename "$0") [--instalar|--actualizar|--desinstalar]"
        exit 1
        ;;
esac

# ------------------------------------------------------------------------------
# FIN
# ------------------------------------------------------------------------------

informar "sorinstalar done"
