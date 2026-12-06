#!/bin/sh
# Written by server-kit (composer server alerts): changes here are replaced.
# Run by PAM (pam_exec, /etc/pam.d/sshd) whenever an SSH session opens. For the users in
# /etc/server-kit/login-alert.conf it sends a message to your phone through ntfy:
#   ALWAYS      every login, but logins from the same address within QUIET seconds of the
#               last one are one message (a deploy or setup logs in many times)
#   FIRST_TIME  only a login from an address that user hasn't logged in from before
# Addresses: IPv6 counts by its /64 network, since phones and home routers change the rest.
# It never blocks or slows a login: every failure is ignored, and the message is sent in the background.

[ "$PAM_TYPE" = open_session ] || exit 0
conf=/etc/server-kit/login-alert.conf
[ -r "$conf" ] || exit 0
. "$conf" 2>/dev/null || exit 0
[ -n "$NTFY_TOPIC" ] || exit 0

user=$PAM_USER
from=${PAM_RHOST:-unknown}
case " $ALWAYS " in
  *" $user "*) mode=always ;;
  *) case " $FIRST_TIME " in *" $user "*) mode=first-time ;; *) exit 0 ;; esac ;;
esac

place=$from
case "$from" in
  *:*) place=$(python3 -c 'import ipaddress, sys; print(ipaddress.ip_network(sys.argv[1] + "/64", strict=False))' "$from" 2>/dev/null) || place=$from ;;
esac
dir=/var/lib/server-kit/login-alert
mkdir -p -m 700 "$dir" 2>/dev/null

if [ "$mode" = first-time ]; then
  if grep -qxF "$place" "$dir/$user" 2>/dev/null; then exit 0; fi
  echo "$place" >> "$dir/$user"
  title="$user logged in to $NAME from a new address"
else
  # One message for a run of logins from the same place: each login restarts the quiet time.
  now=$(date +%s)
  read -r last_place last_time 2>/dev/null < "$dir/$user.last" || true
  echo "$place $now" > "$dir/$user.last" 2>/dev/null
  if [ "$last_place" = "$place" ] && [ $((now - ${last_time:-0})) -lt "${QUIET:-600}" ]; then exit 0; fi
  title="$user logged in to $NAME"
fi

priority=high
[ "$user" = root ] && priority=urgent
message="$user logged in to $NAME ($(hostname)) from $from at $(date '+%Y-%m-%d %H:%M %Z')."
[ "$mode" = first-time ] && message="$message First login as $user from this address."

curl -fsS -m 10 -H "Title: $title" -H "Priority: $priority" -H "Tags: key" \
  -d "$message" "$NTFY_URL/$NTFY_TOPIC" >/dev/null 2>&1 </dev/null &
exit 0
