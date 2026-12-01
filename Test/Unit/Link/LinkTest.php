<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Unit\Link;

use PHPUnit\Framework\TestCase;
use Yireo\LinkPreload\Link\Link;

class LinkTest extends TestCase
{
    public function testGettersReturnConstructorValues()
    {
        $link = new Link('/static/a.js', 'script', '<script src="/static/a.js"></script>', 'sha256-abc', 'use-credentials');

        $this->assertSame('/static/a.js', $link->getUrl());
        $this->assertSame('script', $link->getType());
        $this->assertSame('<script src="/static/a.js"></script>', $link->getOriginalHtml());
        $this->assertSame('sha256-abc', $link->getIntegrity());
        $this->assertSame('use-credentials', $link->getCrossorigin());
    }

    public function testIntegrityAndCrossoriginDefaultToEmpty()
    {
        $link = new Link('/static/a.js', 'script', '');

        $this->assertSame('', $link->getIntegrity());
        $this->assertSame('', $link->getCrossorigin());
        $this->assertSame('', $link->getMedia());
    }

    public function testHeaderWithMedia()
    {
        $link = new Link('/static/a.css', 'style', '', '', '', 'screen and (min-width: 768px)');

        $this->assertSame('screen and (min-width: 768px)', $link->getMedia());
        $this->assertSame(
            '</static/a.css>; rel="preload"; as="style"; media="screen and (min-width: 768px)"',
            $link->getHeader()
        );
    }

    public function testFontDefaultsToAnonymousCrossorigin()
    {
        $link = new Link('/static/a.woff2', 'font', '');

        $this->assertSame('anonymous', $link->getCrossorigin());
        $this->assertSame('</static/a.woff2>; rel="preload"; as="font"; crossorigin="anonymous"', $link->getHeader());
    }

    public function testFontKeepsGivenCrossorigin()
    {
        $link = new Link('/static/a.woff2', 'font', '', '', 'use-credentials');

        $this->assertSame('use-credentials', $link->getCrossorigin());
    }

    public function testHeaderWithoutCrossorigin()
    {
        $link = new Link('/static/a.css', 'style', '');

        $this->assertSame('</static/a.css>; rel="preload"; as="style"', $link->getHeader());
    }

    public function testHeaderWithCrossorigin()
    {
        $link = new Link('/static/a.js', 'script', '', 'sha256-abc', 'anonymous');

        $this->assertSame('</static/a.js>; rel="preload"; as="script"; crossorigin="anonymous"', $link->getHeader());
    }

    public function testHeaderEncodesCommaAndSemicolon()
    {
        $link = new Link('/static/a.js?x=1,2;3', 'script', '');

        $this->assertSame('</static/a.js?x=1%2C2%3B3>; rel="preload"; as="script"', $link->getHeader());
    }
}
