<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks\Software as SoftwareCheck;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Setup\Software;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class SoftwareTest extends TestCase
{
    private function everything(): array
    {
        return array_keys(require __DIR__.'/../../config/server-kit.php')['software'] ?? [];
    }

    private function recipes(): array
    {
        return (require __DIR__.'/../../config/server-kit.php')['software'];
    }

    public function test_every_example_recipe_is_valid(): void
    {
        $this->assertGreaterThanOrEqual(30, count($this->recipes()));
        foreach ($this->recipes() as $name => $recipe) {
            $this->assertNull(Software::recipeProblem($name, $recipe), $name);
        }
    }

    public function test_every_example_recipe_makes_a_script_bash_accepts(): void
    {
        foreach (array_keys($this->recipes()) as $name) {
            $server = $this->server(['software' => $name]);
            $script = Software::install($server);
            $this->assertStringContainsString("step={$name} installed", $script, $name);
            $process = new Process(['bash', '-n'], input: $script);
            $process->run();
            $this->assertSame(0, $process->getExitCode(), "{$name}: ".$process->getErrorOutput());
        }
    }

    public function test_the_selection_is_read_from_env_and_checked(): void
    {
        $server = $this->server(['software' => ' IBM-i-odbc, ffmpeg,ffmpeg ']);
        $this->assertSame(['ibm-i-odbc', 'ffmpeg'], $server->setting('software_use'));
        $this->assertNull(Software::problem($server));
        $this->assertContains('pdo_odbc', $server->setting('standards.php.extensions'));

        $bad = $this->server(['software' => 'nonsense']);
        $this->assertStringContainsString("'nonsense' in SERVER_KIT_n_SOFTWARE isn't a software recipe", (string) Software::problem($bad));
    }

    public function test_a_pinned_file_is_checked_before_it_is_installed(): void
    {
        $script = Software::install($this->server(['software' => 'ibm-i-odbc']));
        $this->assertStringContainsString('sha256sum', $script);
        $this->assertStringContainsString('e60e968d2cee96b2851964456f5b31ab990b1aa47d8f2399607809f7d4514f58', $script);
        $this->assertStringContainsString('Nothing was installed', $script);
        $this->assertStringContainsString('odbcinst -i -d', $script);
        $this->assertStringNotContainsString('| sh', $script);
        $this->assertStringNotContainsString('| bash', $script);
    }

    public function test_a_repository_key_belongs_to_that_repository_only(): void
    {
        $script = Software::install($this->server(['software' => 'docker']));
        $this->assertStringContainsString('signed-by=/usr/share/keyrings/server-kit-docker.gpg', $script);
        $this->assertStringNotContainsString('apt-key', $script);
        $this->assertStringNotContainsString('trusted-key', $script);
        $this->assertSame('deb [arch=amd64 signed-by=/k.gpg] https://x.test/y noble main', Software::aptLine('deb [arch=amd64] https://x.test/y noble main', '/k.gpg'));
        $this->assertSame('deb [signed-by=/k.gpg] https://x.test/y noble main', Software::aptLine('deb [signed-by=/evil] https://x.test/y noble main', '/k.gpg'));
    }

    public function test_unsafe_recipes_are_refused(): void
    {
        $sha = str_repeat('a', 64);
        $repo = ['key' => 'https://k.test/key', 'line' => 'deb https://r.test/apt noble main'];
        $cases = [
            'unsigned repository' => [['apt_repo' => ['key' => $repo['key'], 'line' => 'deb [trusted=yes] https://r.test/apt noble main'], 'packages' => ['x']], 'unsigned'],
            'plain http key' => [['apt_repo' => ['key' => 'http://k.test/key', 'line' => $repo['line']], 'packages' => ['x']], 'https'],
            'two sources' => [['apt_repo' => $repo, 'deb' => ['url' => 'https://d.test/a.deb', 'sha256' => $sha]], 'more than one source'],
            'no checksum' => [['deb' => ['url' => 'https://d.test/a.deb']], 'sha256'],
            'short checksum' => [['deb' => ['url' => 'https://d.test/a.deb', 'sha256' => 'abc']], 'sha256'],
            'shell in a package' => [['packages' => ['vim; rm -rf /']], "isn't an apt package"],
            'shell in a path' => [['packages' => ['vim'], 'checks' => ['files' => ['/etc/x; id']]], 'absolute path'],
            'shell in the address' => [['deb' => ['url' => 'https://d.test/a.deb;id', 'sha256' => $sha]], 'https address'],
            'shell in env' => [['packages' => ['vim'], 'env' => ['X' => '$(id)']], "'env'"],
            'nothing' => [[], 'installs nothing'],
        ];
        foreach ($cases as $label => [$recipe, $text]) {
            $problem = Software::recipeProblem('mine', $recipe);
            $this->assertNotNull($problem, $label);
            $this->assertStringContainsString($text, $problem, $label);
        }
    }

    public function test_a_bad_recipe_stops_setup_with_the_reason(): void
    {
        $server = $this->server(['software' => 'mine'], ['software.mine' => ['deb' => ['url' => 'https://d.test/a.deb']]]);
        $this->assertStringContainsString("can't be used", (string) Software::problem($server));
        $this->assertStringContainsString('error=', Software::install($server));
    }

    public function test_the_health_check_reads_each_recipe(): void
    {
        $server = $this->server(['software' => 'ibm-i-odbc,ffmpeg', 'ibmi_host' => '192.168.1.50']);
        $check = new SoftwareCheck;
        $this->assertTrue($check->applies($server));
        $this->assertFalse($check->applies($this->server()));
        $command = (string) $check->command($server);
        $this->assertStringContainsString('192.168.1.50/8471', $command);
        $this->assertStringContainsString('dpkg-query', $command);

        $good = new Output(implode("\n", [
            'r0.pkg0=2.7.9', 'r0.pkg1=1.1.0.29-1.0', 'r0.pin=e60e968d2cee96b2851964456f5b31ab990b1aa47d8f2399607809f7d4514f58',
            'r0.file0=yes', 'r0.run0=yes', 'r0.tcp0=yes', 'r1.pkg0=7:6.1.1', 'r1.run0=yes',
        ]));
        $this->assertSame(Status::Ok, $check->evaluate($server, $good)->status);

        $bad = new Output(implode("\n", [
            'r0.pkg0=2.7.9', 'r0.pkg1=missing', 'r0.pin=', 'r0.file0=no', 'r0.run0=no', 'r0.tcp0=no', 'r1.pkg0=7:6.1.1', 'r1.run0=yes',
        ]));
        $result = $check->evaluate($server, $bad);
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('ibm-iaccess is not installed', $result->message);
        $this->assertStringContainsString("can't reach 192.168.1.50:8471", $result->message);
        $this->assertStringContainsString('composer server setup --server=web', (string) $result->hint);
    }

    public function test_a_newer_version_in_the_vendors_repository_is_a_warning(): void
    {
        $server = $this->server(['software' => 'tailscale']);
        $check = new SoftwareCheck;
        $result = $check->evaluate($server, new Output("r0.pkg0=1.80.0\nr0.new0=1.82.0\nr0.svc0=active\nr0.run0=yes"));
        $this->assertSame(Status::Warn, $result->status);
        $this->assertStringContainsString('1.82.0', $result->message);
    }

    public function test_a_service_that_is_down_is_a_failure_with_the_command_for_its_log(): void
    {
        $server = $this->server(['software' => 'docker']);
        $result = (new SoftwareCheck)->evaluate($server, new Output(implode("\n", [
            'r0.pkg0=1', 'r0.pkg1=1', 'r0.pkg2=1', 'r0.pkg3=1', 'r0.pkg4=1', 'r0.new0=1', 'r0.svc0=failed', 'r0.run0=yes',
        ])));
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('journalctl -u docker', (string) $result->hint);
    }
}
