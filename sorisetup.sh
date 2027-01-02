#!/bin/bash
# maravento.com
#
################################################################################
#
# sorisetup -- SORI installer
# FILE: sorisetup.sh
#
# USAGE:
# COMMAND                             ACTION
# sudo bash sorisetup.sh              Show the menu
# sudo bash sorisetup.sh --install    Install
# sudo bash sorisetup.sh --update     Update
# sudo bash sorisetup.sh --uninstall  Uninstall
# sudo bash sorisetup.sh --status     Show the status
# sudo bash sorisetup.sh --demo       Load the demo company (bd/demo.mdb)
#
# LOG: sorisetup.log (next to the script)
#
################################################################################

set -uo pipefail

# root check
if [ "$(id -u)" != "0" ]; then
    echo "$(date '+%Y-%m-%d %H:%M:%S') ERROR: This script must be run as root -abort" >&2
    exit 1
fi

# ------------------------------------------------------------------------------
# REQUIREMENTS
# ------------------------------------------------------------------------------

# logging
script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
log_file="${script_dir}/sorisetup.log"
log() {
    local msg="$(date '+%Y-%m-%d %H:%M:%S') $1"
    echo "$msg" >> "$log_file" 2>/dev/null || true
    if [[ "$1" == ERROR:* ]]; then echo "$msg" >&2; else echo "$msg"; fi
}
info() { log "INFO: $*"; }
warn() { log "WARNING: $*"; }
err()  { log "ERROR: $*"; }
abort() { err "$*"; exit 1; }

# prevent overlapping runs
script_lock="/var/lock/$(basename "$0" .sh).lock"
(umask 077; : >> "$script_lock")
exec 200>"$script_lock"
if ! flock -n 200; then
    log "ERROR: script $(basename "$0") is already running -abort"
    exit 1
fi

{ > "$log_file"; } 2>/dev/null || true

# dependencies
for dep_cmd in apt-get dpkg dpkg-query systemctl openssl ss; do
    if ! command -v "$dep_cmd" >/dev/null 2>&1; then
        log "ERROR: dependency '$dep_cmd' is not installed -abort"
        exit 1
    fi
done

# check ipv4 interfaces
list_ifaces() {
    ip -br link show 2>/dev/null | awk '$1 != "lo" {sub(/@.*/, "", $1); printf "%s %s\n", $1, ($2 == "UP") ? "UP" : "DOWN"}'
}

list_ipv4_ifaces() {
    local iface state
    while read -r iface state; do
        [ "$state" = UP ] || continue
        if ip -4 -o addr show dev "$iface" scope global 2>/dev/null \
            | awk '$4 != "" {found=1} END {exit !found}'; then
            printf '%s\n' "$iface"
        fi
    done < <(list_ifaces)
}

check_ipv4_interfaces() {
    local max_attempts=24 attempt=1

    while (( attempt <= max_attempts )); do
        if [ -n "$(list_ipv4_ifaces)" ]; then
            return 0
        fi
        if (( attempt == 1 )); then
            log "INFO: waiting for an interface with IPv4..."
        fi
        attempt=$((attempt + 1))
        sleep 5
    done

    log "ERROR: no interface with IPv4 -abort"
    exit 1
}

# check internet
check_internet() {
    local max_attempts=24 attempt=1

    while (( attempt <= max_attempts )); do
        if getent hosts www.google.com >/dev/null 2>&1; then
            return 0
        fi
        if (( attempt == 1 )); then
            log "INFO: waiting for internet..."
        fi
        attempt=$((attempt + 1))
        sleep 5
    done

    log "ERROR: no internet connection -abort"
    exit 1
}

# ------------------------------------------------------------------------------
# VARIABLES
# ------------------------------------------------------------------------------

web_src="${script_dir}/web"
db_src="${script_dir}/bd"
tools_src="${script_dir}/tools"
connectors_src="${script_dir}/connectors"
install_dir="/var/www/sori"
conf_dir="/etc/sori"
session_dir="/var/lib/sori"
env_file="${conf_dir}/sori.env"
connectors_env="${conf_dir}/connectors.env"
vhost_file="/etc/apache2/sites-available/sori.conf"
ui_port="10600"
db_name="sori"
db_user="sori"
db_socket="/run/mysqld/mysqld.sock"
backup_dir="/etc/bak/sori"
# Settings written to sori.env with these default values
env_settings=(EXTRAS=hotel,nomina,taller,registro SESSION_MAX=7200 LOGIN_ATTEMPTS=5 LOGIN_WINDOW=10
              LOGIN_DAYS=1 DETAIL_ROWS=500)
