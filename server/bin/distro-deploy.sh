#!/usr/bin/env bash
# Installs or updates CHIM on a DwemerDistro. Core runs it as root on install, update and repair, with
# the repository checkout as the only argument and the product's port in CHIM_HTTP_PORT:
#
#   CHIM_HTTP_PORT=8100 bash <checkout>/server/bin/distro-deploy.sh <checkout>
#
# It copies server/ to /opt/chim, installs the Composer packages, prepares the chim database, the
# /var/lib/chim state folders and the diagnostic journal, runs bin/migrate.php, installs the Apache
# site from examples/apache/chim-site.conf and /etc/init.d/chim (notify-server and worker supervisor),
# then checks the health route. A repeat run keeps config/config.inc.php, logs, caches, the database
# and /var/lib/chim. The site listens on every address: CHIM must answer other machines on the network
# (see install.txt section 9), so this script never limits it to this machine.
set -euo pipefail

fail() {
    echo "$1" >&2
    exit "${2:-1}"
}

[[ ${EUID} -eq 0 ]] || fail "Run this deployment script as root." 2

source_root=${1:-}
server_source="${source_root}/server"
if [[ -z ${source_root} || ! -f ${server_source}/index.php || ! -f ${server_source}/composer.json ]]; then
    fail "Usage: server/bin/distro-deploy.sh <absolute CHIM checkout path>" 2
fi
http_port=${CHIM_HTTP_PORT:-8100}
if [[ ! ${http_port} =~ ^[0-9]+$ ]] || (( http_port < 1024 || http_port > 65535 )); then
    fail "CHIM_HTTP_PORT must be an integer from 1024 through 65535." 2
fi

deployed_root=/opt/chim
runtime_user=www-data
database=chim
database_role=chim
secrets_dir=/etc/chim
site=chim.conf
ports_conf=/etc/apache2/ports.conf

for command in a2enmod a2ensite apache2ctl composer curl flock git install openssl php psql rsync runuser sed \
    service setpriv setsid ss timeout; do
    command -v "${command}" >/dev/null || fail "Missing required command: ${command}"
done
php -r 'exit(PHP_VERSION_ID >= 80401 ? 0 : 1);' \
    || fail "CHIM needs PHP 8.4.1 or newer (Debian 13). This distro has PHP $(php -r 'echo PHP_VERSION;'). Update DwemerDistro."
missing=()
for extension in pdo_pgsql gd curl mbstring zip intl pcntl posix; do
    php -m | grep -qix "${extension}" || missing+=("${extension}")
