<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\FileSearch;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Can someone become root through a program? One with extra rights (setuid, setgid) runs as root, or another user, for
 * everyone, as sudo does. One that no package brought is how someone who broke in comes back.
 */
class RootPrograms extends Check
{
    /** What Ubuntu's and Debian's packages give extra rights. Another program of theirs, such as bash, got them from someone. */
    private const KNOWN = [
        'at', 'authopen', 'bsd-write', 'bwrap', 'chage', 'chfn', 'chrome-sandbox', 'chsh', 'crontab', 'dbus-daemon-launch-helper', 'dotlockfile', 'dotlock.mailutils',
        'exim4', 'expiry', 'fping', 'fping6', 'fusermount', 'fusermount3', 'gpasswd', 'lockfile', 'lxc-user-nic', 'maidag', 'mail-lock', 'mail-touchlock', 'mail-unlock',
        'mlocate', 'mount', 'mount.cifs', 'mount.ecryptfs_private', 'mount.nfs', 'mtr-packet', 'newgidmap', 'newgrp', 'newuidmap', 'ntfs-3g', 'pam_extrausers_chkpwd',
        'passwd', 'ping', 'ping6', 'pkexec', 'plocate', 'polkit-agent-helper-1', 'postdrop', 'postlog', 'postqueue', 'pppd', 'procmail', 'screen', 'snap-confine',
        'ssh-agent', 'ssh-keysign', 'su', 'sudo', 'sudo.ws', 'traceroute6.iputils', 'umount', 'unix_chkpwd', 'utempter', 'vmware-user-suid-wrapper', 'wall', 'write',
        'write.ul', 'Xorg.wrap',
    ];

    public function name(): string
    {
        return 'root-programs';
    }

    public function category(): string
    {
        return 'security';
    }

    public function advice(Server $server): ?string
    {
        return FileSearch::advice($server);
    }

    public function slow(): bool
    {
        return true;
    }

    public function command(Server $server): ?string
    {
        return FileSearch::command();
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $lines = FileSearch::read($output);
        if ($lines instanceof Result) {
            return $lines;
        }

        $sums = $packages = [];
        foreach ($lines['is'] ?? [] as $line) {
            if (preg_match('/^\\\\?([0-9a-f]{32}) [ *](.+)$/', $line, $m) === 1) {
                $sums[$m[2]] = $m[1];
            }
        }
        foreach ($lines['package'] ?? [] as $line) {
            [$sum, $package, $path] = explode(' ', $line, 3) + [1 => '', ''];
            $packages[$path][$package] = $sum;
        }
        $mine = array_map(strval(...), (array) $server->setting('security.root_programs', []));
        $run = "composer server run --server={$server->name} -- ";

        $results = $own = [];
        foreach ($lines['extra'] as $line) {
            [$mode, $user, $group, $path] = explode(' ', $line, 4) + [1 => '', '', ''];
            if (in_array($path, $mine, true)) {
                $own[] = $path;

                continue;
            }
            $as = ((int) octdec($mode) & 04000) !== 0 ? "runs as {$user} for everyone" : "runs with the rights of the group {$group} for everyone";
            $from = $packages[$path] ?? [];
            $file = FileSearch::path($path);
            if ($from !== [] && ! in_array('-', $from, true) && ! in_array($sums[$path] ?? '', $from, true)) {
                $package = (string) array_key_first($from);
                $results[] = Result::fail("{$path} {$as} and is not what the package {$package} installed")
                    ->withHint("See when it changed: {$run}sudo ls -lc {$file}\nRun: {$run}sudo apt-get install --reinstall -y {$package}  (not your change? Someone may have broken in)");
            } elseif ($from === [] || ! in_array(basename($path), self::KNOWN, true)) {
                $results[] = Result::fail("{$path} {$as}".($from === [] ? ' and is from no package' : ', which its package is not known to ask for'))
                    ->withHint("See when it came: {$run}sudo ls -lc {$file}\nRun: {$run}sudo chmod ug-s {$file}  (yours? Add it to security.root_programs instead)");
            }
        }

        $results = [...$results, ...FileSearch::unfinished($server, $lines)];
        $count = count($lines['extra']) - count($own);

        return Result::worst($results, $own === [] ? "{$count}, all from packages" : "{$count} from packages, ".count($own).' of your own');
    }
}
