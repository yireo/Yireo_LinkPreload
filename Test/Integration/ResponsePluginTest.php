<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Integration;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\View\Result\PageFactory;
use Magento\Framework\Module\ModuleListInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Yireo\LinkPreload\Link\LinkParser;
use Yireo\LinkPreload\Plugin\ResponsePlugin;

class ResponsePluginTest extends TestCase
{
    private const SCRIPTS = '<script type="text/javascript" src="/static/a.js"></script>'
        . '<script type="text/javascript" src="/static/b.js"></script>'
        . '<script type="text/javascript" src="/static/c.js"></script>';

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     */
    public function testHtmlResponseIsModified()
    {
        $response = $this->send($this->getHtml(self::SCRIPTS));

        $this->assertStringContainsString('/static/a.js', $this->getLinkHeader($response));
        $this->assertStringContainsString('rel="preload"', (string)$response->getBody());
        $this->assertFalse($response->getHeader(LinkParser::MARKER_HEADER));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     */
    public function testHtmlResponseWithLeadingWhitespaceIsModified()
    {
        $response = $this->send("\xEF\xBB\xBF\n  " . $this->getHtml(self::SCRIPTS), 'text/html; charset=UTF-8');

        $this->assertStringContainsString('/static/a.js', $this->getLinkHeader($response));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @dataProvider getNonHtmlContentTypes
     */
    public function testNonHtmlContentTypeIsNotModified(string $contentType)
    {
        $html = $this->getHtml(self::SCRIPTS);
        $response = $this->send($html, $contentType);

        $this->assertSame($html, (string)$response->getBody());
        $this->assertSame('', $this->getLinkHeader($response));
    }

    public static function getNonHtmlContentTypes(): array
    {
        return [
            ['application/json'],
            ['text/plain'],
            ['application/javascript'],
            ['image/png'],
            ['image/gif'],
        ];
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @dataProvider getPixelContentTypes
     */
    public function testBinaryPixelIsNotModified(?string $contentType)
    {
        $pixel = $this->getPixel();
        $response = $this->send($pixel, $contentType);

        $this->assertSame($pixel, (string)$response->getBody());
        $this->assertSame('', $this->getLinkHeader($response));
    }

    public static function getPixelContentTypes(): array
    {
        return [
            ['image/gif'],
            ['image/png'],
            [null],
        ];
    }

    /**
     * @magentoAppArea frontend
     * @magentoCache full_page enabled
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     */
    public function testLayoutlessResponseDoesNotBecomePublic()
    {
        $response = $this->sendShared($this->getHtml(self::SCRIPTS));

        $this->assertStringContainsString('/static/a.js', $this->getLinkHeader($response));
        $this->assertStringNotContainsString('public', $this->getCacheControlHeader($response));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoCache full_page enabled
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     */
    public function testUnbuiltLayoutDoesNotMakeResponsePublic()
    {
        $objectManager = Bootstrap::getObjectManager();
        $objectManager->get(PageFactory::class)->create();

        $response = $this->sendShared($this->getHtml(self::SCRIPTS));

        $this->assertStringContainsString('/static/a.js', $this->getLinkHeader($response));
        $this->assertStringNotContainsString('public', $this->getCacheControlHeader($response));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     */
    public function testBodyWithEmbeddedDoctypeIsNotModified()
    {
        $body = json_encode(['html' => $this->getHtml(self::SCRIPTS)]);
        $response = $this->send((string)$body);

        $this->assertSame($body, (string)$response->getBody());
        $this->assertSame('', $this->getLinkHeader($response));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     */
    public function testMaliciousUrlsDoNotBreakOrInjectHeaders()
    {
        $response = $this->send($this->getHtml(
            '<script type="text/javascript" src="/static/a.js&#13;&#10;X-Injected: 1"></script>'
            . '<link rel="stylesheet" href="/x.css&gt;; rel=stylesheet, &lt;https://evil.example/x.css" />'
            . '<script type="text/javascript" src="/static/ok.js"></script>'
        ));

        $headers = $response->getHeaders()->toString();
        $this->assertStringNotContainsString('X-Injected', $headers);
        $this->assertStringNotContainsString('evil.example', $headers);
        $this->assertStringContainsString('</static/ok.js>; rel="preload"; as="script"', $headers);
        $this->assertStringNotContainsString('evil.example', $this->getPreloadTags($response));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/max_links 2
     * @magentoConfigFixture current_store system/yireo_linkpreload/max_links 2
     * @magentoAdminConfigFixture system/yireo_linkpreload/max_header_length 0
     * @magentoConfigFixture current_store system/yireo_linkpreload/max_header_length 0
     */
    public function testMaximumNumberOfLinksIsApplied()
    {
        $header = $this->getLinkHeader($this->send($this->getHtml(self::SCRIPTS)));

        $this->assertStringContainsString('/static/b.js', $header);
        $this->assertStringNotContainsString('/static/c.js', $header);
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/max_links 0
     * @magentoConfigFixture current_store system/yireo_linkpreload/max_links 0
     * @magentoAdminConfigFixture system/yireo_linkpreload/max_header_length 60
     * @magentoConfigFixture current_store system/yireo_linkpreload/max_header_length 60
     */
    public function testMaximumHeaderLengthIsApplied()
    {
        $header = $this->getLinkHeader($this->send($this->getHtml(self::SCRIPTS)));

        $this->assertNotSame('', $header);
        $this->assertLessThanOrEqual(60, strlen($header));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/max_links 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/max_links 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/max_header_length 0
     * @magentoConfigFixture current_store system/yireo_linkpreload/max_header_length 0
     * @magentoAdminConfigFixture system/yireo_linkpreload/log_dropped_links 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/log_dropped_links 1
     */
    public function testDroppedLinksAreLogged()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with(
            $this->logicalAnd(
                $this->stringContains('2 link(s) dropped'),
                $this->stringContains('limit: max_links=1')
            )
        );

        $this->sendWithLogger($this->getHtml(self::SCRIPTS), $logger);
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/max_links 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/max_links 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/max_header_length 0
     * @magentoConfigFixture current_store system/yireo_linkpreload/max_header_length 0
     */
    public function testDroppedLinksAreNotLoggedByDefault()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('info');

        $header = $this->getLinkHeader($this->sendWithLogger($this->getHtml(self::SCRIPTS), $logger));

        $this->assertStringContainsString('/static/a.js', $header);
        $this->assertStringNotContainsString('/static/b.js', $header);
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 0
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 0
     */
    public function testDisabledModuleDoesNotModifyResponse()
    {
        $html = $this->getHtml(self::SCRIPTS);
        $response = $this->send($html);

        $this->assertSame($html, (string)$response->getBody());
        $this->assertSame('', $this->getLinkHeader($response));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     */
    public function testRedirectIsNotModified()
    {
        $html = $this->getHtml(self::SCRIPTS);
        $response = $this->send($html, null, fn (HttpResponse $response) => $response->setRedirect('/foobar'));

        $this->assertSame($html, (string)$response->getBody());
        $this->assertSame('', $this->getLinkHeader($response));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     */
    public function testAjaxRequestIsNotModified()
    {
        Bootstrap::getObjectManager()->get(HttpRequest::class)->setParam('isAjax', 1);

        $html = $this->getHtml(self::SCRIPTS);
        $response = $this->send($html);

        $this->assertSame($html, (string)$response->getBody());
        $this->assertSame('', $this->getLinkHeader($response));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/use_cookie 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/use_cookie 1
     */
    public function testResponseIsNotModifiedWhenCookieIsSet()
    {
        $_COOKIE['linkpreload'] = '1';

        try {
            $html = $this->getHtml(self::SCRIPTS);
            $response = $this->send($html);
        } finally {
            unset($_COOKIE['linkpreload']);
        }

        $this->assertSame($html, (string)$response->getBody());
        $this->assertSame('', $this->getLinkHeader($response));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/use_cookie 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/use_cookie 1
     */
    public function testResponseIsModifiedWhenCookieIsMissing()
    {
        unset($_COOKIE['linkpreload']);
        $response = $this->send($this->getHtml(self::SCRIPTS));

        $this->assertStringContainsString('/static/a.js', $this->getLinkHeader($response));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     */
    public function testExistingLinkHeaderIsKept()
    {
        $response = $this->send(
            $this->getHtml(self::SCRIPTS),
            null,
            fn (HttpResponse $response) => $response->setHeader('Link', '<https://example.org>; rel="preconnect"')
        );

        $header = $this->getLinkHeader($response);
        $this->assertStringStartsWith('<https://example.org>; rel="preconnect", ', $header);
        $this->assertStringContainsString('</static/a.js>; rel="preload"; as="script"', $header);
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoAdminConfigFixture dev/css/use_css_critical_path 1
     * @magentoConfigFixture current_store dev/css/use_css_critical_path 1
     */
    public function testStylesheetsAreSkippedWhenCriticalCssIsEnabled()
    {
        $response = $this->send($this->getHtml('<link rel="stylesheet" href="/static/a.css" />' . self::SCRIPTS));

        $this->assertStringNotContainsString('/static/a.css', $this->getLinkHeader($response));
        $this->assertStringNotContainsString('as="style"', $this->getPreloadTags($response));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoAdminConfigFixture dev/css/use_css_critical_path 0
     * @magentoConfigFixture current_store dev/css/use_css_critical_path 0
     */
    public function testStylesheetsAreAddedWhenCriticalCssIsDisabled()
    {
        $response = $this->send($this->getHtml('<link rel="stylesheet" href="/static/a.css" />'));

        $this->assertSame('</static/a.css>; rel="preload"; as="style"', $this->getLinkHeader($response));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/skip_images 0
     * @magentoConfigFixture current_store system/yireo_linkpreload/skip_images 0
     */
    public function testImagesAreAddedWhenNotSkipped()
    {
        if (Bootstrap::getObjectManager()->get(ModuleListInterface::class)->has('Yireo_Webp2')) {
            $this->markTestSkipped('Images are always skipped when Yireo_Webp2 is installed');
        }

        $response = $this->send($this->getHtml('<img src="/media/a.png" alt="" />'));

        $this->assertSame('</media/a.png>; rel="preload"; as="image"', $this->getLinkHeader($response));
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/skip_images 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/skip_images 1
     */
    public function testImagesAreSkippedByDefault()
    {
        $response = $this->send($this->getHtml('<img src="/media/a.png" alt="" />'));

        $this->assertSame('', $this->getLinkHeader($response));
    }

    private function send(string $body, ?string $contentType = null, ?callable $prepare = null): HttpResponse
    {
        $objectManager = Bootstrap::getObjectManager();
        $response = $objectManager->create(HttpResponse::class);
        $response->setBody($body);
        if ($contentType !== null) {
            $response->setHeader('Content-Type', $contentType, true);
        }

        if ($prepare !== null) {
            $prepare($response);
        }

        $objectManager->get(ResponsePlugin::class)->beforeSendResponse($response);

        return $response;
    }

    private function sendWithLogger(string $body, LoggerInterface $logger): HttpResponse
    {
        $objectManager = Bootstrap::getObjectManager();
        $response = $objectManager->create(HttpResponse::class);
        $response->setBody($body);

        $linkParser = $objectManager->create(LinkParser::class, ['logger' => $logger]);
        $objectManager->create(ResponsePlugin::class, ['linkParser' => $linkParser])->beforeSendResponse($response);

        return $response;
    }

    private function sendShared(string $body): HttpResponse
    {
        $objectManager = Bootstrap::getObjectManager();
        $response = $objectManager->get(ResponseInterface::class);
        $this->assertInstanceOf(HttpResponse::class, $response);
        $response->setNoCacheHeaders();
        $response->setBody($body);

        $objectManager->get(ResponsePlugin::class)->beforeSendResponse($response);

        return $response;
    }

    private function getCacheControlHeader(HttpResponse $response): string
    {
        $header = $response->getHeader('Cache-Control');
        if (!$header) {
            return '';
        }

        return (string)$header->getFieldValue();
    }

    private function getPixel(): string
    {
        return (string)base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
    }

    private function getHtml(string $tags): string
    {
        return '<!doctype html><html><head><title>T</title>' . $tags . '</head><body></body></html>';
    }

    private function getLinkHeader(HttpResponse $response): string
    {
        $header = $response->getHeader('Link');
        if (!$header) {
            return '';
        }

        return (string)$header->getFieldValue();
    }

    private function getPreloadTags(HttpResponse $response): string
    {
        preg_match_all('#<link rel="preload"[^>]*>#', (string)$response->getBody(), $matches);
        return implode("\n", $matches[0]);
    }
}
