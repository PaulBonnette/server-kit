#!/usr/bin/env python3
# Written by server-kit (setup): changes here are replaced.
#
# One line per finished day (UTC) in the summary file, from Caddy's JSON access
# log and its rolled copies: visitors, page views, requests, bytes, 404s, bot
# requests, top pages and referrers. Numbers only: addresses are used in memory
# to count visitors and never written, so the summary can be kept for good
# while the log itself is deleted after a few days. Days already in the
# summary are skipped, and today is left until it's over.
#
# Usage: daily-stats.py [access log] [summary file]
import collections
import datetime
import glob
import gzip
import hashlib
import json
import os
import re
import sys
from urllib.parse import urlparse

LOG = sys.argv[1] if len(sys.argv) > 1 else '/var/log/caddy/access.log'
OUT = sys.argv[2] if len(sys.argv) > 2 else '/var/lib/server-kit/stats.jsonl'
TOP = 10
BOT = re.compile(r'bot|crawl|spider|slurp|curl|wget|python|httpx|go-http|java/|okhttp|libwww|scan|headless|monitor|uptime|preview|facebookexternalhit', re.I)

done = set()
if os.path.exists(OUT):
    with open(OUT) as f:
        for line in f:
            try:
                done.add(json.loads(line)['date'])
            except (ValueError, KeyError):
                pass

today = datetime.datetime.now(datetime.timezone.utc).date().isoformat()


def new_day():
    return {'visitors': set(), 'page_views': 0, 'requests': 0, 'bytes': 0, 'not_found': 0, 'bot_requests': 0,
            'pages': collections.Counter(), 'referrers': collections.Counter()}


days = collections.defaultdict(new_day)
for path in sorted(glob.glob(LOG + '*')):
    opener = gzip.open if path.endswith('.gz') else open
    try:
        f = opener(path, 'rt', errors='replace')
    except OSError:
        continue
    with f:
        for line in f:
            try:
                e = json.loads(line)
            except ValueError:
                continue
            ts = e.get('ts')
            if not isinstance(ts, (int, float)):
                continue
            day = datetime.datetime.fromtimestamp(ts, datetime.timezone.utc).date().isoformat()
            if day >= today or day in done:
                continue
            r = e.get('request') or {}
            headers = r.get('headers') or {}
            ua = (headers.get('User-Agent') or [''])[0]
            status = int(e.get('status') or 0)
            d = days[day]
            d['requests'] += 1
            d['bytes'] += int(e.get('size') or 0)
            if status == 404:
                d['not_found'] += 1
            if not ua or BOT.search(ua):
                d['bot_requests'] += 1
                continue
            ip = r.get('client_ip') or r.get('remote_ip') or ''
            d['visitors'].add(hashlib.sha256((ip + '|' + ua).encode()).digest()[:8])
            ctype = ((e.get('resp_headers') or {}).get('Content-Type') or [''])[0]
            if r.get('method') == 'GET' and 200 <= status < 400 and ctype.startswith('text/html'):
                d['page_views'] += 1
                d['pages'][(r.get('uri') or '/').split('?')[0]] += 1
                host = (r.get('host') or '').lower()
                ref = urlparse((headers.get('Referer') or [''])[0]).hostname or ''
                if ref and ref != host and not ref.endswith('.' + host) and not host.endswith('.' + ref):
                    d['referrers'][ref] += 1

# Made even with no finished day yet: an empty summary says the timer is in place.
os.makedirs(os.path.dirname(OUT), exist_ok=True)
with open(OUT, 'a') as f:
    for day in sorted(days):
        d = days[day]
        f.write(json.dumps({
            'date': day, 'visitors': len(d['visitors']), 'page_views': d['page_views'],
            'requests': d['requests'], 'bytes': d['bytes'], 'not_found': d['not_found'],
            'bot_requests': d['bot_requests'],
            'pages': d['pages'].most_common(TOP), 'referrers': d['referrers'].most_common(TOP),
        }, separators=(',', ':')) + '\n')
print(f'{len(days)} day(s) added')
