#!/bin/bash
# maravento.com
#
################################################################################
#
# soribk -- database and configuration backup for SORI
# FILE: tools/soribk.sh
#
# USAGE:
# COMMAND                          ACTION
# sudo bash soribk.sh              Create a backup now
# sudo bash soribk.sh --install    Register the @monthly cron entry
# sudo bash soribk.sh --uninstall  Remove the cron entry (keeps archives)
# sudo bash soribk.sh --restore    Restore a backup chosen from the list
#
# LOG: /var/log/sori.log
#
################################################################################

set -euo pipefail

# root check
if [ "$(command -p id -u)" != "0" ]; then
    echo "$(command -p date '+%Y-%m-%d %H:%M:%S') ERROR: This script must be run as root -abort" >&2
    exit 1
fi

# ------------------------------------------------------------------------------
# REQUIREMENTS
# ------------------------------------------------------------------------------

# path for cron
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

# logging
log_file="/var/log/sori.log"
log() {
    local log_msg="$(date '+%Y-%m-%d %H:%M:%S') $1"
    echo "$log_msg" >> "$log_file" 2>/dev/null || true
    if [[ "$1" == ERROR:* ]]; then
        echo "$log_msg" >&2
    else
        echo "$log_msg"
    fi
}

# prevent overlapping runs
script_lock="/var/lock/$(basename "$0" .sh).lock"
(umask 077; : >> "$script_lock") || {
    echo "$(date '+%Y-%m-%d %H:%M:%S') ERROR: cannot open $(basename "$script_lock") -abort" >&2
    exit 1
}
exec 200>"$script_lock"
if ! flock -n 200; then
    log "ERROR: script $(basename "$0") is already running -abort"
    exit 1
fi

# dependencies
for dep_pkg in apache2 zip unzip coreutils findutils util-linux cron diffutils grep mariadb-client; do
    if [[ "$(dpkg-query -W -f='${Status}' "$dep_pkg" 2>/dev/null)" != *"ok installed"* ]]; then
        log "ERROR: dependency '$dep_pkg' is not installed -abort"
        exit 1
    fi
done

# ------------------------------------------------------------------------------
# VARIABLES
# ------------------------------------------------------------------------------

# validation - integer only; use directly with =~
UH_UINT='^(0|[1-9][0-9]*)$'

sori_env="/etc/sori/sori.env"
installed_path="/var/www/sori/tools/$(basename "$0")"
restore_tmp=""
apache_mark="/run/soribk.apache2"
# Entries a backup may hold; anything else stops the restore
restore_allowed='^(etc/sori/.*|etc/cron\.d/sori|etc/apache2/sites-(available|enabled)/sori\.conf|var/www/sori/.*|var/tmp/soribk\.[A-Za-z0-9]+/(sori(_[a-z][a-z0-9]{1,29})?\.sql)?)$'

# ------------------------------------------------------------------------------
# FUNCTIONS
# ------------------------------------------------------------------------------

# CRON_D
# Replace one task; retain other project tasks and serialize writers.
cron_d_set() (
    local match="$1" line="$2"
    local cron_file="/etc/cron.d/sori"
    local cron_tmp cron_status

    [ -n "$match" ] || return 1
    [ ! -L "$cron_file" ] || return 1
    [ ! -e "$cron_file" ] || [ -f "$cron_file" ] || return 1
    [ ! -L "${cron_file}.lock" ] || return 1
    (umask 077; : >> "${cron_file}.lock") || return 1
    exec 201>"${cron_file}.lock" || return 1
    flock -x 201 || return 1
    if [ -e "${cron_file}.update-disabled" ] && [ "${UPDATE_CRON_OWNER:-}" != "$$" ]; then
        return 1
    fi

    cron_tmp=$(mktemp "${cron_file}.XXXXXX") || return 1
    trap 'rm -f -- "$cron_tmp"' EXIT
    if [ -f "$cron_file" ]; then
        grep -vF -- "$match" "$cron_file" > "$cron_tmp" || {
            cron_status=$?
            [ "$cron_status" -eq 1 ] || return 1
        }
    fi
    if [ -n "$line" ]; then
        printf '%s\n' "$line" >> "$cron_tmp" || return 1
    fi
    if [ -s "$cron_tmp" ]; then
        chmod 644 "$cron_tmp" && chown root:root "$cron_tmp" || return 1
        mv -fT -- "$cron_tmp" "$cron_file" || return 1
    else
        rm -f -- "$cron_file" || return 1
    fi
)

