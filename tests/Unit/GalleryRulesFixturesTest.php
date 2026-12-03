<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Unit;

use InvoiceNinja\GalleryRules\ContentHash;
use InvoiceNinja\GalleryRules\Finding;
use InvoiceNinja\GalleryRules\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The gallery's shared fixture corpus (packages/gallery-rules/fixtures): every file's exact
 * error and flag codes. invoiceninja.org runs the same files, so the rules can't drift.
 */
class GalleryRulesFixturesTest extends TestCase
{
    public static function fixtures(): array
    {
        $fixtures = [];

        foreach ((array) glob(dirname(__DIR__, 2) . '/packages/gallery-rules/fixtures/*.json') as $file) {
            $fixtures[basename((string) $file, '.json')] = [(string) $file];
        }

        return $fixtures;
    }

    #[DataProvider('fixtures')]
    public function testFixture(string $file): void
    {
        $fixture = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $result = Validator::validate($fixture['kind'], $fixture['content']);

        $this->assertSame($fixture['errors'], $result->codes(Finding::ERROR), basename($file) . ' errors');
        $this->assertSame($fixture['flags'], $result->codes(Finding::FLAG), basename($file) . ' flags');
    }

    public function testCraftedTwigCanNotMakeTheRulesSlow(): void
    {
        // An unclosed "{% " repeated took a lazy regex about a minute; the scan is linear.
        $body = str_repeat('{% ', 60_000) . '}}';
        $start = microtime(true);

        Validator::validate('email_style', ['email_style_custom' => '<html><body>$body' . $body . '</body></html>']);
        Validator::validate('template', ['design' => ['includes' => '', 'header' => '', 'body' => $body, 'footer' => ''], 'entities' => 'client']);

        $this->assertLessThan(2.0, microtime(true) - $start);
    }

    public function testTheContentHashIsCanonical(): void
    {
        // Key order doesn't matter, list order does, and slashes and unicode aren't escaped.
        $this->assertSame(
            ContentHash::of(['b' => ['y' => 1, 'x' => 'é/'], 'a' => [2, 1]]),
            ContentHash::of(['a' => [2, 1], 'b' => ['x' => 'é/', 'y' => 1]])
        );
        $this->assertSame('sha256:' . hash('sha256', '{"a":[2,1],"b":{"x":"é/","y":1}}'), ContentHash::of(['b' => ['y' => 1, 'x' => 'é/'], 'a' => [2, 1]]));
    }
}
