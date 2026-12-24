<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\HintLine;
use PHPUnit\Framework\TestCase;

class HintLineTest extends TestCase
{
    public function test_the_words_before_a_command_become_its_comment(): void
    {
        $this->assertSame(['Fix', 'composer server fix --server=web --check=caddy', 'restart it'], HintLine::parse('Restart it: composer server fix --server=web --check=caddy'));
        $this->assertSame(['Fix', "composer server run shop -- 'sudo apt-get update'", 'install them now'], HintLine::parse("Install them now: composer server run shop -- 'sudo apt-get update'"));
        $this->assertSame(['Fix', 'composer server deploy --server=web', ''], HintLine::parse('Run: composer server deploy --server=web'));
    }

    public function test_a_comment_the_hint_already_has_is_kept_and_joined(): void
    {
        $this->assertSame(['Fix', 'composer server deploy --server=web', 'makes it the first time'], HintLine::parse('Run: composer server deploy --server=web  (makes it the first time)'));
        $this->assertSame(['Fix', 'composer server env --server=web', 'edit it; it rebuilds the cache'], HintLine::parse('Edit it: composer server env --server=web  (it rebuilds the cache)'));
    }

    public function test_a_command_that_only_looks_is_labelled_why_and_advice_without_a_command_stays_as_it_is(): void
    {
        $this->assertSame('Why', HintLine::parse('Why: composer server run web -- sudo journalctl -u caddy -n 30')[0]);
        $this->assertSame(['Fix', 'Add the key to GitHub first', ''], HintLine::parse('Add the key to GitHub first'));
    }
}