done
(( ${#missing[@]} == 0 )) || fail "Missing PHP extensions: ${missing[*]}. Install php-pgsql php-gd php-curl php-mbstring php-zip php-intl."
command -v ffmpeg >/dev/null || echo "Warning: ffmpeg is missing, so voice-sample export will fail until it is installed." >&2

version_file="${source_root}/version.txt"
product_version=$(sed -n "s/^    public const PRODUCT_VERSION = '\([0-9.]*\)';$/\1/p" "${server_source}/lib/ServerBuild.php")
if [[ ! -s ${version_file} || $(sed -n '1p' "${version_file}" | tr -d '\r') != "${product_version}" ]]; then
    echo "Warning: version.txt does not match PRODUCT_VERSION ${product_version} in lib/ServerBuild.php." >&2
fi

# Another service on the port would take CHIM's address; CHIM's own earlier site may hold it.
if ss -ltn | awk '{print $4}' | grep -Eq "(^|:)${http_port}$" \
    && ! grep -Eqs "<VirtualHost[[:space:]]+\*:${http_port}>" "/etc/apache2/sites-enabled/${site}"; then
    fail "Port ${http_port} is already used by another service."
fi

# Stop the processes before their code changes; Core starts them again only through this script or startup.
if [[ -x /etc/init.d/chim ]] && grep -q '^# chim-distro-init' /etc/init.d/chim; then
    service chim stop || fail "Could not stop the chim service."
fi

install -d -m 0755 "${deployed_root}"
commit=$(git -c "safe.directory=${source_root}" -C "${source_root}" rev-parse --short=12 HEAD 2>/dev/null || true)
# Local config, logs, caches and the installed packages stay; every other file follows the checkout.
rsync -a --delete --chown=root:root --chmod=Du=rwx,Dgo=rx,Fu=rw,Fgo=r \
    --exclude=/config/config.inc.php --exclude='/config/*.local.php' --exclude=/.env \
    --exclude=/log/ --exclude=/cache/ --exclude=/vendor/ --exclude=/build-info.json \
    --exclude=/tests/ --exclude=/testing/ --exclude=/phpunit.xml --exclude=/.phpunit.result.cache \
    --exclude=/.github/ --exclude=/ui/evidence/ --exclude=/tools/oghma-npcs/ \
    "${server_source}/" "${deployed_root}/"
install -d -o "${runtime_user}" -g "${runtime_user}" -m 0750 \
    "${deployed_root}/log" "${deployed_root}/cache" "${deployed_root}/cache/audio" "${deployed_root}/cache/voices"
if [[ -n ${commit} ]]; then
    printf '{"version":"git-%s"}\n' "${commit}" > "${deployed_root}/build-info.json"
    chmod 0644 "${deployed_root}/build-info.json"
fi
env COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_HOME=/root/.config/composer \
    composer install --working-dir="${deployed_root}" --no-dev --no-interaction --no-progress --optimize-autoloader

install -d -o "${runtime_user}" -g "${runtime_user}" -m 0750 /var/lib/chim /var/lib/chim/plugins /var/lib/chim/db-backups
install -d -o root -g "${runtime_user}" -m 2770 /var/log/chim-diagnostics

# A new install gets its own role, database and config. An existing config keeps its database and password.
config="${deployed_root}/config/config.inc.php"
if [[ ! -f ${config} ]]; then
    install -d -m 0700 "${secrets_dir}"
    [[ -s ${secrets_dir}/database-password ]] || (umask 077 && openssl rand -hex 32 > "${secrets_dir}/database-password")
    database_password=$(< "${secrets_dir}/database-password")
    if runuser -u postgres -- psql -Atqc "SELECT 1 FROM pg_roles WHERE rolname='${database_role}'" | grep -qx 1; then
        runuser -u postgres -- psql -q -v ON_ERROR_STOP=1 -c "ALTER ROLE ${database_role} LOGIN PASSWORD '${database_password}'"
    else
        runuser -u postgres -- psql -q -v ON_ERROR_STOP=1 -c "CREATE ROLE ${database_role} LOGIN PASSWORD '${database_password}'"
    fi
    if ! runuser -u postgres -- psql -Atqc "SELECT 1 FROM pg_database WHERE datname='${database}'" | grep -qx 1; then
        runuser -u postgres -- createdb --template=template0 --owner="${database_role}" --encoding=UTF8 "${database}"
    fi
    sed -e "s/^    'database' => '',$/    'database' => '${database}',/" \
        -e "s/^    'username' => '',$/    'username' => '${database_role}',/" \
        -e "s/^    'password' => '',$/    'password' => '${database_password}',/" \
        "${deployed_root}/config/config.inc.tmpl.php" > "${config}.new"
    grep -q "'password' => '${database_password}'," "${config}.new" || fail "Could not write ${config} from its template."
    chown root:"${runtime_user}" "${config}.new"
    chmod 0640 "${config}.new"
    mv -f "${config}.new" "${config}"
fi
# The CHIM login cannot create extensions or roles: pgvector and the chim_plugins role plugin SQL runs as
# (managers/PluginManager/README.md) are made here; migrate.php and plugins.php scan finish the setup.
read_config() {
    runuser -u "${runtime_user}" -- php -r '$c = include $argv[1]; echo is_array($c) ? (string) ($c[$argv[2]] ?? "") : "";' \
        "${config}" "$1"
}
database_name=$(read_config database)
database_user=$(read_config username)
[[ ${database_name} =~ ^[A-Za-z_][A-Za-z0-9_]*$ && ${database_user} =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]] \
    || fail "${config} names no usable database and username."
runuser -u postgres -- psql -q -v ON_ERROR_STOP=1 -d "${database_name}" -c 'CREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA public' \
    || fail "pgvector is missing. Install the postgresql pgvector package for this PostgreSQL version."
runuser -u postgres -- psql -q -v ON_ERROR_STOP=1 -d "${database_name}" \
    -c "DO \$\$ BEGIN IF to_regrole('chim_plugins') IS NULL THEN CREATE ROLE chim_plugins NOLOGIN; END IF; END \$\$" \
    -c "GRANT chim_plugins TO \"${database_user}\""
(cd "${deployed_root}" && runuser -u "${runtime_user}" -- php bin/migrate.php) || fail "bin/migrate.php failed; the database was not changed past the failed step."
(cd "${deployed_root}" && runuser -u "${runtime_user}" -- php bin/plugins.php scan >/dev/null) \
    || echo "Warning: plugins.php scan failed; press Scan on Server Plugins to finish the plugin database setup." >&2

# Apache: ports.conf owns the Listen line (Core removes it with the site on uninstall).
a2enmod rewrite proxy proxy_http proxy_wstunnel >/dev/null
# PHP's log goes to log/php-errors.log beside the notify-server and worker output, where Server Logs reads it.
sed -e '/^# Listen on every address/,/^Listen[[:space:]]/d' -e '/^Listen[[:space:]]/d' -e "s/<VirtualHost \*:8100>/<VirtualHost *:${http_port}>/" \
    -e "/^<VirtualHost /a\\    <IfModule php_module>\\n        php_admin_value error_log ${deployed_root}/log/php-errors.log\\n    </IfModule>" \
    "${deployed_root}/examples/apache/chim-site.conf" > "/etc/apache2/sites-available/${site}"
chmod 0644 "/etc/apache2/sites-available/${site}"
sed -i -E "/^Listen[[:space:]]+((127\\.0\\.0\\.1|0\\.0\\.0\\.0):)?${http_port}$/d" "${ports_conf}"
printf 'Listen 0.0.0.0:%s\n' "${http_port}" >> "${ports_conf}"
a2ensite "${site}" >/dev/null
apache2ctl configtest
service apache2 restart

# A hand-made /etc/init.d/chim (a manual install's) is kept once in /etc/chim before it is replaced.
if [[ -e /etc/init.d/chim ]] && ! grep -q '^# chim-distro-init' /etc/init.d/chim && [[ ! -e ${secrets_dir}/init.d-chim.before-distro ]]; then
    install -d -m 0700 "${secrets_dir}"
    cp -p /etc/init.d/chim "${secrets_dir}/init.d-chim.before-distro"
    echo "Kept the earlier /etc/init.d/chim as ${secrets_dir}/init.d-chim.before-distro." >&2
fi
install -m 0755 "${deployed_root}/examples/services/chim-init" /etc/init.d/chim
sed "s#/opt/chim-runtime/log/#${deployed_root}/log/#g" "${deployed_root}/examples/services/chim-logrotate" > /etc/logrotate.d/chim
chmod 0644 /etc/logrotate.d/chim
# Daily log retention and message queue cleanup, run with this distro's PHP from the deployed folder.
for job in chim-log-maintenance chim-message-maintenance; do
    sed -e "s#/opt/chim-runtime/php-8.4.27/bin/php#$(command -v php)#" -e "s#cd /opt/chim #cd ${deployed_root} #" \
        "${deployed_root}/examples/services/${job}.cron" > "/etc/cron.d/${job}"
    chmod 0644 "/etc/cron.d/${job}"
done
command -v update-rc.d >/dev/null && update-rc.d chim defaults >/dev/null
service chim start
sleep 1
service chim status >/dev/null || fail "The chim service exited during startup; see ${deployed_root}/log/*.out."

health=$(curl --fail --silent --show-error --max-time 20 "http://127.0.0.1:${http_port}/chim/api/v1/health") \
    || fail "CHIM's health route did not answer on port ${http_port}."
[[ ${health} == *'"status":"ok"'* && ${health} == *"\"product_version\":\"${product_version}\""* ]] || fail "Unexpected health response: ${health:0:300}"

echo "Deployed CHIM ${product_version} (${commit:-unknown build}) to ${deployed_root}."
echo "Server UI: http://<this machine's address>:${http_port}/chim/ui/"