# Packages the project needs: web server, PHP, database, Access reader, backup tools
project_pkgs=(apache2 apache2-bin apache2-data apache2-doc apache2-utils libapache2-mod-php php-cli php-mysql php-mbstring mariadb-server mariadb-client
              mdbtools curl zip unzip cron coreutils findutils util-linux diffutils grep sed openssl iproute2 logrotate)

# ------------------------------------------------------------------------------
# FUNCTIONS
# ------------------------------------------------------------------------------

retry_cmd() {
    [ "$#" -ge 2 ] || return 2
    local retry_label="$1" retry_attempt retry_status
    shift
    for retry_attempt in 1 2 3; do
        if "$@"; then
            return 0
        else
            retry_status=$?
        fi
        [ "$retry_attempt" -lt 3 ] || return "$retry_status"
        if declare -F log >/dev/null; then
            log "INFO: $retry_label: retry $((retry_attempt + 1))/3" >&2
        else
            printf '%s INFO: %s: retry %s/3\n' \
                "$(date '+%Y-%m-%d %H:%M:%S')" "$retry_label" \
                "$((retry_attempt + 1))" >&2
        fi
        sleep 5
    done
}

# Ask a question where Enter means no
ask_no() {
    local answer_no
    read -r -p "$1 [y/N]: " answer_no
    case "${answer_no:-n}" in
        y|Y) return 0 ;;
        *) return 1 ;;
    esac
}

# The project is installed when any of its paths exists
is_installed() {
    [ -d "$install_dir" ] || [ -f "$env_file" ] || [ -f "$vhost_file" ]
}

