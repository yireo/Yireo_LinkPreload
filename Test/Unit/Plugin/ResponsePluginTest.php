<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Unit\Plugin;

use Laminas\Http\Header\GenericHeader;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Stdlib\CookieManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Yireo\LinkPreload\Config\Config;
use Yireo\LinkPreload\Link\LinkParser;
use Yireo\LinkPreload\Link\ResponseChecker;
use Yireo\LinkPreload\Plugin\ResponsePlugin;

class ResponsePluginTest extends TestCase
{
    private const HTML = '<!doctype html><html><head><title>T</title></head><body></body></html>';

    private const EXISTING_LINK = '</original.css>; rel="preload"; as="style"';

    private const ADDED_LINK = '</added.css>; rel="preload"; as="style"';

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

    public function testAjaxRequestWithoutMarkerIsSkipped()
    {
        $this->assertParsed(false, $this->getResponse(), ajax: true);
    }

    public function testAjaxRequestWithMarkerOnlyRemovesMarker()
    {
        $marker = new GenericHeader(LinkParser::MARKER_HEADER, '1');
        $response = $this->createMock(HttpResponse::class);
        $response->method('getHeader')->willReturnCallback(
            fn (string $name) => $name === LinkParser::MARKER_HEADER ? $marker : false
        );
        $response->expects($this->once())->method('clearHeader')->with(LinkParser::MARKER_HEADER);
        $response->expects($this->never())->method('setHeader');
        $linkParser = $this->createMock(LinkParser::class);
        $linkParser->expects($this->never())->method('parse');

        $this->getPlugin($linkParser, ajax: true)->beforeSendResponse($response);
    }

    public function testResponseWithoutContentIsSkipped()
    {
        $this->assertParsed(false, $this->getResponse(content: false));
    }

    #[DataProvider('getContentTypes')]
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

    #[DataProvider('getDocuments')]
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

    #[DataProvider('getPixelContentTypes')]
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

    #[DataProvider('markedResponses')]
    public function testMarkedResponseIsNotParsedAndMarkerIsRemoved(
        string $marker,
        string|array $linkHeader,
        string|array|false $expectedLinkHeader,
        bool $enabled = true,
        bool $useCookie = true,
        ?string $cookie = '1'
    ): void {
        $headers = ['Link' => $linkHeader, LinkParser::MARKER_HEADER => $marker];
        $response = $this->createStub(HttpResponse::class);
        $response->method('getHeader')->willReturnCallback(
            static function (string $name) use (&$headers): \ArrayIterator|GenericHeader|false {
                $value = $headers[$name] ?? false;
                if (is_array($value)) {
                    return new \ArrayIterator(array_map(
                        static fn (string $line): GenericHeader => new GenericHeader($name, $line),
                        $value
                    ));
                }

                return $value === false ? false : new GenericHeader($name, $value);
            }
        );
        $response->method('clearHeader')->willReturnCallback(
            static function (string $name) use (&$headers, $response): HttpResponse {
                unset($headers[$name]);
                return $response;
            }
        );
        $response->method('setHeader')->willReturnCallback(
            static function (string $name, string $value, bool $replace) use (&$headers, $response): HttpResponse {
                self::assertTrue($replace);
                $headers[$name] = $value;
                return $response;
            }
        );
        $parser = $this->createMock(LinkParser::class);
        $parser->expects($this->never())->method('parse');

        $this->getPlugin($parser, enabled: $enabled, useCookie: $useCookie, cookie: $cookie)
            ->beforeSendResponse($response);

        self::assertArrayNotHasKey(LinkParser::MARKER_HEADER, $headers);
        self::assertSame($expectedLinkHeader, $headers['Link'] ?? false);
    }

    /**
     * @return array<string, list<string|list<string>|bool|null>>
     */
    public static function markedResponses(): array
    {
        $combined = self::EXISTING_LINK . ', ' . self::ADDED_LINK;
        $quoted = '</article>; rel="alternate"; title="English, UK"';
        $uri = '</search?q=red,blue>; rel="alternate"';
        $media = self::ADDED_LINK . '; media="screen, print"';
        $escapedQuote = '<a.css>; title="x\", y"';
        $escapedQuoteWithoutSpace = '<a.css>; title="x\",y"';
        $appendedScript = ', </b.js>; rel=preload; as=script';

        return [
            'no cookie' => ['1', $combined, $combined, true, true, null],
            'cookie support off' => ['1', $combined, $combined, true, false],
            'cookie strips only appended links' => ['1', $combined, self::EXISTING_LINK],
            'all links were appended' => ['2', self::ADDED_LINK . ', ' . $media, false],
            'commas in media parameters' => ['1', self::EXISTING_LINK . ', ' . $media, self::EXISTING_LINK],
            'commas in quoted parameters and URIs' => [
                '1',
                $quoted . ', ' . $uri . ', ' . self::ADDED_LINK,
                $quoted . ', ' . $uri,
            ],
            'comma after an escaped quote' => ['1', $escapedQuote . $appendedScript, $escapedQuote],
            'comma after an escaped quote without a space' => [
                '1',
                $escapedQuoteWithoutSpace . $appendedScript,
                $escapedQuoteWithoutSpace,
            ],
            'multiple header objects' => ['2', [$combined, $media], self::EXISTING_LINK],
            'zero marker' => ['0', $combined, $combined],
            'non-numeric marker' => ['abc', $combined, $combined],
            'negative marker' => ['-1', $combined, $combined],
            'module disabled' => ['1', $combined, $combined, false],
        ];
    }

    public function testUnmarkedResponseIsParsedAndTheNewMarkerIsRemoved(): void
    {
        $calls = new \ArrayObject();
        $response = $this->createMock(HttpResponse::class);
        $response->method('getContent')->willReturn(self::HTML);
        $response->method('getHeader')->willReturn(false);
        $response->expects($this->once())->method('clearHeader')->with(LinkParser::MARKER_HEADER)
            ->willReturnCallback(static function () use ($calls, $response): HttpResponse {
                $calls->append('clearHeader');
                return $response;
            });
        $parser = $this->createMock(LinkParser::class);
        $parser->expects($this->once())->method('parse')->with($response)
            ->willReturnCallback(static function () use ($calls): void {
                $calls->append('parse');
            });

        $this->getPlugin($parser)->beforeSendResponse($response);

        self::assertSame(['parse', 'clearHeader'], $calls->getArrayCopy());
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
            new ResponseChecker($config),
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
