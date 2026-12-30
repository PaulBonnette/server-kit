<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\Console\Components;
use PaulBonnette\ServerKit\Console\MarkedOutputStyle;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

class FailureLookTest extends TestCase
{
    public function test_a_failure_is_a_red_cross_and_never_an_error_badge(): void
    {
        $output = new BufferedOutput(32, false);
        $style = new OutputStyle(new ArrayInput([]), $output);
        $components = $this->app->make(Factory::class, ['output' => $style]);
        $components->error("It broke.\nRun: composer server setup");

        $shown = $output->fetch();
        $this->assertStringContainsString("✗ It broke.\n    Run: composer server setup", $shown);
        $this->assertStringNotContainsString('ERROR', $shown);
        $this->assertInstanceOf(Components::class, $components);
    }

    public function test_no_command_prints_the_word_error_as_a_badge(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../../src')) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $code = (string) file_get_contents($file->getPathname());
                $this->assertDoesNotMatchRegularExpression('/\bLine\(.*\)\)->render\(\s*\'error\'/', $code, $file->getFilename());
                $this->assertDoesNotMatchRegularExpression('/->(line|writeln)\([^;]*[">]ERROR[<"\s]/', $code, $file->getFilename());
            }
        }
    }

    /** @param  array<string, string>  $input */
    private function shown(array $input): string
    {
        $output = new BufferedOutput;
        $definition = new InputDefinition([new InputArgument('command'), new InputOption('server', null, InputOption::VALUE_REQUIRED)]);
        $components = $this->app->make(Factory::class, ['output' => new MarkedOutputStyle(new ArrayInput($input, $definition), $output)]);
        $components->info("Done.\nAll of it");
        $components->warn('Look at it');

        return $output->fetch();
    }

    public function test_server_kits_commands_have_marks_and_the_projects_own_keep_their_labels(): void
    {
        $marks = "  ✓ Done.\n    All of it\n  ! Look at it\n";
        $this->assertSame($marks, $this->shown(['command' => 'server:env']));
        $this->assertSame($marks, $this->shown(['--server' => 'web', 'command' => 'server:cache']), 'called by another command');

        $own = $this->shown(['command' => 'migrate']);
        $this->assertStringContainsString('INFO  Done.', $own);
        $this->assertStringContainsString('WARN  Look at it', $own);
    }

    public function test_a_real_command_shows_the_mark(): void
    {
        config(['server-kit.servers' => []]);
        Artisan::call('server:list', ['--no-interaction' => true]);
        $shown = Artisan::output();
        $this->assertStringContainsString('  ! No servers configured.', $shown);
        $this->assertStringNotContainsString('WARN', $shown);
    }

    public function test_another_packages_style_keeps_the_marks(): void
    {
        $typed = $_SERVER['argv'] ?? [];
        try {
            foreach (['server:access' => '  ✓ Done.', 'migrate' => 'INFO  Done.'] as $command => $look) {
                $_SERVER['argv'] = ['artisan', $command];
                $output = new BufferedOutput;
                $this->app->make(Factory::class, ['output' => new OutputStyle(new ArrayInput([]), $output)])->info('Done.');
                $this->assertStringContainsString($look, $output->fetch());
            }
        } finally {
            $_SERVER['argv'] = $typed;
        }
    }
}