# Monthly is the floor, not a recommendation: it exists so an untouched
# system still has a recent copy. Run it by hand before any change.
register_cron() {
    # Deploy itself first: the cron entry must point to a path that exists,
    # whether it ran from the repository or from its final location.
    local script_path
    script_path="$(readlink -f "$0")"
    if [ "$script_path" != "$installed_path" ]; then
        if ! mkdir -p "$(dirname "$installed_path")"; then
            log "ERROR: cannot create $(dirname "$installed_path") -abort"
            exit 1
        fi
        install -m 644 -o root -g root "$(dirname "$script_path")/sori_env.sh" "$(dirname "$installed_path")/sori_env.sh" \
            || { log "ERROR: cannot deploy sori_env.sh -abort"; exit 1; }
        cmp -s -- "$(dirname "$script_path")/sori_env.sh" "$(dirname "$installed_path")/sori_env.sh" \
            || { log "ERROR: src and dst do not match: sori_env.sh -abort"; exit 1; }
        install -m 750 -o root -g root "$script_path" "$installed_path" \
            || { log "ERROR: cannot deploy $(basename "$installed_path") -abort"; exit 1; }
        cmp -s -- "$script_path" "$installed_path" \
            || { log "ERROR: src and dst do not match: $(basename "$installed_path") -abort"; exit 1; }
        log "INFO: deployed to $installed_path"
    fi

    cron_d_set "$installed_path" "@monthly root $installed_path" || { log "ERROR: cannot write the project cron -abort"; return 1; }
    log "INFO: soribk backup cron registered, runs @monthly"
}

deregister_cron() {
    cron_d_set "$installed_path" "" || { log "ERROR: cannot write the project cron -abort"; return 1; }
    log "INFO: soribk backup cron removed, archives kept"
}

# Keep only the last 3 backups. --restore calls it at the end, so a failed
# restore never loses the chosen backup.
prune_backups() {
    if [[ "$(readlink -m -- "$backup_dir")" != "$backup_dir" ]]; then
        log "ERROR: BACKUP_DIR must be $backup_dir -abort"
        exit 1
    fi
    backup_pattern=".*/soribk_[0-9]{8}_[0-9]{6}[.]zip"
    retention_ok=1
    find "$backup_dir" -mindepth 1 -maxdepth 1 -regextype posix-extended \
        \( ! -type f -o ! -regex "$backup_pattern" \) -exec rm -rf -- {} + || retention_ok=0
    find "$backup_dir" -mindepth 1 -maxdepth 1 -regextype posix-extended \
        -type f -regex "$backup_pattern" -print0 |
        sort -z | head -z -n -3 | xargs -0 -r rm -f -- || retention_ok=0
    (( retention_ok )) || log "WARNING: backup retention incomplete -alert"
}

