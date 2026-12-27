<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Deploy\GitRemote;
use PaulBonnette\ServerKit\Health\Checks\Services;
use PaulBonnette\ServerKit\LocalTime;
use PaulBonnette\ServerKit\Project;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Ssh\SshError;
use Symfony\Component\Process\Process;

/**
 * What a server is and what's on it, problems or not: its site and folder, the
 * repository and the commit it's at (and how far behind the branch on origin),
 * when that was deployed, its services and its firewall. Only reads.
 */
class InfoCommand extends Command
{
    use Targets;

    protected $signature = 'server:info
        {servers?* : Shortcut for --server (names or tags)}
        {--server=* : Server name(s), comma separated}
        {--tag=* : Only servers with this tag}';

    protected $description = 'Show what a server is and what is on it: site, code and commit, services, firewall';

    public function handle(ServerRepository $repository, Ssh $ssh): int
    {
        Warning::show($this);

        $servers = $repository->select($this->targets('servers'), $this->listOption('tag'));
        if ($servers === []) {
            $this->components->warn('No servers matched. Add SERVER_KIT_1_ALIAS, SERVER_KIT_1_HOST and SERVER_KIT_1_USER to .env.');

            return self::FAILURE;
        }

        $ok = true;
        foreach ($servers as $server) {
            Project::use($server);
            $ok = $this->show($server, $ssh, $this->repository()) && $ok;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function show(Server $server, Ssh $ssh, ?GitRemote $repo): bool
    {
        $process = $ssh->script($server, self::script($server), (int) $server->setting('ssh.timeout', 90));
        $process->run();
        $info = self::read($process->getOutput());

        $this->newLine();
        $this->line("<options=bold>{$server->name}</>  {$server->destination()} · {$server->type}".(isset($info['os']) ? " · {$info['os'][0]}" : '')
            .(isset($info['model']) ? " · {$info['model'][0]}" : '').(isset($info['arch']) ? " ({$info['arch'][0]})" : ''));
        if (! $process->isSuccessful() && ! isset($info['os'])) {
            $this->row('connect', '<fg=red>'.SshError::explain($server, $process->getErrorOutput()).'</>');
            $this->rows($this->local($server, $repo, null));

            return false;
        }

        $this->rows($this->local($server, $repo, $info));

        $services = [];
        foreach ($info['service'] ?? [] as $line) {
            [$name, $state] = array_pad(explode('=', $line, 2), 2, '');
            $services[] = $state === 'active' ? $name : "{$name} <fg=yellow>({$state})</>";
        }
        $this->row('services', $services === [] ? '<fg=gray>none listed in its type</>' : implode(', ', $services));
        $this->row('firewall', $this->firewall($server));

        return true;
    }

    /** @return list<array{0: string, 1: string}> */
    private function local(Server $server, ?GitRemote $repo, ?array $info): array
    {
        $rows = [];
        if ($server->app === 'laravel') {
            $rows[] = ['site', ($server->url ?? '<fg=yellow>no domain</> <fg=gray>(composer server edit '.$server->name.' --url=example.com)</>')
                .'  →  '.($server->path ?? '<fg=yellow>no app folder</>')];
        } elseif ($server->path !== null) {
            $rows[] = ['folder', $server->path];
        }

        $rows[] = ['code', $repo === null
            ? "<fg=yellow>this project has no git remote 'origin'</>"
            : "{$repo->host}/{$repo->path} <fg=gray>(this project's git remote 'origin')</>"];

        $origin = $repo === null ? null : $this->originCommit($server->branch);
        $here = $info === null ? null : ($info['commit'][0] ?? null);
        $branch = "{$server->branch}: ";
        $branch .= match (true) {
            $info === null => 'server not reached',
            $server->path === null || ! isset($info['folder']) => 'not deployed yet',
            $here === null => '<fg=yellow>'.$server->path.' is not a git clone</>',
            default => 'server at '.substr($here, 0, 7),
        };
        if ($origin !== null) {
            $branch .= ', origin at '.substr($origin, 0, 7);
            if ($here !== null) {
                $branch .= $here === $origin ? ' <fg=green>(up to date)</>' : ' <fg=yellow>('.$this->behind($here, $origin).')</>';
            }
        }
        $rows[] = ['branch', $branch];

        if ($here !== null) {
            $deployed = [];
            if (($info['deployed'][0] ?? '') !== '') {
                $deployed[] = self::date($info['deployed'][0]);
            }
            if (($info['subject'][0] ?? '') !== '') {
                $deployed[] = mb_strimwidth($info['subject'][0], 0, 60, '…');
            }
            if (($info['assets'][0] ?? '') !== '') {
                $deployed[] = 'front end built '.self::date($info['assets'][0]);
            }
            $rows[] = ['deployed', implode(' · ', $deployed)];
        }

        return $rows;
    }

    private function firewall(Server $server): string
    {
        $sources = (array) $server->setting('firewall.sources', []);
        $rules = [];
        foreach ((array) $server->setting('firewall.rules', []) as $rule) {
            $from = [];
            foreach ((array) $rule['from'] as $source) {
                $from[] = $source === 'any' ? 'any' : (isset($sources[$source]) ? implode(', ', (array) $sources[$source]) ?: $source : $source);
            }
            $proto = (string) ($rule['proto'] ?? '');
            $rules[] = $rule['port'].(in_array($proto, ['', 'any'], true) ? ' tcp+udp' : "/{$proto}").' from '.implode(', ', $from);
        }

        return $rules === [] ? '<fg=gray>no ports opened by its services</>' : implode(' · ', $rules).' <fg=gray>(from its services)</>';
    }

    private function repository(): ?GitRemote
    {
        $git = new Process(['git', 'config', '--get', 'remote.origin.url'], Project::path());
        $git->run();

        return $git->isSuccessful() ? GitRemote::parse($git->getOutput()) : null;
    }

    private function originCommit(string $branch): ?string
    {
        $git = new Process(['git', 'ls-remote', '--heads', 'origin', "refs/heads/{$branch}"], Project::path(), ['GIT_TERMINAL_PROMPT' => '0'], null, 30);
        $git->run();

        return preg_match('/^([0-9a-f]{40})\s/', $git->getOutput(), $m) ? $m[1] : null;
    }

    /** "3 commits behind", or just "differs" when this computer doesn't have both commits. */
    private function behind(string $here, string $origin): string
    {
        $git = new Process(['git', 'rev-list', '--count', "{$here}..{$origin}"], Project::path());
        $git->run();
        $count = trim($git->getOutput());

        return $git->isSuccessful() && ctype_digit($count) && $count !== '0'
            ? ($count === '1' ? '1 commit behind' : "{$count} commits behind").': deploy to update'
            : 'not the same commit: deploy to update';
    }

    private function row(string $label, string $value): void
    {
        $this->line('  '.str_pad($label, 10).'  '.$value);
    }

    private function rows(array $rows): void
    {
        foreach ($rows as [$label, $value]) {
            $this->row($label, $value);
        }
    }

    private static function date(string $iso): string
    {
        $time = strtotime($iso);

        return $time === false ? $iso : LocalTime::date('Y-m-d H:i', $time);
    }

    /** @return array<string, list<string>> each key's values, in order */
    private static function read(string $out): array
    {
        $info = [];
        foreach (preg_split('/\R/', $out) as $line) {
            if (preg_match('/^(\w+)=(.*)$/', $line, $m)) {
                $info[$m[1]][] = $m[2];
            }
        }

        return $info;
    }

    /** Read-only: the OS, the app folder's commit and when it got there, the front end's build time, its services' states. */
    public static function script(Server $server): string
    {
        $path = escapeshellarg((string) $server->path);
        $folder = escapeshellarg(trim((string) ($server->setting('app.assets.folder') ?? 'public/build'), '/'));
        $services = implode(' ', array_map('escapeshellarg', Services::units($server)));

        return <<<SH
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@" 2>/dev/null; fi; }
        . /etc/os-release 2>/dev/null && echo "os=\$PRETTY_NAME"
        m=\$(tr -d '\\0' 2>/dev/null </proc/device-tree/model); [ -n "\$m" ] && echo "model=\$m"
        echo "arch=\$(dpkg --print-architecture 2>/dev/null || uname -m)"
        d={$path}
        if [ -n "\$d" ] && [ -d "\$d" ]; then
          echo "folder=yes"
          [ -d "\$d/current" ] && d="\$d/current"
          g() { asroot git -c safe.directory='*' -C "\$d" "\$@" 2>/dev/null || git -c safe.directory='*' -C "\$d" "\$@" 2>/dev/null; }
          if c=\$(g rev-parse HEAD) && [ -n "\$c" ]; then
            echo "commit=\$c"
            echo "subject=\$(g log -1 --format=%s)"
            echo "deployed=\$(g log -g -1 --date=iso-strict --format=%gd | sed 's/^.*@{//; s/}\$//')"
          fi
          m="\$d/"{$folder}"/manifest.json"; [ -f "\$m" ] || m="\$d/"{$folder}"/.vite/manifest.json"
          [ -f "\$m" ] && echo "assets=\$(date -d @\$(stat -c %Y "\$m") -Iseconds)"
        fi
        for s in {$services}; do
          case "\$s" in
            *'*'*) found=\$(systemctl list-units --type=service --all --no-legend --plain "\$s" "\$s.service" 2>/dev/null | awk '{print \$1}' | sed 's/\\.service\$//' | sort -u)
                   [ -n "\$found" ] || echo "service=\$s=not installed"
                   for f in \$found; do echo "service=\$f=\$(systemctl is-active "\$f" 2>/dev/null)"; done ;;
            ssh|sshd) echo "service=\$s=\$(systemctl is-active ssh 2>/dev/null | grep -x active || systemctl is-active sshd 2>/dev/null)" ;;
            *) state=\$(systemctl is-active "\$s" 2>/dev/null); [ "\$state" = inactive ] && ! systemctl cat "\$s" >/dev/null 2>&1 && state="not installed"; echo "service=\$s=\$state" ;;
          esac
        done
        exit 0
        SH;
    }
}
