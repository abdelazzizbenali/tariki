#!/bin/sh
set -eu

# Render terminates TLS and forwards HTTP to the port in PORT (default: 10000).
port="${PORT:-8080}"
printf 'Listen %s\n' "$port" > /etc/apache2/ports.conf
# Keep the default virtual host aligned with the dynamically assigned port.
sed -i "s/:80>/:${port}>/g" /etc/apache2/sites-available/*.conf

exec apache2-foreground
