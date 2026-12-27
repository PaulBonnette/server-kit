<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\HintLine;
use PHPUnit\Framework\TestCase;

class HintLineTest extends TestCase
{
    public function test_the_words_before_a_command_become_its_comment(): void
    {
        $this->assertSame(['Fix', 'composer server run web -- sudo systemctl restart caddy', 'restart it'], HintLine::parse('Restart it: composer server run web -- sudo systemctl restart caddy'));
        $this->assertSame(['Fix', 'ssh-keygen -t ed25519', 'make a key; skip this if you have one'], HintLine::parse('Make a key: ssh-keygen -t ed25519  (skip this if you have one)'));
        $this->assertSame(['Fix', "composer server run shop -- 'sudo apt-get update'", 'install them now'], HintLine::parse("Install them now: composer server run shop -- 'sudo apt-get update'"));
        $this->assertSame(['Fix', 'composer server deploy --server=web', ''], HintLine::parse('Run: composer server deploy --server=web'));
    }

    public function test_a_comment_the_hint_already_has_is_kept_and_joined(): void
    {
        $this->assertSame(['Fix', 'composer server deploy --server=web', 'makes it the first time'], HintLine::parse('Run: composer server deploy --server=web  (makes it the first time)'));
        $this->assertSame(['Fix', 'composer server env --server=web', 'edit it; it rebuilds the cache'], HintLine::parse('Edit it: composer server env --server=web  (it rebuilds the cache)'));
    }

    public function test_a_comment_never_holds_parentheses(): void
    {
        $this->assertSame(['Fix', 'composer server run web -- sudo reboot', 'reboot: the site is down for a minute or two'],
            HintLine::parse('Reboot (the site is down for a minute or two): composer server run web -- sudo reboot'));
        $this->assertSame('shows why; changes nothing', HintLine::parse('Why: composer server run web -- sudo journalctl -u caddy -n 30')[2]);
        $this->assertSame(['Fix', 'cd /x && composer server hooks install', ''], HintLine::parse('Run: cd /x && composer server hooks install'));
        $this->assertSame(['Fix', "cd /x && git rm --cached '.env.swp'", 'remove it from git'], HintLine::parse("Remove it from git: cd /x && git rm --cached '.env.swp'"));
        $this->assertSame(['Fix', 'composer server setup web', 'PHP-FPM ran out of workers; sizes them'], HintLine::parse('PHP-FPM ran out of workers. Run: composer server setup web  (sizes them)'));
    }

    /** "composer server backups --server=web sets up nightly backups" reads as one long command. */
    public function test_no_message_has_words_right_after_a_command(): void
    {
        $wrong = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getFilename() === 'SkillCommand.php') {
                continue;   // Markdown: commands are in backticks
            }
            foreach (file($file->getPathname()) as $n => $line) {
                if (preg_match('~^\s*(\*|//|/\*|#)~', $line)) {
                    continue;
                }
                // The command, its server and options (a value may be {$x}); then a space and a plain word, or ", then".
                $part = '(?:\s+(?:--[a-z][\w-]*(?:=(?:\{[^}]*\}|[^\s"\'(),;{\\\\])+)?|\{[^}]*\}|NAME))*';
                if (preg_match_all('~composer server (?:hooks install|[a-z]+)'.$part.'(?:\s+(?!install\b)[a-z]+\s+[a-z]+|[,;.] ?(?:then|and|or)\b)[^"]{0,30}~', $line, $m)) {
                    $wrong[] = $file->getFilename().':'.($n + 1).': '.$m[0][0];
                }
            }
        }
        $this->assertSame([], $wrong, 'put what follows the command in parentheses: composer server x  (what it does)');
    }

    public function test_a_command_that_only_looks_is_labelled_why_and_advice_without_a_command_stays_as_it_is(): void
    {
        $this->assertSame('Why', HintLine::parse('Why: composer server run web -- sudo journalctl -u caddy -n 30')[0]);
        $this->assertSame(['Excuse', 'composer server excuse --server=web --check=dns', 'it is meant to be so'], HintLine::parse('It is meant to be so: composer server excuse --server=web --check=dns'));
        $this->assertSame(['Fix', 'Add the key to GitHub first', ''], HintLine::parse('Add the key to GitHub first'));
    }
}
