#!/bin/sh
# Written by server-kit (deploy): changes here are replaced.
# systemd reads a comment after a value as part of the value (PORT=80  # web → "80  # web").
# This copies a project's .env without those comments: clean-env FROM TO.
# A # inside quotes, or with no space before it, belongs to the value.
[ -r "$1" ] || exit 0
umask 077
k='^([[:space:]]*[A-Za-z_][A-Za-z0-9_]*=)'
q="(\"([^\"\\\\]|\\\\.)*\"|'[^']*')"
u="[^\"'#[:space:]]([^[:space:]]|[[:space:]]+[^#[:space:]])*"
c='[[:space:]]+#.*$'
sed -E -e "s/${k}${c}/\\1/" -e t \
    -e "s/^([[:space:]]*[A-Za-z_][A-Za-z0-9_]*=[[:space:]]*${q})${c}/\\1/" -e t \
    -e "s/^([[:space:]]*[A-Za-z_][A-Za-z0-9_]*=[[:space:]]*${u})${c}/\\1/" "$1" > "$2"
