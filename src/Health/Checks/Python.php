<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * System python3 and the project's virtualenv: versions, and `pip check`
 * (every installed package has compatible dependencies).
 */
class Python extends Check
{
    /** `pip check`, reporting only packages installed in the virtualenv itself (run by the venv's python). */
    public const OWN_PACKAGES = <<<'PY'
    import re, subprocess, sys
    norm = lambda n: re.sub(r"[-_.]+", "-", n).lower()
    run = lambda *a: subprocess.run([sys.executable, "-m", "pip", *a], capture_output=True, text=True)
    local = {norm(l.split("==")[0]) for l in run("list", "--local", "--format=freeze").stdout.splitlines() if "==" in l}
    r = run("check")
    bad = [l for l in (r.stdout + r.stderr).splitlines() if l.split() and norm(l.split()[0]) in local]
    print("\n".join(bad))
    sys.exit(1 if bad else 0)
    PY;

    public function name(): string
    {
        return 'python';
    }

    public function category(): string
    {
        return 'software';
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server deploy --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        $script = <<<'SH'
        if ! command -v python3 >/dev/null; then echo "NO-PYTHON=1"; exit 0; fi
        echo "system=$(python3 -c 'import sys; print("%d.%d.%d" % sys.version_info[:3])')"
        SH;

        $filter = escapeshellarg(self::OWN_PACKAGES);
        $venv = $server->setting('python.venv');
        if ($server->path !== null && $venv) {
            $v = self::arg($server->path.'/'.trim((string) $venv, '/'));
            $script .= "\n".<<<SH
            v={$v}
            if [ ! -x "\$v/bin/python" ]; then echo "NO-VENV=\$v"; exit 0; fi
            echo "venv=\$("\$v/bin/python" -c 'import sys; print("%d.%d.%d" % sys.version_info[:3])')"
            if "\$v/bin/python" -m pip --version >/dev/null 2>&1; then
              # A virtualenv that sees the system's packages (apt's GPIO and I2C libraries) is checked only for
              # its own: the system's are apt's to keep right, and pip can't see their requirements.
              if grep -qiE '^include-system-site-packages[[:space:]]*=[[:space:]]*true' "\$v/pyvenv.cfg" 2>/dev/null; then
                check() { "\$v/bin/python" -c {$filter} 2>&1; }
              else
                check() { "\$v/bin/python" -m pip check 2>&1; }
              fi
              if out=\$(check); then echo "pip=ok"; else echo "pip=broken"; printf '%s\\n' "\$out" | head -8 | sed 's/^/problem=/'; fi
            else echo "pip=missing"; fi
            SH;
        }

        return $script;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        if (isset($p['NO-PYTHON'])) {
            return Result::fail('python3 is not installed')->withHint("Run: composer server setup --server={$server->name}");
        }
        if (isset($p['NO-VENV'])) {
            return Result::fail("no virtualenv at {$p['NO-VENV']}");
        }

        $want = (string) $server->setting('python.version', '');
        $problems = [];
        foreach (['system' => 'python3', 'venv' => 'venv python'] as $key => $label) {
            if (isset($p[$key]) && $want !== '' && version_compare($p[$key], $want, '<')) {
                $problems[] = Result::fail("{$label} {$p[$key]} is older than {$want}");
            }
        }

        $details = array_values(array_map(
            fn ($l) => substr($l, 8),
            array_filter($output->lines(), fn ($l) => str_starts_with($l, 'problem=')),
        ));
        if ($server->setting('python.pip_check', true)) {
            if (($p['pip'] ?? null) === 'broken') {
                $problems[] = Result::fail('pip check: broken dependencies in the venv', $details);
            } elseif (($p['pip'] ?? null) === 'missing') {
                $problems[] = Result::warn('pip is not installed in the venv, so dependencies were not checked');
            }
        }

        $summary = 'python3 '.($p['system'] ?? '?')
            .(isset($p['venv']) ? ", venv {$p['venv']}" : '')
            .(($p['pip'] ?? null) === 'ok' ? ', dependencies ok' : '');

        $result = Result::worst($problems, $summary);

        return new Result($result->status, $result->message, $details ?: $result->details);
    }
}
