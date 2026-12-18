#!/usr/bin/env python3
"""server-kit vault: what an sftp-backup server runs. Written by `composer server setup`; changes here are replaced.

Other servers push their backups here over SFTP, with a key that may only add files to its own upload folder
(no listing, reading, deleting or renaming). This script, run by systemd timers as root:

  ingest    check each new upload (a whole zip), move it into the store the sources can't reach, clear it from the upload folder
  rotate    keep the newest backup of the last N days, weeks, months and years, delete the rest (never the newest)
  status    what is here, per source, as JSON (ops asks for this over SSH)
  alert     a phone message (ntfy) when a source has gone quiet, and when it is back
  restore   open the newest backup of each source and check that it restores (SQLite is loaded; other databases are read)
  add-client / remove-client   let a source in with its public key, or lock it out (its backups stay)

Layout under VAULT_ROOT (/srv/vault):
  clients/bk-NAME/upload   the source's chroot: the only place it can write
  keys/bk-NAME             its authorized_keys (root's, so it can't change them)
  store/NAME/              sealed backups, root only: <time ingested>__<name>.zip
  ledger/NAME.json         what the jobs did
  rejected/NAME/           uploads that failed the check
"""
import argparse
import datetime as dt
import gzip
import hashlib
import json
import os
import re
import shutil
import signal
import sqlite3
import subprocess
import sys
import tempfile
import time
import urllib.request
import zipfile

ROOT = os.environ.get('VAULT_ROOT', '/srv/vault')
CONF = os.environ.get('VAULT_CONF', '/etc/server-kit/vault.conf')
STABLE_SECONDS = int(os.environ.get('VAULT_STABLE_SECONDS', '90'))   # an upload still being written isn't touched
NAME = re.compile(r'^[a-z][a-z0-9]{0,26}$')
STAMP = '%Y%m%dT%H%M%SZ'
DEFAULTS = {
    'retention': {'daily': 7, 'weekly': 4, 'monthly': 12, 'yearly': 5},
    'max_age_hours': 26,     # a source silent for longer is a problem
    'quota_mb': 5000,        # per source; 0 = no limit
    'restore_days': 30,      # how often each source's newest backup is restored
    'ntfy': {},              # {"url": "https://ntfy.sh", "topic": "..."}
    'name': 'vault',
}
KEY = re.compile(r'^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)|sk-ssh-ed25519@openssh\.com) [A-Za-z0-9+/=]+( [^\r\n]*)?$')


def now():
    if os.environ.get('VAULT_NOW'):
        return dt.datetime.fromtimestamp(int(os.environ['VAULT_NOW']), dt.timezone.utc)
    return dt.datetime.now(dt.timezone.utc)


def iso(moment):
    return moment.strftime('%Y-%m-%dT%H:%M:%SZ') if moment else None


def parse_iso(text):
    return dt.datetime.strptime(text, '%Y-%m-%dT%H:%M:%SZ').replace(tzinfo=dt.timezone.utc) if text else None


def conf():
    merged = json.loads(json.dumps(DEFAULTS))
    try:
        with open(CONF) as handle:
            given = json.load(handle)
    except (OSError, ValueError):
        given = {}
    for key, value in given.items():
        if isinstance(value, dict) and isinstance(merged.get(key), dict):
            merged[key].update(value)
        else:
            merged[key] = value
    if not merged['ntfy'].get('topic'):
        # No topic of its own: the login alerts' (composer server alerts) go to the same phone.
        try:
            with open(os.environ.get('VAULT_LOGIN_ALERT_CONF', '/etc/server-kit/login-alert.conf')) as handle:
                for line in handle:
                    found = re.match(r"^(NTFY_URL|NTFY_TOPIC)=(.*)$", line.strip())
                    if found:
                        merged['ntfy'][found.group(1)[5:].lower()] = found.group(2).strip('\'"')
        except OSError:
            pass
    return merged


def path(*parts):
    return os.path.join(ROOT, *parts)


def user_of(name):
    return 'bk-' + name


def clients():
    """The sources that have been let in: bk-NAME folders under clients/."""
    try:
        entries = sorted(os.listdir(path('clients')))
    except OSError:
        return []
    return [e[3:] for e in entries if e.startswith('bk-') and NAME.match(e[3:])]


def load_ledger(name):
    try:
        with open(path('ledger', name + '.json')) as handle:
            return json.load(handle)
    except (OSError, ValueError):
        return {}


