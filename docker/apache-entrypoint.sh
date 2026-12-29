#!/bin/sh
set -eu

# The hosting platform terminates TLS and forwards HTTP to the port in PORT.
port="${PORT:-8080}"
printf 'Listen %s\n' "$port" > /etc/apache2/ports.conf
sed -i "s/:80>/:${port}>/g" /etc/apache2/sites-available/*.conf

exec apache2-foreground
