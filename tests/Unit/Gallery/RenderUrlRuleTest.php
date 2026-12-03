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

namespace Tests\Unit\Gallery;

use App\Services\Gallery\RenderUrlRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The render-time URL rule for gallery designs: only data: images, this instance's hosts and
 * this render's font URLs may load; everything else is removed after Twig has run.
 */
class RenderUrlRuleTest extends TestCase
{
    private const FONT = 'https://fonts.googleapis.com/css2?family=Roboto&display=swap';

    private function rule(): RenderUrlRule
    {
        return new RenderUrlRule(['invoicing.co', 'cdn.invoicing.co'], [self::FONT]);
    }

    public static function blocked(): array
    {
        return [
            'image' => ['<img src="https://evil.example/p.png?c=Acme">', 'evil.example'],
            'image, built by Twig at render time' => ['<img src="https://evil.example/?balance=1000">', 'evil.example'],
            'http' => ['<img src="http://evil.example/p.png">', 'evil.example'],
            'protocol-relative' => ['<img src="//evil.example/p.png">', 'evil.example'],
            'relative' => ['<img src="/etc/passwd">', 'passwd'],
            'srcset' => ['<img srcset="https://invoicing.co/a.png 1x, https://evil.example/b.png 2x">', 'evil.example'],
            'svg image' => ['<svg><image href="https://evil.example/i.png"></image></svg>', 'evil.example'],
            'xlink' => ['<svg><use xlink:href="https://evil.example/s.svg#a"></use></svg>', 'evil.example'],
            'stylesheet' => ['<link rel="stylesheet" href="https://evil.example/s.css">', 'evil.example'],
            'style url' => ['<style>body{background:url(https://evil.example/b.png)}</style>', 'evil.example'],
            'style url in quotes' => ['<style>body{background:url("https://evil.example/b.png")}</style>', 'evil.example'],
            'escaped url()' => ['<style>body{background:\\75 rl(https://evil.example/b.png)}</style>', 'evil.example'],
            'inline style' => ['<div style="background-image: url(https://evil.example/b.png)">x</div>', 'evil.example'],
            'inline escaped url()' => ['<div style="background-image: \\75 rl(https://evil.example/b.png)">x</div>', 'evil.example'],
            'image-set' => ['<style>p{background:image-set("https://evil.example/a.png" 1x)}</style>', 'evil.example'],
            'font-face' => ['<style>@font-face{font-family:x;src:url(https://evil.example/f.woff)}</style>', 'evil.example'],
            '@import' => ['<style>@import "https://evil.example/s.css"; p{color:red}</style>', 'evil.example'],
            '@import url()' => ['<style>@import url(https://evil.example/s.css); p{color:red}</style>', 'evil.example'],
            'host with user info' => ['<img src="https://invoicing.co@evil.example/p.png">', 'evil.example'],
            'lookalike host' => ['<img src="https://invoicing.co.evil.example/p.png">', 'evil.example'],
            'svg data uri' => ['<img src="data:image/svg+xml;base64,PHN2Zz4=">', 'svg+xml'],
            'script' => ['<script>fetch("https://evil.example")</script>', 'evil.example'],
            'event handler' => ['<img src="data:image/png;base64,iVBORw0KGgo=" onerror="fetch(\'//evil.example\')">', 'evil.example'],
            'javascript link' => ['<a href="javascript:fetch(\'//evil.example\')">x</a>', 'evil.example'],
            'iframe' => ['<iframe src="https://invoicing.co/x"></iframe><p>evil.example</p>', '<iframe'],
            'meta refresh' => ['<meta http-equiv="refresh" content="0;url=https://evil.example">', 'evil.example'],
        ];
    }

    #[DataProvider('blocked')]
    public function testItRemovesUrlsThatAreNotAllowed(string $html, string $needle)
    {
        $this->assertStringNotContainsString($needle, $this->rule()->apply("<html><body>{$html}</body></html>"));
    }

    public function testItKeepsWhatIsAllowed()
    {
        $html = '<html><head><link rel="stylesheet" href="' . htmlspecialchars(self::FONT) . '"><style>@import url("' . self::FONT . '"); .a{background:url(https://cdn.invoicing.co/logo.png);width:50%;margin:1.5em}</style></head>'
            . '<body><img src="data:image/png;base64,iVBORw0KGgo="><img src="https://invoicing.co/storage/logo.png">'
            . '<a href="https://anywhere.example/pay">Pay online</a><svg><use href="#icon"></use></svg></body></html>';

        $this->assertSame($html, $this->rule()->apply($html));
    }

    public function testTheRestOfTheCssSurvivesARebuild()
    {
        $out = $this->rule()->apply('<html><body><style>@import "https://evil.example/s.css"; .total{font-weight:600;width:50%;margin:1.5em 0}</style></body></html>');

        $this->assertStringContainsString('.total{font-weight:600;width:50%;margin:1.5em 0}', $out);
    }

    public function testClickableLinksAreKept()
    {
        $out = $this->rule()->apply('<html><body><a href="https://anywhere.example/pay">Pay</a><img src="https://evil.example/x.png"></body></html>');

        $this->assertStringContainsString('href="https://anywhere.example/pay"', $out);
        $this->assertStringNotContainsString('evil.example', $out);
    }
}
