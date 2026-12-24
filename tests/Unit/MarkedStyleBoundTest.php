<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Console\OutputStyle;
use PaulBonnette\ServerKit\Console\MarkedOutputStyle;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class MarkedStyleBoundTest extends TestCase
{
    public function test_laravel_builds_the_marked_style_for_every_command(): void
    {
        $style = $this->app->make(OutputStyle::class, ['input' => new ArrayInput([]), 'output' => new BufferedOutput]);

        $this->assertInstanceOf(MarkedOutputStyle::class, $style);
    }
}
