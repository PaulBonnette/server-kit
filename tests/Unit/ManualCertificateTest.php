<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Console\EditCommand;
use PaulBonnette\ServerKit\Deploy\FinalChecks;
use PaulBonnette\ServerKit\Deploy\ManualCertificate;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class ManualCertificateTest extends TestCase
{
    private function shop(array $more = [])
    {
        return $this->server($more + ['url' => 'shop.example.com', 'source' => 'git@github.com:you/shop.git', 'dns' => 'manual']);
    }

    public function test_the_scripts_are_valid_bash(): void
    {
        foreach ([ManualCertificate::start($this->shop()), ManualCertificate::waitForRecord(), ManualCertificate::finish($this->shop()), ManualCertificate::hook()] as $script) {
            $this->assertSame(0, (new Process(['bash', '-n'], null, null, $script))->run());
        }
        $this->assertStringContainsString('--manual-auth-hook '.ManualCertificate::HOOK, ManualCertificate::start($this->shop()));
        $this->assertStringContainsString('--cert-name', ManualCertificate::start($this->shop()));
    }

    public function test_the_hook_tells_which_record_and_waits_until_told_to_go_on(): void
    {
        $dir = sys_get_temp_dir().'/sk-hook-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $hook = str_replace(ManualCertificate::DIR, $dir, ManualCertificate::hook());
        file_put_contents("{$dir}/hook.sh", $hook);
        $process = new Process(['sh', "{$dir}/hook.sh"], null, ['CERTBOT_DOMAIN' => 'shop.example.com', 'CERTBOT_VALIDATION' => 'abc123']);
        $process->start();
        for ($i = 0; $i < 50 && ! file_exists("{$dir}/waiting"); $i++) {
            usleep(100000);
        }

        $this->assertFileExists("{$dir}/waiting");
        $this->assertSame("shop.example.com\nabc123\n", file_get_contents("{$dir}/records"));
        $this->assertTrue($process->isRunning(), 'it waits');
        touch("{$dir}/continue");
        $process->wait();
        $this->assertSame(0, $process->getExitCode());
        $this->assertFileDoesNotExist("{$dir}/waiting");
        (new Process(['rm', '-rf', $dir]))->run();
    }

    public function test_caddy_serves_the_certificate_files_and_waits_when_they_are_missing(): void
    {
        Dns::$resolver = fn () => ['203.0.113.9'];
        $script = Provision::caddy($this->shop(['host' => '203.0.113.9']));

        $this->assertStringContainsString('tls /etc/caddy/certs/shop.example.com.crt /etc/caddy/certs/shop.example.com.key', $script);
        $this->assertStringContainsString('waits for its certificate', $script);
        $this->assertStringContainsString('composer server certificate web', $script);
        Dns::$resolver = null;
    }

    public function test_manual_and_none_are_valid_values_and_a_token_with_them_is_not(): void
    {
        $this->assertNull(Provision::dnsProblem($this->shop()));
        $this->assertNull(Provision::dnsProblem($this->shop(['dns' => 'none'])));
        $this->assertStringContainsString("doesn't use one", (string) Provision::dnsProblem($this->shop(['dns_token' => str_repeat('a', 40)])));
        $this->assertNull(Provision::dnsChallenge($this->shop()), 'Caddy does no DNS challenge itself for manual');
    }

    public function test_a_manual_certificate_is_warned_about_a_month_before_it_ends(): void
    {
        $now = 1_800_000_000;
        $probe = ['ok' => true, 'issuer' => "Let's Encrypt", 'expires' => $now + 20 * 86400];

        $manual = FinalChecks::certificateResult($this->shop(), $probe, 443, $now);
        $this->assertSame('warn', $manual[0]);
        $this->assertSame('composer server certificate web', $manual[2]);
        $this->assertSame('ok', FinalChecks::certificateResult($this->server(['url' => 'shop.example.com', 'source' => 'git@github.com:you/shop.git']), $probe, 443, $now)[0], 'a renewing certificate is fine at 20 days');
    }

    public function test_the_config_check_gets_the_dns_token_the_service_gets(): void
    {
        $script = Provision::caddy($this->server(['url' => 'shop.example.com', 'source' => 'git@github.com:you/shop.git', 'dns' => 'cloudflare', 'dns_token' => str_repeat('a', 40)]));
        $this->assertStringContainsString('asroot cat /etc/caddy/dns.env', $script);
        $this->assertStringContainsString('runuser -u caddy -- env $dnsenv caddy validate', $script);

        // Run just that line with stand-ins: the validate sees the token only when it is handed over.
        $dir = sys_get_temp_dir().'/sk-validate-'.bin2hex(random_bytes(4));
        mkdir("{$dir}/bin", 0777, true);
        file_put_contents("{$dir}/dns.env", "CLOUDFLARE_API_TOKEN=abc123\n");
        $stub = fn (string $n, string $b) => file_put_contents("{$dir}/bin/{$n}", "#!/usr/bin/env bash\n{$b}\n") && chmod("{$dir}/bin/{$n}", 0755);
        $stub('sudo', 'shift; exec "$@"');
        $stub('runuser', 'shift; shift; shift; exec "$@"');
        $stub('caddy', '[ -n "$CLOUDFLARE_API_TOKEN" ] && echo "valid, token seen" || { echo "API token empty"; exit 1; }');
        $line = 'asroot() { sudo -n "$@"; }; dnsenv=$(asroot cat '.$dir.'/dns.env 2>/dev/null || true); out=$(asroot runuser -u caddy -- env $dnsenv caddy validate 2>&1) && echo "$out"';
        $process = Process::fromShellCommandline($line, null, ['PATH' => "{$dir}/bin:".getenv('PATH')]);
        $process->run();

        $this->assertSame("valid, token seen\n", $process->getOutput());
        (new Process(['rm', '-rf', $dir]))->run();
    }
}