def save_ledger(name, ledger):
    os.makedirs(path('ledger'), exist_ok=True)
    target = path('ledger', name + '.json')
    with open(target + '.tmp', 'w') as handle:
        json.dump(ledger, handle, indent=1, sort_keys=True)
    os.replace(target + '.tmp', target)


def store_files(name):
    """Sealed backups of one source, oldest first: [(moment, file name, bytes)]."""
    found = []
    directory = path('store', name)
    try:
        names = os.listdir(directory)
    except OSError:
        return found
    for entry in names:
        try:
            moment = dt.datetime.strptime(entry.split('__', 1)[0], STAMP).replace(tzinfo=dt.timezone.utc)
        except ValueError:
            continue
        found.append((moment, entry, os.stat(os.path.join(directory, entry)).st_size))
    return sorted(found)


def store_bytes(name):
    return sum(size for _, _, size in store_files(name))


def sha256(file):
    digest = hashlib.sha256()
    with open(file, 'rb') as handle:
        for chunk in iter(lambda: handle.read(1 << 20), b''):
            digest.update(chunk)
    return digest.hexdigest()


def whole_zip(file):
    """(ok, why not)"""
    try:
        if os.path.getsize(file) == 0:
            return False, 'the file is empty'
        if not zipfile.is_zipfile(file):
            return False, 'not a zip file'
        with zipfile.ZipFile(file) as archive:
            bad = archive.testzip()
        return (False, 'the zip is damaged at ' + bad) if bad else (True, '')
    except (OSError, zipfile.BadZipFile, RuntimeError) as error:
        return False, 'the zip could not be read: ' + str(error)[:120]


# ---------------------------------------------------------------- ingest

def reject(name, ledger, file, why):
    directory = path('rejected', name)
    os.makedirs(directory, exist_ok=True)
    target = os.path.join(directory, now().strftime(STAMP) + '__' + re.sub(r'[^A-Za-z0-9._-]', '_', os.path.basename(file)))
    shutil.move(file, target)
    ledger.setdefault('rejected', []).append({'at': iso(now()), 'file': os.path.basename(target), 'why': why})
    ledger['rejected'] = ledger['rejected'][-20:]
    kept = sorted(os.listdir(directory))
    for old in kept[:-20]:
        os.remove(os.path.join(directory, old))
    print('rejected %s/%s: %s' % (name, os.path.basename(file), why))


def ingest():
    settings = conf()
    limit = int(settings['quota_mb']) * 1048576
    moved = 0
    for name in clients():
        ledger = load_ledger(name)
        upload = path('clients', user_of(name), 'upload')
        for folder, _, files in os.walk(upload):
            for entry in files:
                file = os.path.join(folder, entry)
                relative = os.path.relpath(file, upload)
                if os.path.islink(file):
                    os.remove(file)
                    continue
                if time.time() - os.stat(file).st_mtime < STABLE_SECONDS:
                    continue
                ok, why = whole_zip(file)
                size = os.path.getsize(file)
                if ok and limit and store_bytes(name) + size > limit:
                    ok, why = False, 'over the quota of %d MB' % settings['quota_mb']
                if not ok:
                    reject(name, ledger, file, why)
                    continue
                os.makedirs(path('store', name), exist_ok=True)
                label = re.sub(r'[^A-Za-z0-9._-]', '_', relative.replace(os.sep, '__'))
                target = path('store', name, now().strftime(STAMP) + '__' + label)
                counter = 1
                while os.path.exists(target):
                    target = path('store', name, now().strftime(STAMP) + '__%d__' % counter + label)
                    counter += 1
                shutil.move(file, target)
                os.chmod(target, 0o400)
                ledger.setdefault('sha256', {})[os.path.basename(target)] = sha256(target)
                ledger['last_backup'] = {'at': iso(now()), 'file': os.path.basename(target), 'bytes': size, 'verified': True}
                moved += 1
                print('stored %s/%s' % (name, os.path.basename(target)))
        # Folders the source made are left empty: take them away, but never the upload folder.
        for folder, _, _ in sorted(os.walk(upload), reverse=True):
            if folder != upload:
                try:
                    os.rmdir(folder)
                except OSError:
                    pass
        ledger['last_ingest'] = iso(now())
        save_ledger(name, ledger)
    return moved


# ---------------------------------------------------------------- rotate