# Check that the repository has every file the code copy needs
check_sources() {
    local source_item
    for source_item in "${web_src}/app/accounting/accounting.php" \
                       "${web_src}/app/accounting/form_close.php" \
                       "${web_src}/app/accounting/form_transfer.php" \
                       "${web_src}/app/accounting/form_reconcile.php" \
                       "${web_src}/app/accounting/form_accounting.php" \
                       "${web_src}/app/accounting/report_export.php" \
                       "${web_src}/app/accounting/reports.php" \
                       "${web_src}/app/accounting/reports_page.php" \
                       "${web_src}/app/accounting/reminder.php" \
                       "${web_src}/app/contacts/contact.php" \
                       "${web_src}/app/contacts/form_contact.php" \
                       "${web_src}/app/contacts/form_seller.php" \
                       "${web_src}/app/contacts/seller.php" \
                       "${web_src}/app/company/form_company.php" \
                       "${web_src}/app/core/admin.php" \
                       "${web_src}/app/core/company.php" \
                       "${web_src}/public/resources/search_bar.js" \
                       "${web_src}/public/resources/suggest.js" \
                       "${web_src}/app/core/design.php" \
                       "${web_src}/app/core/detail.php" \
                       "${web_src}/app/core/home.php" \
                       "${web_src}/app/core/library.php" \
                       "${web_src}/app/core/list.php" \
                       "${web_src}/app/core/login.php" \
                       "${web_src}/app/core/module_queries.php" \
                       "${web_src}/app/core/modules.php" \
                       "${web_src}/app/core/print.php" \
                       "${web_src}/app/core/query.php" \
                       "${web_src}/app/core/query_page.php" \
                       "${web_src}/app/core/screens.php" \
                       "${web_src}/app/core/security.php" \
                       "${web_src}/app/core/security_page.php" \
                       "${web_src}/app/core/write.php" \
                       "${web_src}/app/expenses/expense.php" \
                       "${web_src}/app/expenses/page.php" \
                       "${web_src}/app/expenses/routes.php" \
                       "${web_src}/app/extras/pos/categories.php" \
                       "${web_src}/app/extras/pos/logic.php" \
                       "${web_src}/app/extras/pos/page.php" \
                       "${web_src}/app/extras/pos/receipt.php" \
                       "${web_src}/app/extras/pos/tables.php" \
                       "${web_src}/app/extras/pos/tips.php" \
                       "${web_src}/app/extras/pos/routes.php" \
                       "${web_src}/app/extras/pos/history.php" \
                       "${web_src}/app/extras/pos/layaway.php" \
                       "${web_src}/app/extras/pos/layaways.php" \
                       "${web_src}/app/extras/pos/receipt_mail.php" \
                       "${web_src}/app/extras/pos/payment_sources.php" \
                       "${web_src}/app/extras/pos/vouchers.php" \
                       "${web_src}/app/extras/hotel/logic.php" \
                       "${web_src}/app/extras/hotel/page.php" \
                       "${web_src}/app/extras/hotel/routes.php" \
                       "${web_src}/app/extras/payroll/advance.php" \
                       "${web_src}/app/extras/payroll/logic.php" \
                       "${web_src}/app/extras/payroll/page.php" \
                       "${web_src}/app/extras/payroll/receipt.php" \
                       "${web_src}/app/extras/payroll/routes.php" \
                       "${web_src}/app/extras/payroll/voucher_print.php" \
                       "${web_src}/app/inventory/form_count.php" \
                       "${web_src}/app/inventory/form_movement.php" \
                       "${web_src}/app/inventory/movement.php" \
                       "${web_src}/app/invoices/credit_note.php" \
                       "${web_src}/app/invoices/form_creditnote.php" \
                       "${web_src}/app/invoices/form_document.php" \
                       "${web_src}/app/invoices/invoice.php" \
                       "${web_src}/app/invoices/invoice_cashier.php" \
                       "${web_src}/app/invoices/invoice_print.php" \
                       "${web_src}/app/orders/order.php" \
                       "${web_src}/app/payments/form_payment.php" \
                       "${web_src}/app/payments/payment.php" \
                       "${web_src}/app/products/form_product.php" \
                       "${web_src}/app/products/form_prices.php" \
                       "${web_src}/app/products/labels.php" \
                       "${web_src}/app/products/form_recipe.php" \
                       "${web_src}/app/products/recipe.php" \
                       "${web_src}/app/products/product.php" \
                       "${web_src}/app/purchases/debit_note.php" \
                       "${web_src}/app/purchases/form_debitnote.php" \
                       "${web_src}/app/purchases/form_provpay.php" \
                       "${web_src}/app/purchases/form_purchase.php" \
                       "${web_src}/app/purchases/provider_payment.php" \
                       "${web_src}/app/purchases/purchase.php" \
                       "${web_src}/app/remission/form_return.php" \
                       "${web_src}/app/remission/remission.php" \
                       "${web_src}/app/extras/registry/form_registry.php" \
                       "${web_src}/app/extras/registry/registry.php" \
                       "${web_src}/app/extras/service/commission.php" \
                       "${web_src}/app/extras/service/commissions_page.php" \
                       "${web_src}/app/extras/service/form_svcorder.php" \
                       "${web_src}/app/extras/service/service_order.php" \
                       "${web_src}/app/extras/service/technician.php" \
                       "${web_src}/app/extras/service/technicians_page.php" \
                       "${web_src}/public/index.php" \
                       "${web_src}/public/img/icons/"{address-book,arrow-trend-down,ban,boxes-stacked}.svg \
                       "${web_src}/public/img/icons/"{building-columns,calculator,calendar-days,cart-shopping}.svg \
                       "${web_src}/public/img/icons/"{cash-register,certificate,chart-column,chart-pie}.svg \
                       "${web_src}/public/img/icons/"{circle-info,clipboard-list,clock,coins}.svg \
                       "${web_src}/public/img/icons/"{credit-card,cubes,file-export,file-invoice}.svg \
                       "${web_src}/public/img/icons/"{file-invoice-dollar,file-lines,floppy-disk,hand-holding-dollar}.svg \
                       "${web_src}/public/img/icons/"{hotel,id-card,key,landmark}.svg \
                       "${web_src}/public/img/icons/"{magnifying-glass-chart,pen,people-group,play}.svg \
                       "${web_src}/public/img/icons/"{plus,print,right-left,rotate-left}.svg \
                       "${web_src}/public/img/icons/"{scale-balanced,screwdriver-wrench,tags,ticket}.svg \
                       "${web_src}/public/img/icons/"{trash,truck,user,user-shield}.svg \
                       "${web_src}/public/img/icons/"{users,utensils,wallet,warehouse}.svg \
                       "${web_src}/public/img/icons/"wrench.svg \
                       "${web_src}/public/img/icons/LICENSE.txt" \
                       "${web_src}/public/img/soriheader.png" \
                       "${web_src}/public/resources/cashier.js" \
                       "${web_src}/public/resources/accounting.js" \
                       "${web_src}/public/resources/document.js" \
                       "${web_src}/public/resources/print.css" \
                       "${web_src}/public/resources/print.js" \
                       "${web_src}/public/resources/pos.css" \
                       "${web_src}/public/resources/pos.js" \
                       "${web_src}/public/resources/pos_receipt.js" \
                       "${web_src}/public/resources/hotel_guests.js" \
                       "${web_src}/public/resources/theme.js" \
                       "${web_src}/public/resources/order.js" \
                       "${web_src}/public/resources/sori.css" \
                       "${web_src}/public/resources/sori.js" \
                       "${web_src}/public/resources/contact.js" \
                       "${web_src}/app/accounting/budget.php" \
                       "${web_src}/app/accounting/form_budget.php" \
                       "${web_src}/app/bonos/bono.php" \
                       "${web_src}/app/bonos/form_issue.php" \
                       "${web_src}/app/core/search.php" \
                       "${web_src}/app/core/search_page.php" \
                       "${web_src}/app/purchases/price_request.php" \
                       "${web_src}/app/purchases/form_pricerequest.php" \
                       "${web_src}/app/recaudos/recaudo.php" \
                       "${web_src}/app/recaudos/form_direct.php" \
                       "${db_src}/template.mdb" \
                       "${db_src}/schema.sql" \
                       "${db_src}/tables.sql" \
                       "${db_src}/control.sql" \
                       "${tools_src}/sori_env.sh" \
                       "${tools_src}/sori_imp.php" \
                       "${tools_src}/hash.php" \
                       "${tools_src}/soribk.sh" \
                       "${connectors_src}/contract.php" \
                       "${connectors_src}/payload.php" \
                       "${connectors_src}/factus.php" \
                       "${connectors_src}/send.php"; do
        [ -f "$source_item" ] || abort "source is not a file: $(basename "$source_item") -abort"
    done
}

