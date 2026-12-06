#!/bin/sh
# Written by server-kit (composer server alerts): changes here are replaced.
# Run by fail2ban (jail server-kit-failed-login, action server-kit-ntfy) when an SSH login
# fails: a key that isn't allowed, a user that doesn't exist or may not log in (root), a
# client that gives up while logging in. Sends a message to your phone through ntfy, with
# the log lines about that address. fail2ban then ignores the address for an hour (it is
# not blocked: that's the sshd jail's job), so a burst of tries is one message.
# Arguments: the address, and how many failures fail2ban counted.

ip=$1
failures=${2:-1}
conf=/etc/server-kit/login-alert.conf
[ -r "$conf" ] || exit 0
. "$conf" 2>/dev/null || exit 0
[ -n "$NTFY_TOPIC" ] || exit 0
case "$ip" in *[!0-9A-Fa-f.:]*|'') exit 0 ;; esac

lines=$(journalctl -q --no-pager -o cat --since '-15min' _COMM=sshd _COMM=sshd-session _COMM=sshd-auth 2>/dev/null \
  | grep -F "$ip" | grep -viE 'accepted|session (opened|closed)' | tail -n 4)
case "$lines" in
  *root*|*ROOT*) title="Failed login as root on $NAME"; priority=urgent ;;
  *) title="Failed login on $NAME"; priority=high ;;
esac
message="Failed SSH login on $NAME ($(hostname)) from $ip at $(date '+%Y-%m-%d %H:%M %Z')."
[ -n "$lines" ] && message="$message
$lines"
message="$message
More tries from $ip in the next hour send no new message."

curl -fsS -m 10 -H "Title: $title" -H "Priority: $priority" -H "Tags: warning" \
  -d "$message" "$NTFY_URL/$NTFY_TOPIC" >/dev/null 2>&1 </dev/null
exit 0
