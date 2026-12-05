#!/bin/sh
# Chooses how nginx reaches PHP-FPM. tcp (default) keeps the image config
# unchanged: fastcgi_pass drupal:9000. socket derives a config that passes to
# the Unix socket in /run/php-fpm, a volume shared only with Drupal, and starts
# nginx with it. The derived files live in a private /tmp directory because
# nginx runs unprivileged and /etc/nginx stays read-only.
set -eu

if [ "${1:-}" = nginx ]; then
  (umask 077; mkdir -p /tmp/nginx)
fi

case "${PHP_FPM_TRANSPORT:-tcp}" in
  tcp) exec /docker-entrypoint.sh "$@" ;;
  socket) ;;
  *)
    echo "ERROR: PHP_FPM_TRANSPORT must be tcp or socket (got '${PHP_FPM_TRANSPORT}')" >&2
    exit 1
    ;;
esac

if [ "${1:-}" != nginx ]; then
  exec /docker-entrypoint.sh "$@"
fi

umask 077
config_dir=/tmp/beantragt-php-fpm
if ! mkdir "$config_dir" 2>/dev/null; then
  if [ -L "$config_dir" ] || [ ! -d "$config_dir" ] \
    || [ "$(stat -c '%u:%a' "$config_dir")" != "$(id -u):700" ]; then
    echo "ERROR: cannot use nginx socket config directory $config_dir" >&2
    exit 1
  fi
fi

# Replaces exactly one directive line, or fails.
derive_config() {
  if ! awk -v old="$2" -v new="$3" '
    $0 ~ ("^[[:space:]]*" old "[[:space:]]*$") {
      sub(/[^[:space:]].*$/, new)
      matches++
    }
    { print }
    END { if (matches != 1) exit 1 }
  ' "$1"; then
    echo "ERROR: nginx socket mode requires exactly one matching directive in $1 ($2)" >&2
    exit 1
  fi
}

derive_config /etc/nginx/conf.d/default.conf 'fastcgi_pass drupal:9000;' \
  'fastcgi_pass unix:/run/php-fpm/php-fpm.sock;' > "$config_dir/default.conf"
derive_config /etc/nginx/nginx.conf 'include /etc/nginx/conf[.]d/[*][.]conf;' \
  "include $config_dir/default.conf;" > "$config_dir/nginx.conf"
# nginx resolves relative includes such as fastcgi_params against the main
# config's directory.
for shared in fastcgi_params mime.types; do
  ln -sf "/etc/nginx/$shared" "$config_dir/$shared"
done

shift
exec /docker-entrypoint.sh nginx -c "$config_dir/nginx.conf" "$@"