# Copy the code. The .env and the databases are never touched here.
copy_code() {
    install -d -m 755 "$install_dir" || abort "cannot create $install_dir -abort"
    install -d -m 700 -o www-data -g www-data "$session_dir" || abort "cannot create $session_dir -abort"
    local stage
    stage=$(mktemp -d -- "${install_dir%/*}/.sori-code.XXXXXX") \
        || abort "cannot stage the code -abort"
    if ! cp -a "${web_src}/public" "${web_src}/app" "$db_src" "$tools_src" "$connectors_src" "${stage}/"; then
        rm -rf -- "$stage"
        abort "cannot stage the code -abort"
    fi
    rm -rf "${install_dir}/public" "${install_dir}/app" "${install_dir}/bd" "${install_dir}/tools" "${install_dir}/connectors"
    mv -- "$stage"/{public,app,bd,tools,connectors} "${install_dir}/" \
        || abort "cannot publish the code to $install_dir -abort"
    rmdir -- "$stage"
    chown -R root:root "$install_dir"
    chmod -R go-w "$install_dir"
    chmod 750 "${install_dir}/tools/soribk.sh" || abort "cannot set permissions on the backup script -abort"
    info "updated ${install_dir}"
}

# Server time zone: dates follow the place where the company works
detect_timezone() {
    local zone
    zone=$(timedatectl show -p Timezone --value 2>/dev/null) || zone=""
    [[ "$zone" =~ ^[A-Za-z0-9_+-]+(/[A-Za-z0-9_+-]+)*$ ]] || abort "cannot detect the server time zone -abort"
    echo "$zone"
}

write_env() {
    local db_pass="$1" server_zone
    server_zone=$(detect_timezone) || exit 1
    install -d -m 750 -o root -g www-data "$conf_dir" || abort "cannot create $conf_dir -abort"
    cat > "$env_file" <<EOF || abort "cannot write $env_file -abort"
# =============================================================================
# Database
# Changing these defaults is not recommended
DB_SOCKET=${db_socket}
DB_NAME=${db_name}
DB_USER=${db_user}
DB_PASS=${db_pass}
# =============================================================================
# Settings
TIMEZONE=${server_zone}
$(printf '%s\n' "${env_settings[@]}")

# Backup
# Changing these defaults is not recommended
BACKUP_DIR=${backup_dir}
# =============================================================================
EOF
    chown root:www-data "$env_file"
    chmod 640 "$env_file"
    info "sori.env written"
}

# Provider keys live in their own file; an existing one is never overwritten
write_connectors_env() {
    [ -f "$connectors_env" ] && return 0
    install -d -m 750 -o root -g www-data "$conf_dir" || abort "cannot create $conf_dir -abort"
    cat > "$connectors_env" <<EOF || abort "cannot write $connectors_env -abort"
# =============================================================================
# Electronic invoicing provider (factus; facture and comfiar are pending); empty keeps it off
PROVIDER=
# =============================================================================
# Mail Worker that sends the POS receipt and payment reminders; empty keeps it off
MAIL_URL=
MAIL_KEY=
# =============================================================================
EOF
    chown root:www-data "$connectors_env"
    chmod 640 "$connectors_env"
    info "connectors.env written"
}