do_backup() {
    if ! install -d -m 700 -o root -g root "$backup_dir"; then
        log "ERROR: cannot create BACKUP_DIR from $(basename "$sori_env") -abort"
        exit 1
    fi

    # Project files and relevant system configuration are listed explicitly
    # so the project state can be restored. Databases are included as SQL dumps.
    backup_list=()
    for backup_item in \
        /etc/sori \
        /etc/cron.d/sori \
        /etc/apache2/sites-available/sori.conf \
        /var/www/sori
    do
        if [ -e "$backup_item" ]; then
            backup_list+=("$backup_item")
        else
            log "INFO: $backup_item not found"
        fi
    done

    if (( ${#backup_list[@]} == 0 )); then
        log "ERROR: cannot find SORI installation paths -abort"
        exit 1
    fi

    # Dump the control database and every client database. Dumps wait in a
    # temporary folder that is removed on any exit.
    dump_dir="$(mktemp -d /var/tmp/soribk.XXXXXX)" || {
        log "ERROR: cannot create the dump folder -abort"
        exit 1
    }
    trap 'rm -rf -- "$dump_dir" "$restore_tmp"' EXIT
    db_names="$(mariadb -N -e "SHOW DATABASES" 2>/dev/null)" || {
        log "ERROR: cannot find the SORI databases -abort"
        exit 1
    }
    mapfile -t db_list < <(grep -E '^sori(_[a-z][a-z0-9]{1,29})?$' <<< "$db_names")
    if (( ${#db_list[@]} == 0 )); then
        log "ERROR: cannot find the SORI databases -abort"
        exit 1
    fi
    for db_name in "${db_list[@]}"; do
        if ! (umask 077; mariadb-dump --single-transaction --routines --triggers \
                --events --default-character-set=utf8mb4 --databases "$db_name" \
                > "${dump_dir}/${db_name}.sql") 2>/dev/null; then
            log "ERROR: cannot dump database $db_name -abort"
            exit 1
        fi
    done
    log "INFO: ${#db_list[@]} databases dumped"
    backup_list+=("$dump_dir")

    # Build under a .part name so zip always starts from nothing, and so a failed
    # run can only ever delete its own work. The archive takes its final name once
    # zip has succeeded, which also keeps the retention glob from seeing a partial.
    while [[ -e "$backup_zip" || -L "$backup_zip" \
          || -e "${backup_zip}.part" || -L "${backup_zip}.part" ]]; do
        sleep 1
        backup_zip="${backup_dir}/soribk_$(date +%Y%m%d_%H%M%S).zip"
    done
    backup_part="${backup_zip}.part"
    trap 'rm -f -- "$backup_part"; rm -rf -- "$dump_dir" "$restore_tmp"; log "ERROR: backup interrupted -abort"; exit 130' INT
    if (
        umask 077
        if [[ -t 2 ]] && zip_output=$(mktemp); then
            printf 'Compressing' >&2
            # fd 200 is closed here so the orphan sleep cannot keep the lock after the script exits
            while sleep 1; do printf '.' >&2; done 200>&- &
            progress_pid=$!
            trap '
                kill "$progress_pid" 2>/dev/null || true
                wait "$progress_pid" 2>/dev/null || true
                printf "\n" >&2
                cat -- "$zip_output" >&2
                rm -f -- "$zip_output"
            ' EXIT
            zip -MM -r -q -y "$backup_part" "${backup_list[@]}" >"$zip_output" 2>&1
        else
            zip -MM -r -q -y "$backup_part" "${backup_list[@]}"
        fi
    ); then
        trap - INT
        chmod 600 "$backup_part"
        if ! mv -fT -- "$backup_part" "$backup_zip"; then
            rm -f "$backup_part"
            log "ERROR: cannot rename to $(basename "$backup_zip") -abort"
            exit 1
        fi
        log "INFO: backup written to $(basename "$backup_zip")"
    else
        zip_status=$?
        trap - INT
        rm -f "$backup_part"
        log "ERROR: zip failed ($zip_status): $(basename "$backup_zip") -abort"
        exit 1
    fi
}

# Restore one backup chosen from the list. A new backup is made first.
do_restore() {
    local copies=() copy_name stamp choice confirm entry i status
    local apache_was_active=0 dump_entries=() db_pass_sql
    local installed_lib="${installed_path%/*}/sori_env.sh"
    local excludes=('var/tmp/*')

    if [[ ! -t 0 ]]; then
        log "ERROR: restore needs an interactive terminal -abort"
        exit 1
    fi
    (umask 077; : >> /var/lock/sorisetup.lock)
    exec 204>>/var/lock/sorisetup.lock
    if ! flock -n 204; then
        log "ERROR: sorisetup.sh is running; try again later -abort"
        exit 1
    fi
    mapfile -t copies < <(find "$backup_dir" -mindepth 1 -maxdepth 1 -type f -regextype posix-extended \
        -regex '.*/soribk_[0-9]{8}_[0-9]{6}[.]zip' | sort -r)
    if (( ${#copies[@]} == 0 )); then
        log "ERROR: no backups found in $backup_dir -abort"
        exit 1
    fi

    echo ""
    echo "==== SORI Restore ===="
    for i in "${!copies[@]}"; do
        copy_name="$(basename "${copies[$i]}")"
        echo "$((i + 1))) ${copy_name:7:4}-${copy_name:11:2}-${copy_name:13:2} ${copy_name:16:2}:${copy_name:18:2}:${copy_name:20:2}"
    done
    while true; do
        read -r -p "Select backup [Enter cancels]: " choice || {
            log "ERROR: cannot read backup selection -abort"
            exit 1
        }
        if [ -z "$choice" ]; then
            log "INFO: restore cancelled"
            log "INFO: soribk done"
            exit 0
        fi
        if [[ "$choice" =~ $UH_UINT ]] && (( ${#choice} <= 3 )) && (( choice >= 1 && choice <= ${#copies[@]} )); then
            break
        fi
        log "INFO: invalid backup selection -retry"
    done
    copy_name="$(basename "${copies[choice - 1]}")"
    stamp="${copy_name:7:4}-${copy_name:11:2}-${copy_name:13:2} ${copy_name:16:2}:${copy_name:18:2}:${copy_name:20:2}"

    # Work on a copy: the new backup can remove the oldest one by retention
    restore_tmp="$(mktemp -d /var/tmp/soribk-restore.XXXXXX)" || {
        log "ERROR: cannot create the restore folder -abort"
        exit 1
    }
    trap 'rm -rf -- "$restore_tmp" "${dump_dir:-}"' EXIT
    if ! cp -- "${copies[choice - 1]}" "${restore_tmp}/copy.zip"; then
        log "ERROR: cannot copy $copy_name -abort"
        exit 1
    fi
    if ! unzip -tq "${restore_tmp}/copy.zip" >/dev/null 2>&1; then
        log "ERROR: backup $copy_name is damaged -abort"
        exit 1
    fi
    mapfile -t entries < <(unzip -Z1 "${restore_tmp}/copy.zip")
    for entry in "${entries[@]}"; do
        if [[ "$entry" =~ (^|/)\.\.(/|$) ]] || ! [[ "$entry" =~ $restore_allowed ]]; then
            log "ERROR: [1/2] unexpected entry in backup: $entry"
            log "ERROR: [2/2] the restore was not started -abort"
            exit 1
        fi
        # The installed script and its reader are kept or restored together
        if [[ "$entry" == "${installed_path#/}" || "$entry" == "${installed_lib#/}" ]] \
           && [[ -f "$installed_path" && -f "$installed_lib" ]]; then
            excludes+=("$entry")
        fi
        [[ "$entry" == var/tmp/*.sql ]] && dump_entries+=("$entry")
    done
    if (( ${#dump_entries[@]} == 0 )); then
        log "ERROR: no dump in $copy_name -abort"
        exit 1
    fi
    # With another BACKUP_DIR the next backups and updates would abort
    if ! (
        unset BACKUP_DIR DB_PASS
        umask 077
        unzip -p "${restore_tmp}/copy.zip" "${sori_env#/}" > "${restore_tmp}/sori.env" || exit 1
        load_sori_env "${restore_tmp}/sori.env" 'BACKUP_DIR|DB_PASS'
        [[ -n ${DB_PASS:-} ]] || exit 1
        [ "${BACKUP_DIR:-}" = "$backup_dir" ]
    ) >/dev/null 2>&1; then
        log "ERROR: [1/2] invalid sori.env in the backup"
        log "ERROR: [2/2] the restore was not started -abort"
        exit 1
    fi

    echo ""
    echo "This replaces /etc/sori, /var/www/sori, the Apache site, the cron"
    echo "entry and ${#dump_entries[@]} database(s) with the backup of $stamp."
    echo "Everything done after that date is lost."
    echo "A new backup is made first."
    read -r -p "Type RESTORE to continue: " confirm || {
        log "ERROR: cannot read confirmation -abort"
        exit 1
    }
    if [ "$confirm" != "RESTORE" ]; then
        log "INFO: restore cancelled"
        log "INFO: soribk done"
        exit 0
    fi

    do_backup

    # The mark outlives a failed restore, so the next one starts apache2 again
    [ -e "$apache_mark" ] && apache_was_active=1
    if systemctl is-active --quiet apache2; then
        apache_was_active=1
        touch "$apache_mark" 2>/dev/null || true
        if ! systemctl stop apache2 || systemctl is-active --quiet apache2; then
            log "ERROR: cannot stop apache2 -abort"
            exit 1
        fi
    fi
    if ! unzip -X -o -q "${restore_tmp}/copy.zip" \
        -x "${excludes[@]}" -d /; then
        log "ERROR: [1/2] cannot restore $copy_name"
        log "ERROR: [2/2] apache2 is stopped; run --restore again -abort"
        exit 1
    fi
    for entry in "${dump_entries[@]}"; do
        if ! unzip -p "${restore_tmp}/copy.zip" "$entry" | mariadb; then
            log "ERROR: [1/2] cannot restore the database of $(basename "$entry")"
            log "ERROR: [2/2] apache2 is stopped; run --restore again -abort"
            exit 1
        fi
    done
    # A reinstall gives the database user a new password: set the restored one
    load_sori_env "$sori_env" DB_PASS || true
    db_pass_sql="${DB_PASS:-}"
    db_pass_sql="${db_pass_sql//\\/\\\\}"
    db_pass_sql="${db_pass_sql//\'/\'\'}"
    if [ -z "$db_pass_sql" ] \
       || ! mariadb <<< "ALTER USER 'sori'@'localhost' IDENTIFIED BY '$db_pass_sql';" 2>/dev/null; then
        log "ERROR: [1/2] cannot set the restored database password"
        log "ERROR: [2/2] apache2 is stopped; run --restore again -abort"
        exit 1
    fi
    if ! a2ensite sori >/dev/null 2>&1; then
        log "ERROR: [1/2] cannot enable the site sori"
        log "ERROR: [2/2] apache2 is stopped; run --restore again -abort"
        exit 1
    fi
    if (( apache_was_active )) && ! systemctl start apache2; then
        log "ERROR: cannot start apache2 -abort"
        exit 1
    fi
    rm -f -- "$apache_mark"
    prune_backups
    log "INFO: restored the backup of $stamp"
}

# ------------------------------------------------------------------------------
# ENV
# ------------------------------------------------------------------------------

# PERMS
# Owner and mode of every .env this script reads
env_specs=("$sori_env root:www-data 640")
# --restore must work when this file is missing or damaged
if [ "${1:-}" = "--restore" ]; then env_specs=(); fi
for env_spec in "${env_specs[@]}"; do
    read -r env_path env_owner_want env_perms_want <<< "$env_spec"
    if [ ! -f "$env_path" ]; then
        log "ERROR: $(basename "$env_path") not found -abort"
        exit 1
    fi
    env_owner=$(stat -c '%U:%G' "$env_path" 2>/dev/null)
    env_perms=$(stat -c '%a' "$env_path" 2>/dev/null)
    if [[ "$env_owner" != "$env_owner_want" ]] \
       || [[ "$env_perms" != "$env_perms_want" ]]; then
        if chown "$env_owner_want" "$env_path" 2>/dev/null \
           && chmod "$env_perms_want" "$env_path" 2>/dev/null; then
            log "INFO: $(basename "$env_path") perms fixed -fixed"
        else
            log "ERROR: cannot fix $(basename "$env_path") perms -abort"
            exit 1
        fi
    fi
done
unset env_specs env_spec env_path env_owner_want env_perms_want
unset env_owner env_perms

# LOAD_CONF
# Load the shared reader and select BACKUP_DIR
if ! source "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/sori_env.sh" 2>/dev/null; then
    log "ERROR: cannot load sori_env.sh -abort"
    exit 1
fi
env_keys='BACKUP_DIR'
unset BACKUP_DIR
# LOAD
# Use the fixed restore directory or read BACKUP_DIR from the environment file
if [ "${1:-}" = "--restore" ]; then
    BACKUP_DIR="/etc/bak/sori"
else
    load_sori_env "$sori_env" "$env_keys" || { log "ERROR: cannot load sori.env -abort"; exit 1; }
fi

# KEY CHECK
# Check that BACKUP_DIR resolves to the expected directory
backup_dir="/etc/bak/sori"
if [[ "${BACKUP_DIR:-}" != "$backup_dir" ]] \
   || [[ "$(readlink -m -- "$backup_dir")" != "$backup_dir" ]]; then
    log "ERROR: BACKUP_DIR must be $backup_dir -abort"
    exit 1
fi
backup_zip="${backup_dir}/soribk_$(date +%Y%m%d_%H%M%S).zip"

# ------------------------------------------------------------------------------
# ACTIONS
# ------------------------------------------------------------------------------

case "${1:-}" in
    --install)
        log "INFO: soribk start..."
        register_cron || exit 1
        log "INFO: soribk done"
        exit 0
        ;;
    --uninstall)
        log "INFO: soribk start..."
        deregister_cron || exit 1
        log "INFO: soribk done"
        exit 0
        ;;
    --restore)
        log "INFO: soribk start..."
        do_restore
        log "INFO: soribk done"
        exit 0
        ;;
    "")
        log "INFO: soribk start..."
        ;;
    *)
        log "ERROR: invalid option -abort"
        echo "Usage: $(basename "$0") [--install|--uninstall|--restore]"
        echo "Without arguments: create a backup"
        exit 1
        ;;
esac

# ------------------------------------------------------------------------------
# BACKUP
# ------------------------------------------------------------------------------

do_backup
prune_backups

# ------------------------------------------------------------------------------
# END
# ------------------------------------------------------------------------------

log "INFO: soribk done"