def keep_tiers(items, retention):
    """Which backups each tier keeps: the newest of each of the last N days/weeks/months/years that have one.
    items: [(moment, file name)] oldest first. Returns {tier: set of names}."""
    keys = {
        'daily': lambda m: (m.year, m.month, m.day),
        'weekly': lambda m: m.isocalendar()[:2],
        'monthly': lambda m: (m.year, m.month),
        'yearly': lambda m: m.year,
    }
    tiers = {}
    for tier, key in keys.items():
        seen, kept = set(), set()
        for moment, file in reversed(items):
            k = key(moment)
            if k in seen:
                continue
            if len(seen) >= int(retention.get(tier, 0)):
                break
            seen.add(k)
            kept.add(file)
        tiers[tier] = kept
    return tiers


def keepers(items, retention):
    kept = set()
    for names in keep_tiers(items, retention).values():
        kept |= names
    if items:
        kept.add(items[-1][1])   # the newest is never deleted
    return kept


def rotate(dry_run=False):
    retention = conf()['retention']
    removed = 0
    for name in clients():
        files = store_files(name)
        items = [(moment, file) for moment, file, _ in files]
        keep = keepers(items, retention)
        ledger = load_ledger(name)
        for moment, file in items:
            if file in keep:
                continue
            removed += 1
            print('%s %s/%s' % ('would delete' if dry_run else 'deleted', name, file))
            if not dry_run:
                target = path('store', name, file)
                os.chmod(target, 0o600)
                os.remove(target)
                ledger.get('sha256', {}).pop(file, None)
        if not dry_run:
            ledger['last_rotation'] = iso(now())
            save_ledger(name, ledger)
    return removed


# ---------------------------------------------------------------- status

def status(only=None):
    settings = conf()
    moment = now()
    out = {'now': iso(moment), 'name': settings['name'], 'max_age_hours': settings['max_age_hours'], 'sources': {}}
    for name in clients():
        if only and name != only:
            continue
        files = store_files(name)
        ledger = load_ledger(name)
        items = [(m, f) for m, f, _ in files]
        tiers = keep_tiers(items, settings['retention'])
        newest = files[-1] if files else None
        key_file = path('keys', user_of(name))
        out['sources'][name] = {
            'enabled': os.path.exists(key_file) and os.path.getsize(key_file) > 0,
            'registered_at': ledger.get('registered_at'),
            'newest': {'at': iso(newest[0]), 'file': newest[1], 'bytes': newest[2], 'verified': True,
                       'sha256': ledger.get('sha256', {}).get(newest[1])} if newest else None,
            'files': len(files),
            'kept': {tier: len(names) for tier, names in tiers.items()},
            'bytes': sum(size for _, _, size in files),
            'quota_mb': settings['quota_mb'],
            'restore': ledger.get('restore'),
            'last_ingest': ledger.get('last_ingest'),
            'last_rotation': ledger.get('last_rotation'),
            'rejected': ledger.get('rejected', [])[-3:],
        }
    return out


# ---------------------------------------------------------------- alert

def notify(settings, title, message, priority='high', tags='warning', dry_run=False):
    ntfy = settings.get('ntfy') or {}
    if dry_run:
        print(json.dumps({'title': title, 'message': message}))
        return True
    if not ntfy.get('topic'):
        return False
    request = urllib.request.Request(
        '%s/%s' % ((ntfy.get('url') or 'https://ntfy.sh').rstrip('/'), ntfy['topic']),
        data=message.encode(), method='POST',
        headers={'Title': title, 'Priority': priority, 'Tags': tags})
    try:
        urllib.request.urlopen(request, timeout=10).read()
        return True
    except Exception as error:   # a message that can't be sent must not stop the others
        print('ntfy failed: %s' % error, file=sys.stderr)
        return False