# Private subnets of the local network: those outside the default route, if there are any
lan_nets() {
    local def_ifs
    def_ifs="$(ip -4 route show default | awk '{for (i = 1; i < NF; i++) if ($i == "dev") print $(i + 1)}' | tr '\n' ' ')"
    ip -4 route show scope link | awk -v def=" $def_ifs" '
        $2 == "dev" && $1 ~ /^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.)[0-9.]*\/[0-9]+$/ \
            && $3 !~ /^(docker|br-|veth|virbr|tun|tap|wg|tailscale|zt)/ {
            if (index(def, " " $3 " ")) wan = wan " " $1; else lan = lan " " $1
        }
        END { print substr(lan != "" ? lan : wan, 2) }'
}

# Access rules of the site: this machine and the local network
access_rules() {
    local nets
    nets="$(lan_nets)"
    printf '        Require local'
    [ -z "$nets" ] || printf '\n        Require ip %s' "$nets"
}

write_vhost() {
    local rules
    rules="$(access_rules)"
    cat > "$vhost_file" <<EOF || abort "cannot write $vhost_file -abort"
# SORI interface for this machine and the local network; do not expose it to the internet.
Listen ${ui_port}
<VirtualHost *:${ui_port}>
    ServerName localhost
    DocumentRoot ${install_dir}/public
    <Directory ${install_dir}/public>
        Options -Indexes -MultiViews
        AllowOverride None
${rules}
        FallbackResource /index.php
    </Directory>
    <IfModule mod_php.c>
        php_admin_flag display_errors off
        php_admin_flag expose_php off
        php_admin_value max_input_vars 2000
    </IfModule>
    ErrorLog \${APACHE_LOG_DIR}/sori_error.log
    CustomLog \${APACHE_LOG_DIR}/sori_access.log combined
</VirtualHost>
EOF
    info "sori.conf written"
}

update_vhost() {
    local rules
    rules="$(access_rules)"
    sed -i -e "s/^Listen 127\.0\.0\.1:${ui_port}[[:space:]]*$/Listen ${ui_port}/" \
        -e "s/^<VirtualHost 127\.0\.0\.1:${ui_port}>/<VirtualHost *:${ui_port}>/" \
        -e "s/^# SORI interface\. It listens only on the local machine.*$/# SORI interface for this machine and the local network; do not expose it to the internet./" \
        -e "\\|^[[:space:]]*<Directory ${install_dir}/public>[[:space:]]*$|,\\|^[[:space:]]*</Directory>|{
            /^[[:space:]]*Require[[:space:]]\+\(all granted\|local\|ip[[:space:]].*\)[[:space:]]*$/d
            /^[[:space:]]*<\/Directory>/i\\${rules//$'\n'/\\n}
        }" "$vhost_file" \
        || abort "cannot update the access rules in sori.conf -abort"
    if ! grep -Eq '^[[:space:]]*php_(admin_)?value[[:space:]]+max_input_vars[[:space:]]' "$vhost_file"; then
        sed -i '/^[[:space:]]*<IfModule mod_php\.c>[[:space:]]*$/a\        php_admin_value max_input_vars 2000' "$vhost_file" \
            || abort "cannot update PHP input limit in sori.conf -abort"
    fi
}

reload_apache() {
    apache2ctl configtest >/dev/null 2>&1 || abort "apache2 configuration test failed -abort"
    if systemctl is-active --quiet apache2; then
        systemctl reload apache2 || abort "cannot reload apache2 -abort"
    else
        systemctl start apache2 || abort "cannot start apache2 -abort"
        info "apache2 was stopped; started -up"
    fi
}

# Weekly rotation of the backup log
install_logrotate() {
    local rotate_file="/etc/logrotate.d/sori"
    local project_log="/var/log/sori.log"
    if [ ! -f "$project_log" ]; then
        touch "$project_log" || abort "cannot create $project_log -abort"
    fi
    chown root:adm "$project_log" && chmod 640 "$project_log" \
        || abort "cannot set permissions on $project_log -abort"
    cat > "$rotate_file" <<EOF || abort "cannot write $rotate_file -abort"
$project_log {
    weekly
    rotate 7
    compress
    delaycompress
    missingok
    notifempty
    create 640 root adm
}
EOF
    chown root:root "$rotate_file" && chmod 644 "$rotate_file" \
        || abort "cannot set permissions on $rotate_file -abort"
    info "updated $rotate_file"
}

