<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Unit\Plugin;

use Laminas\Http\Header\GenericHeader;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Stdlib\CookieManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Yireo\LinkPreload\Config\Config;
use Yireo\LinkPreload\Link\LinkParser;
use Yireo\LinkPreload\Plugin\ResponsePlugin;

class ResponsePluginTest extends TestCase
{
    private const HTML = '<!doctype html><html><head><title>T</title></head><body></body></html>';

    public function testHtmlResponseIsParsed()
    {
        $this->assertParsed(true, $this->getResponse());
    }

    public function testNonHttpResponseIsSkipped()
    {
        $linkParser = $this->createMock(LinkParser::class);
        $linkParser->expects($this->never())->method('parse');

        $this->getPlugin($linkParser)->beforeSendResponse($this->createStub(ResponseInterface::class));
    }

    public function testDisabledModuleIsSkipped()
    {
        $this->assertParsed(false, $this->getResponse(), enabled: false);
    }

    public function testRedirectIsSkipped()
    {
        $this->assertParsed(false, $this->getResponse(redirect: true));
    }

    public function testAjaxRequestIsSkipped()
    {
        $this->assertParsed(false, $this->getResponse(), ajax: true);
    }

    public function testResponseWithoutContentIsSkipped()
    {
        $this->assertParsed(false, $this->getResponse(content: false));
    }

    /**
     * @dataProvider getContentTypes
     */
    public function testContentType(mixed $contentType, bool $expected)
    {
        $this->assertParsed($expected, $this->getResponse(contentType: $contentType));
    }

    public static function getContentTypes(): array
    {
        return [
            'missing' => [false, true],
            'empty' => ['', true],
            'html' => ['text/html', true],
            'html with charset' => ['text/html; charset=UTF-8', true],
            'uppercase html' => ['TEXT/HTML', true],
            'html with whitespace' => [' text/html ', true],
            'json' => ['application/json', false],
            'plain text' => ['text/plain', false],
            'png image' => ['image/png', false],
            'gif image' => ['image/gif', false],
            'multiple headers with html first' => [['text/html', 'application/json'], true],
            'multiple headers with json first' => [['application/json', 'text/html'], false],
        ];
    }

    /**
     * @dataProvider getDocuments
     */
    public function testHtmlDocument(string $content, bool $expected)
    {
        $this->assertParsed($expected, $this->getResponse(content: $content));
    }

    public static function getDocuments(): array
    {
        return [
            'doctype' => [self::HTML, true],
            'uppercase doctype' => ['<!DOCTYPE HTML><html></html>', true],
            'leading whitespace' => ["\n\t  " . self::HTML, true],
            'byte order mark' => ["\xEF\xBB\xBF" . self::HTML, true],
            'byte order mark and whitespace' => ["\xEF\xBB\xBF\n " . self::HTML, true],
            'no doctype' => ['<html><head></head></html>', false],
            'embedded doctype' => ['{"html":"<!doctype html>"}', false],
            'empty' => ['', false],
            'binary pixel' => [self::getPixel(), false],
        ];
    }

    /**
     * @dataProvider getPixelContentTypes
     */
    public function testBinaryPixelIsSkipped(string|false $contentType)
    {
        $this->assertParsed(false, $this->getResponse(content: self::getPixel(), contentType: $contentType));
    }

    public static function getPixelContentTypes(): array
    {
        return [
            'png' => ['image/png'],
            'gif' => ['image/gif'],
            'html' => ['text/html'],
            'missing' => [false],
        ];
    }

    private static function getPixel(): string
    {
        return (string)base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
    }

    public function testCookieSkipsParsingWhenCookieIsUsed()
    {
        $this->assertParsed(false, $this->getResponse(), useCookie: true, cookie: '1');
    }

    public function testMissingCookieDoesNotSkipParsingWhenCookieIsUsed()
    {
        $this->assertParsed(true, $this->getResponse(), useCookie: true, cookie: null);
    }

    public function testOtherCookieValueDoesNotSkipParsingWhenCookieIsUsed()
    {
        $this->assertParsed(true, $this->getResponse(), useCookie: true, cookie: '0');
    }

    public function testCookieIsIgnoredWhenCookieIsNotUsed()
    {
        $this->assertParsed(true, $this->getResponse(), useCookie: false, cookie: '1');
    }

    public function testParserExceptionIsLoggedAndNotThrown()
    {
        $exception = new RuntimeException('Something broke');
        $linkParser = $this->createMock(LinkParser::class);
        $linkParser->expects($this->once())->method('parse')->willThrowException($exception);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'Yireo_LinkPreload: Something broke',
            ['exception' => $exception]
        );

        $this->getPlugin($linkParser, logger: $logger)->beforeSendResponse($this->getResponse());
    }

    private function assertParsed(
        bool $expected,
        HttpResponse $response,
        bool $enabled = true,
        bool $ajax = false,
        bool $useCookie = false,
        ?string $cookie = null
    ): void {
        $linkParser = $this->createMock(LinkParser::class);
        $linkParser->expects($expected ? $this->once() : $this->never())->method('parse')->with($response);

        $this->getPlugin($linkParser, $enabled, $ajax, $useCookie, $cookie)->beforeSendResponse($response);
    }

    private function getPlugin(
        LinkParser $linkParser,
        bool $enabled = true,
        bool $ajax = false,
        bool $useCookie = false,
        ?string $cookie = null,
        ?LoggerInterface $logger = null
    ): ResponsePlugin {
        $config = $this->createStub(Config::class);
        $config->method('enabled')->willReturn($enabled);
        $config->method('useCookie')->willReturn($useCookie);

        $request = $this->createStub(HttpRequest::class);
        $request->method('isAjax')->willReturn($ajax);

        $cookieManager = $this->createStub(CookieManagerInterface::class);
        $cookieManager->method('getCookie')->willReturnCallback(
            fn (string $name) => $name === 'linkpreload' ? $cookie : null
        );

        return new ResponsePlugin(
            $config,
            $request,
            $cookieManager,
            $linkParser,
            $logger ?? $this->createStub(LoggerInterface::class)
        );
    }

    private function getResponse(
        string|false $content = self::HTML,
        bool $redirect = false,
        string|array|false $contentType = 'text/html'
    ): HttpResponse {
        $header = false;
        if (is_array($contentType)) {
            $header = new \ArrayIterator(array_map(
                fn (string $value) => new GenericHeader('Content-Type', $value),
                $contentType
            ));
        } elseif ($contentType !== false) {
            $header = new GenericHeader('Content-Type', $contentType);
        }

        $response = $this->createStub(HttpResponse::class);
        $response->method('getContent')->willReturn($content);
        $response->method('isRedirect')->willReturn($redirect);
        $response->method('getHeader')->willReturnCallback(
            fn (string $name) => $name === 'Content-Type' ? $header : false
        );

        return $response;
    }
}
