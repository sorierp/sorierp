#!/bin/bash
# maravento.com
#
################################################################################
#
# sorientorno -- lector de la configuración de SORI
# FILE: herramientas/sorientorno.sh
#
# USO:
# COMANDO                     ACCION
# source sorientorno.sh       Cargar los ajustes compartidos del entorno
#
################################################################################

cargar_entorno_sori() {
    local archivo_conf="$1" claves_permitidas="$2" clave_entorno valor_entorno linea_entorno
    while IFS= read -r linea_entorno || [[ -n "$linea_entorno" ]]; do
        [[ "$linea_entorno" =~ ^[[:space:]]*[#] ]] && continue
        [[ "$linea_entorno" =~ ^[[:space:]]*$ ]] && continue
        clave_entorno="${linea_entorno%%=*}"
        valor_entorno="${linea_entorno#*=}"
        if [[ ! "$linea_entorno" =~ ^([A-Z][A-Z0-9_]*)= ]] \
           || [[ "$valor_entorno" == [[:space:]\"\']* ]] \
           || [[ "$valor_entorno" == *[[:space:]\"\'] ]]; then
            registrar "ERROR: línea mal formada en $(basename "$archivo_conf") -abortar"
            exit 1
        fi
        [[ "|$claves_permitidas|" == *"|$clave_entorno|"* ]] || continue
        printf -v "$clave_entorno" '%s' "$valor_entorno"
    done < "$archivo_conf"
}