def alert(dry_run=False):
    settings = conf()
    moment = now()
    limit = dt.timedelta(hours=float(settings['max_age_hours']))
    sent = 0
    for name, info in status()['sources'].items():
        ledger = load_ledger(name)
        if not info['enabled']:
            continue
        newest = parse_iso(info['newest']['at']) if info['newest'] else None
        since = newest or parse_iso(info['registered_at'])
        quiet = since is not None and moment - since > limit
        if newest is None and since is None:
            quiet = False   # let in but no date to count from
        alerted = parse_iso(ledger.get('alerted_at'))
        if quiet and (alerted is None or moment - alerted > dt.timedelta(hours=12)):
            hours = int((moment - since).total_seconds() // 3600)
            what = 'no backup from %s for %dh' % (name, hours) if newest else '%s has never sent a backup (let in %dh ago)' % (name, hours)
            if notify(settings, '%s: %s' % (settings['name'], what), 'The newest sealed backup is %s. Check %s.' % (info['newest']['at'] if newest else 'missing', name), dry_run=dry_run):
                sent += 1
                if not dry_run:
                    ledger['alerted_at'] = iso(moment)
        elif not quiet and ledger.get('alerted_at'):
            if notify(settings, '%s: backups from %s are back' % (settings['name'], name), 'The newest is %s.' % info['newest']['at'], priority='default', tags='white_check_mark', dry_run=dry_run):
                sent += 1
                if not dry_run:
                    ledger['alerted_at'] = None
        quota = int(settings['quota_mb']) * 1048576
        full = bool(quota) and info['bytes'] > quota * 0.9
        if full and not ledger.get('quota_alerted'):
            if notify(settings, '%s: %s is nearly over its quota' % (settings['name'], name), '%d of %d MB used. New uploads are refused when it is full.' % (info['bytes'] // 1048576, settings['quota_mb']), dry_run=dry_run):
                sent += 1
                if not dry_run:
                    ledger['quota_alerted'] = True
        elif not full and ledger.get('quota_alerted') and not dry_run:
            ledger['quota_alerted'] = False
        if not dry_run:
            save_ledger(name, ledger)
    return sent


# ---------------------------------------------------------------- restore

class TooSlow(Exception):
    pass


def deny_attach(action, *_):
    # A dump is a source's own SQL: it may not reach out of its throwaway database.
    return sqlite3.SQLITE_DENY if action in (sqlite3.SQLITE_ATTACH, sqlite3.SQLITE_DETACH) else sqlite3.SQLITE_OK


def restore_check(file):
    """Open one backup and say whether it restores: (result, detail). result: ok, partial (read but not loaded) or failed."""
    ok, why = whole_zip(file)
    if not ok:
        return 'failed', why
    with zipfile.ZipFile(file) as archive:
        names = [n for n in archive.namelist() if not n.endswith('/')]
        dumps = [n for n in names if re.search(r'(^|/)db-dumps/[^/]+\.sql(\.gz)?$', n)]
        if not dumps:
            return 'failed', 'no database dump inside (%d files)' % len(names)
        if not any(re.search(r'(^|/)\.env$', n) for n in names):
            return 'failed', "the backup has the database but not .env: without APP_KEY its encrypted data can't be read"
        dump = dumps[0]
        engine = os.path.basename(dump).split('-', 1)[0]
        opener = gzip.GzipFile if dump.endswith('.gz') else (lambda fileobj: fileobj)
        tables = 0
        with archive.open(dump) as raw:
            stream = opener(fileobj=raw) if dump.endswith('.gz') else raw
            if engine != 'sqlite':
                for line in stream:
                    if re.match(rb'^\s*CREATE TABLE', line, re.I):
                        tables += 1
                if tables == 0:
                    return 'failed', 'the %s dump has no tables' % engine
                return 'partial', 'the %s dump lists %d tables and %d files with .env (read, not loaded yet)' % (engine, tables, len(names))
            with tempfile.TemporaryDirectory() as scratch:
                conn = sqlite3.connect(os.path.join(scratch, 'restored.db'))
                conn.set_authorizer(deny_attach)
                buffer = ''
                try:
                    for line in stream:
                        buffer += line.decode('utf-8', 'replace')
                        if sqlite3.complete_statement(buffer):
                            conn.execute(buffer)
                            buffer = ''
                    conn.commit()
                    if conn.execute('PRAGMA integrity_check').fetchone()[0] != 'ok':
                        return 'failed', 'the restored SQLite database is damaged'
                    tables = [r[0] for r in conn.execute("select name from sqlite_master where type='table' and name not like 'sqlite_%'")]
                    rows = sum(conn.execute('select count(*) from "%s"' % t.replace('"', '""')).fetchone()[0] for t in tables)
                except sqlite3.Error as error:
                    return 'failed', "SQLite couldn't load the dump: " + str(error)[:160]
                finally:
                    conn.close()
        if not tables:
            return 'failed', 'the SQLite dump has no tables'
        return 'ok', 'restored into a new SQLite database: %d tables, %d rows, %d files with .env' % (len(tables), rows, len(names))


def restore(only=None, due=False):
    settings = conf()
    moment = now()
    count = 0
    for name in clients():
        if only and name != only:
            continue
        files = store_files(name)
        if not files:
            continue
        ledger = load_ledger(name)
        last = parse_iso((ledger.get('restore') or {}).get('at'))
        if due and last and moment - last < dt.timedelta(days=int(settings['restore_days'])):
            continue
        file = files[-1][1]

        def too_slow(*_):
            raise TooSlow()
        signal.signal(signal.SIGALRM, too_slow)
        signal.alarm(1800)
        try:
            result, detail = restore_check(path('store', name, file))
        except TooSlow:
            result, detail = 'failed', 'the restore took over 30 minutes'
        except Exception as error:   # a hostile dump must not take the job down
            result, detail = 'failed', 'the restore crashed: %s' % str(error)[:160]
        finally:
            signal.alarm(0)
        ledger['restore'] = {'at': iso(now()), 'result': result, 'detail': detail, 'file': file}
        save_ledger(name, ledger)
        print('%s: %s: %s' % (name, result, detail))
        count += 1
    return count


# ---------------------------------------------------------------- clients

def add_client(name, key, address=None):
    if not NAME.match(name):
        sys.exit('error=%s is not a name for a source: lowercase letters and digits, starting with a letter (27 at most)' % name)
    if not KEY.match(key.strip()):
        sys.exit('error=that is not a public SSH key (it starts with ssh-ed25519 or ssh-rsa)')
    user = user_of(name)
    chroot = path('clients', user)
    root_mode = os.geteuid() == 0 and not os.environ.get('VAULT_NO_USERS')
    if root_mode and subprocess.run(['id', user], capture_output=True).returncode != 0:
        subprocess.run(['groupadd', '-f', 'backupclients'], check=True)
        subprocess.run(['useradd', '--system', '--no-create-home', '--home-dir', chroot, '--shell', '/usr/sbin/nologin',
                        '--gid', 'backupclients', user], check=True)
    os.makedirs(os.path.join(chroot, 'upload'), exist_ok=True)
    os.makedirs(path('keys'), exist_ok=True)
    os.makedirs(path('store', name), exist_ok=True)
    os.chmod(chroot, 0o755)                      # sshd wants the chroot root's, and nobody else's to write
    # The source may add files and go into folders, not list or read. (Not root, as in tests: its owner must see in.)
    os.chmod(os.path.join(chroot, 'upload'), 0o300 if root_mode else 0o700)
    if root_mode:
        os.chown(chroot, 0, 0)
        shutil.chown(os.path.join(chroot, 'upload'), user=user)
        os.chmod(path('store'), 0o700)
        os.chmod(path('store', name), 0o700)
    options = 'restrict' + (',from="%s"' % address if address else '')
    with open(path('keys', user), 'w') as handle:
        handle.write('%s %s\n' % (options, key.strip()))
    os.chmod(path('keys', user), 0o644)
    ledger = load_ledger(name)
    ledger.setdefault('registered_at', iso(now()))
    save_ledger(name, ledger)
    print('step=%s may send backups here (SFTP, add-only%s)' % (name, ', from ' + address if address else ''))


def remove_client(name):
    if not NAME.match(name):
        sys.exit('error=%s is not a source' % name)
    open(path('keys', user_of(name)), 'w').close()
    print('step=%s is locked out; its %d backups stay' % (name, len(store_files(name))))


def main(argv=None):
    parser = argparse.ArgumentParser(prog='server-kit-vault')
    sub = parser.add_subparsers(dest='command', required=True)
    sub.add_parser('ingest')
    rot = sub.add_parser('rotate')
    rot.add_argument('--dry-run', action='store_true')
    st = sub.add_parser('status')
    st.add_argument('source', nargs='?')
    al = sub.add_parser('alert')
    al.add_argument('--dry-run', action='store_true')
    rs = sub.add_parser('restore')
    rs.add_argument('source', nargs='?')
    rs.add_argument('--due', action='store_true')
    ad = sub.add_parser('add-client')
    ad.add_argument('name')
    ad.add_argument('key')
    ad.add_argument('--from', dest='address')
    rm = sub.add_parser('remove-client')
    rm.add_argument('name')
    args = parser.parse_args(argv)

    if args.command == 'ingest':
        ingest()
    elif args.command == 'rotate':
        rotate(args.dry_run)
    elif args.command == 'status':
        print(json.dumps(status(args.source), sort_keys=True))
    elif args.command == 'alert':
        alert(args.dry_run)
    elif args.command == 'restore':
        restore(args.source, args.due)
    elif args.command == 'add-client':
        add_client(args.name, args.key, args.address)
    elif args.command == 'remove-client':
        remove_client(args.name)


if __name__ == '__main__':
    main()