# Keep the monthly backup from running while the code changes
pause_cron() {
    local cron_file="/etc/cron.d/sori" backup_lock="/var/lock/soribk.lock"
    if [ -f "$cron_file" ]; then
        mv -T -- "$cron_file" "${cron_file}.update-disabled" \
            || abort "cannot pause the backup cron -abort"
        # A mark left by an earlier failed update stays until one succeeds
        trap resume_cron EXIT
        info "backup cron paused"
    fi
    (umask 077; : >> "$backup_lock") || abort "cannot open soribk.lock -abort"
    exec 202>>"$backup_lock"
    flock -w 600 202 || abort "a backup is still running -abort"
}

# Put the entry back when the update stops before the code changes
resume_cron() {
    local cron_file="/etc/cron.d/sori"
    [ -f "${cron_file}.update-disabled" ] || return 0
    mv -T -- "${cron_file}.update-disabled" "$cron_file" \
        || warn "cannot restore the backup cron -alert"
}

# conflicting packages
check_conflicts() {
    local role="$1"; shift
    local found=() dep_pkg
    for dep_pkg in "$@"; do
        if dpkg-query -W -f='${Status}' "$dep_pkg" 2>/dev/null | grep -q "ok installed"; then
            found+=("$dep_pkg")
        fi
    done
    if [ "${#found[@]}" -gt 0 ]; then
        for dep_pkg in "${found[@]}"; do
            warn "conflicting $role: $dep_pkg -alert"
        done
        abort "remove them with apt purge -abort"
    fi
}

# Install the packages the project needs that are still missing
install_packages() {
    local missing_pkgs=() pkg_name net_cmd
    for pkg_name in "${project_pkgs[@]}"; do
        [ "$(dpkg-query -W -f='${db:Status-Status}' "$pkg_name" 2>/dev/null)" = "installed" ] || missing_pkgs+=("$pkg_name")
    done
    if [ "${#missing_pkgs[@]}" -gt 0 ]; then
        for net_cmd in ip awk getent; do
            if ! command -v "$net_cmd" >/dev/null 2>&1; then
                abort "network command '$net_cmd' is missing -abort"
            fi
        done
        check_ipv4_interfaces
        check_internet
        retry_cmd "update package index" apt-get update -qq \
            || abort "cannot update the package index -abort"
        retry_cmd "install packages" env DEBIAN_FRONTEND=noninteractive \
            apt-get install -y -qq "${missing_pkgs[@]}" \
            || abort "package installation failed -abort"
        info "${#missing_pkgs[@]} packages installed"
        if [[ " ${missing_pkgs[*]} " == *" apache2 "* ]]; then
            retry_cmd "reinstall apache2-doc" env DEBIAN_FRONTEND=noninteractive \
                apt-get install --reinstall -y -qq apache2-doc \
                || abort "apache2-doc reinstall failed -abort"
        fi
    fi
}

# Tables that only SORI has go into every client database
update_client_tables() {
    local client_db
    while read -r client_db; do
        [ -n "$client_db" ] || continue
        mariadb "$client_db" < "${db_src}/tables.sql" \
            || abort "cannot update the tables of $client_db -abort"
    done <<< "$1"
}

# ------------------------------------------------------------------------------
# INSTALL
# ------------------------------------------------------------------------------

