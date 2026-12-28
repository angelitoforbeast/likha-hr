<?php

namespace Tests\Feature\AmPm;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Feature\Overnight\OvernightTestCase;

/**
 * Helpers of spec 021: the time box and the save scripts of the pages are run in node, and
 * what they would send is posted to the real addresses.
 */
abstract class AmPmTestCase extends OvernightTestCase
{
    /** Runs a script after the fake page and the time box; $out is what it leaves in `out`. */
    protected function node(string $script, mixed $input = null): mixed
    {
        $node = (new ExecutableFinder())->find('node');
        if (!$node) {
            $this->markTestSkipped('node is not installed: the page scripts cannot be run');
        }

        $code = file_get_contents(__DIR__ . '/fake-dom.js') . "\n" . $this->timeBoxScript()
            . "\nconst input = JSON.parse(require('fs').readFileSync(0, 'utf8'));\nlet out = null;\n"
            . "(async () => {\n" . $script . "\nprocess.stdout.write(JSON.stringify(out));\n})().catch(e => { console.error(e); process.exit(1); });";
        $base = tempnam(sys_get_temp_dir(), 'ampm');
        $file = $base . '.js';
        file_put_contents($file, $code);
        try {
            $process = new Process([$node, $file]);
            $process->setInput(json_encode($input));
            $process->run();
        } finally {
            @unlink($file);
            @unlink($base);
        }
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return json_decode($process->getOutput(), true);
    }

    protected function timeBoxScript(): string
    {
        $view = resource_path('views/partials/time-box.blade.php');
        $this->assertFileExists($view, 'the time box');
        $this->assertSame(1, preg_match('#<script>(.*)</script>#s', file_get_contents($view), $m));

        return $m[1];
    }

    /** What a box that held $raw sends after a person typed $typed. */
    protected function typed(string $typed, string $raw = ''): string
    {
        return $this->node(<<<'JS'
            const el = page.box('x');
            TimeBox.set(el, input.raw);
            page.type(el, input.typed);
            if (!TimeBox.ready([el])) throw new Error('not ready: ' + input.typed);
            out = TimeBox.get(el);
            JS, compact('typed', 'raw'));
    }

    /** The source of a named function of a page's own script, from the page as rendered. */
    protected function pageFunction(string $html, string $name): string
    {
        $this->assertSame(1, preg_match('/^    function ' . $name . '\(.*?^    \}$/ms', str_replace("\r\n", "\n", $html), $m), "function {$name} is on the page");

        return $m[0] . "\n";
    }

    /** The text of a page a person can see: no tags, no scripts, but options, titles, hints and hover text. */
    protected function seenText(string $html): string
    {
        $html = preg_replace('#<(script|style)\b.*?</\1>#s', ' ', $html);
        preg_match_all('/\b(?:title|placeholder|data-bs-content|aria-label)="([^"]*)"/', $html, $shown);
        $text = strip_tags(preg_replace('/<[^>]*>/', ' $0 ', $html)) . ' ' . implode(' ', $shown[1]);

        return preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES));
    }

    /** Fails on "19:00", "08:03" and "08:03 AM" in the text a person sees. */
    protected function assertNoTwentyFourHourTimes(string $html, string $page): void
    {
        $text = $this->seenText($html);
        preg_match_all('/.{0,30}(?<![\d:])(?:0\d:[0-5]\d(?::[0-5]\d)?|\d{1,2}:[0-5]\d(?::[0-5]\d)?(?!\s?[AP]M|\d|:)).{0,20}/u', $text, $found);
        $this->assertSame([], $found[0], "{$page} shows a 24-hour time");
    }
}
