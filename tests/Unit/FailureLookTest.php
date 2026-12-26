<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Tests\TestCase;

class FailureLookTest extends TestCase
{
    public function test_a_failure_is_a_red_cross_and_never_an_error_badge(): void
    {
        $output = new \Symfony\Component\Console\Output\BufferedOutput(32, false);
        $style = new \Illuminate\Console\OutputStyle(new \Symfony\Component\Console\Input\ArrayInput([]), $output);
        $components = $this->app->make(\Illuminate\Console\View\Components\Factory::class, ['output' => $style]);
        $components->error("It broke.\nRun: composer server setup");

        $shown = $output->fetch();
        $this->assertStringContainsString("✗ It broke.\n    Run: composer server setup", $shown);
        $this->assertStringNotContainsString('ERROR', $shown);
        $this->assertInstanceOf(\PaulBonnette\ServerKit\Console\Components::class, $components);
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
}