do_install() {
    # Already installed? Checked before anything else
    if is_installed; then
        abort "already installed; use --update or --uninstall -abort"
    fi
    check_sources
    if ss -ltnH "sport = :${ui_port}" | grep -q .; then
        abort "port ${ui_port} is already in use -abort"
    fi
    check_conflicts "web server" nginx lighttpd caddy

    # Packages
    install_packages

    # Database
    systemctl is-active --quiet mariadb || systemctl enable --now mariadb \
        || abort "cannot start mariadb -abort"
    local db_pass admin_pass admin_hash user_found db_found
    # A "sori" account without the SORI database belongs to someone else
    user_found="$(mariadb -N -e "SELECT 1 FROM mysql.user WHERE User='${db_user}' AND Host='localhost'")" \
        || abort "cannot check the database user -abort"
    db_found="$(mariadb -N -e "SHOW DATABASES LIKE '${db_name}'")" \
        || abort "cannot check the database -abort"
    if [ -n "$user_found" ] && [ -z "$db_found" ]; then
        abort "user ${db_user} exists and is not from SORI -abort"
    fi
    db_pass="$(openssl rand -hex 16)"
    admin_pass="$(openssl rand -hex 8)"
    mariadb <<EOF || abort "cannot create the database user -abort"
CREATE DATABASE IF NOT EXISTS \`${db_name}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE OR REPLACE USER '${db_user}'@'localhost' IDENTIFIED BY '${db_pass}';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${db_name}\`.* TO '${db_user}'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${db_name}\\_%\`.* TO '${db_user}'@'localhost';
FLUSH PRIVILEGES;
EOF
    mariadb "$db_name" < "${db_src}/control.sql" \
        || abort "cannot create the control tables -abort"
    # A reinstall over kept databases keeps the existing admin and its password
    local admin_found
    admin_found="$(mariadb -N "$db_name" -e "SELECT 1 FROM sori_usuarios WHERE usuario='admin'")" \
        || abort "cannot check the admin user -abort"
    if [ -z "$admin_found" ]; then
        admin_hash="$(php "${tools_src}/hash.php" <<< "$admin_pass")"
        [ -n "$admin_hash" ] || abort "cannot hash the admin password -abort"
        mariadb "$db_name" <<EOF || abort "cannot create the admin user -abort"
INSERT INTO sori_usuarios (cliente_id, usuario, nombre, clave_hash, rol)
VALUES (NULL, 'admin', 'Administrador', '${admin_hash}', 'admin');
EOF
    fi
    info "database ${db_name} created"
    # A reinstall over kept databases also brings their tables up to date
    local kept_dbs
    kept_dbs="$(mariadb -N -e "SHOW DATABASES LIKE '${db_name}\\_%'")" \
        || abort "cannot list client databases -abort"
    update_client_tables "$kept_dbs"

    # Files and configuration
    copy_code
    write_env "$db_pass"
    write_connectors_env
    bash "${install_dir}/tools/soribk.sh" --install \
        || abort "cannot register the backup cron -abort"
    install_logrotate

    # Apache
    write_vhost
    a2ensite sori >/dev/null || abort "cannot enable the site -abort"
    reload_apache
    if ! curl -fsS -o /dev/null --retry 5 --retry-connrefused --retry-delay 1 \
            "http://127.0.0.1:${ui_port}/ingresar"; then
        abort "no answer on port ${ui_port} -abort"
    fi
    info "sori installed"
    if [ -z "$admin_found" ]; then
        echo "admin password: ${admin_pass}"
    else
        echo "admin password: unchanged"
    fi
}

do_update() {
    is_installed || abort "SORI is not installed; use --install -abort"
    check_sources
    [ -w "$install_dir" ] || abort "destination is not writable: $install_dir -abort"
    [ -f "$env_file" ] || abort "destination is not a file: $(basename "$env_file") -abort"

    local client_dbs
    client_dbs="$(mariadb -N -e "SHOW DATABASES LIKE '${db_name}\\_%'")" \
        || abort "cannot list client databases -abort"

    install_packages
    bash "${tools_src}/soribk.sh" || abort "backup failed -abort"
    pause_cron
    # The site stays off while code and tables change; a failed update leaves it off
    a2dissite sori >/dev/null || abort "cannot disable the site -abort"
    reload_apache
    info "site paused"
    # From here a failed update also leaves the backup cron off
    trap - EXIT
    copy_code
    write_connectors_env
    mariadb "$db_name" < "${db_src}/control.sql" \
        || abort "cannot update the control tables -abort"
    update_client_tables "$client_dbs"
    update_vhost
    install_logrotate
    a2ensite sori >/dev/null || abort "cannot enable the site -abort"
    reload_apache
    exec 202>&-
    rm -f /etc/cron.d/sori.update-disabled || abort "cannot finish the cron pause -abort"
    bash "${install_dir}/tools/soribk.sh" --install \
        || abort "cannot register the backup cron -abort"
    info "sori updated"
}

# ------------------------------------------------------------------------------
# UNINSTALL
# ------------------------------------------------------------------------------

do_uninstall() {
    # Client data is removed only after a separate, explicit confirmation
    local client_dbs
    client_dbs="$(mariadb -N -e "SHOW DATABASES LIKE '${db_name}\\_%'" 2>/dev/null && \
                     mariadb -N -e "SHOW DATABASES LIKE '${db_name}'" 2>/dev/null)" || abort "cannot list client databases -abort"
    if is_installed; then
        if ! ask_no "Remove SORI?"; then
            info "uninstall cancelled"
            return 0
        fi

        rm -f /etc/cron.d/sori.update-disabled
        bash "${install_dir}/tools/soribk.sh" --uninstall || warn "cannot remove the backup cron -alert"
        a2dissite sori >/dev/null 2>&1 || true
        rm -f "$vhost_file" /etc/logrotate.d/sori
        if apache2ctl configtest >/dev/null 2>&1; then
            systemctl reload apache2 || warn "cannot reload apache2 -alert"
        fi
        rm -rf "$install_dir" "$conf_dir" "$session_dir"
    elif [ -z "$client_dbs" ]; then
        abort "SORI is not installed -abort"
    fi

    if [ -n "$client_dbs" ]; then
        printf 'Databases: %s\n' "$(printf '%s\n' "$client_dbs" | paste -sd' ')" | fold -s -w 80
        if ask_no "Remove these databases and user ${db_user}?"; then
            local db_item
            while IFS= read -r db_item; do
                mariadb -e "DROP DATABASE \`${db_item}\`" \
                    || abort "cannot remove database ${db_item} -abort"
            done <<< "$client_dbs"
            mariadb -e "DROP USER IF EXISTS '${db_user}'@'localhost'" || true
            info "databases removed"
        else
            info "databases kept"
        fi
    fi
    info "sori uninstalled"
}

# Show the SORI status without changing anything
do_status() {
    if ! is_installed; then
        warn "SORI is not installed -alert"
        return 0
    fi
    [ -d "$install_dir" ] && info "code installed in ${install_dir}" || warn "code missing in ${install_dir} -alert"
    [ -f "$env_file" ] && info "configuration in ${env_file}" || warn "${env_file} is missing -alert"
    [ -e /etc/apache2/sites-enabled/sori.conf ] && info "site sori enabled in apache2" || warn "site sori is not enabled in apache2 -alert"
    systemctl is-active --quiet apache2 && info "apache2 active" || warn "apache2 is not active -alert"
    systemctl is-active --quiet mariadb && info "mariadb active" || warn "mariadb is not active -alert"
    if ss -ltnH "sport = :${ui_port}" 2>/dev/null | grep -q .; then
        info "interface listening on port ${ui_port}"
    else
        warn "nothing listens on port ${ui_port} -alert"
    fi
    [ -f /etc/cron.d/sori ] && info "backup cron registered" || warn "no backup cron -alert"
    local client_total
    if client_total="$(mariadb -N -e "SELECT COUNT(*) FROM ${db_name}.sori_clientes" 2>/dev/null)"; then
        info "registered clients: ${client_total}"
    else
        warn "cannot read the control database ${db_name} -alert"
    fi
}

# Load bd/demo.mdb as the client "demo", with fictitious data to get to know SORI
do_demo() {
    is_installed || abort "SORI is not installed; use --install first -abort"
    [ -f "${script_dir}/bd/demo.mdb" ] || abort "bd/demo.mdb not found -abort"
    info "loading the demo company"
    # Only the sign in data is shown; the importer output is printed when it fails
    local demo_output
    demo_output=$(php "${install_dir}/tools/sori_imp.php" --client demo --name "Empresa Demo" \
        --source "${script_dir}/bd/demo.mdb" --replace) \
        || { printf '%s\n' "$demo_output" >&2; abort "cannot load the demo company -abort"; }
    printf '%s\n' "$demo_output" | sed -n '/password is unchanged$/p; /^Client user:/,$p'
    info "demo loaded; sign in with the user demo"
}

# ------------------------------------------------------------------------------
# MENU
# ------------------------------------------------------------------------------

# Interactive menu shown when the script runs without arguments
show_menu() {
    while true; do
        echo ""
        echo "==== SORI Installation Menu ===="
        echo "1) Install"
        echo "2) Update"
        echo "3) Uninstall"
        echo "4) Status"
        echo "5) Load demo"
        echo "6) Exit"
        read -r -p "Select option [6]: " menu_option
        echo ""
        menu_option="${menu_option:-6}"
        case "$menu_option" in
            1) do_install || exit 1; break ;;
            2) do_update || exit 1; break ;;
            3) do_uninstall || exit 1; break ;;
            4) do_status || exit 1; break ;;
            5) do_demo || exit 1; break ;;
            6) break ;;
            *) info "invalid option -retry" ;;
        esac
    done
}

# ------------------------------------------------------------------------------
# ACTIONS
# ------------------------------------------------------------------------------

info "sorisetup start..."

# Run the action given on the command line, or show the menu
case "${1:-}" in
    --install) do_install || exit 1 ;;
    --update) do_update || exit 1 ;;
    --uninstall) do_uninstall || exit 1 ;;
    --status) do_status || exit 1 ;;
    --demo) do_demo || exit 1 ;;
    "") show_menu ;;
    *)
        err "invalid option -abort"
        echo "Usage: $(basename "$0") [--install|--update|--uninstall|--status|--demo]"
        exit 1
        ;;
esac

# ------------------------------------------------------------------------------
# END
# ------------------------------------------------------------------------------

info "sorisetup done"
