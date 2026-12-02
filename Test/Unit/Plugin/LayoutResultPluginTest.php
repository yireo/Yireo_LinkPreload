<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Unit\Plugin;

use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Result\Layout;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TypeError;
use Yireo\LinkPreload\Config\Config;
use Yireo\LinkPreload\Link\LinkParser;
use Yireo\LinkPreload\Link\ResponseChecker;
use Yireo\LinkPreload\Plugin\LayoutResultPlugin;

final class LayoutResultPluginTest extends TestCase
{
    #[DataProvider('skippedResponses')]
    public function testSkippedResponseIsNotParsed(bool $isHttp): void
    {
        $response = $isHttp
            ? $this->createStub(HttpResponse::class)
            : $this->createStub(ResponseInterface::class);
        $checker = $this->createMock(ResponseChecker::class);
        $check = $checker->expects($isHttp ? $this->once() : $this->never())->method('canAddLinks');
        if ($isHttp) {
            $check->with($response)->willReturn(false);
        }

        $parser = $this->createMock(LinkParser::class);
        $parser->expects($this->never())->method('parse');
        $subject = $this->createMock(Layout::class);
        $subject->expects($this->never())->method('getLayout');
        $plugin = new LayoutResultPlugin($checker, $parser, $this->createStub(LoggerInterface::class));
        $result = new \stdClass();

        self::assertSame($result, $plugin->afterRenderResult($subject, $result, $response));
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function skippedResponses(): array
    {
        return [
            'not an HTTP response' => [false],
            'checker rejected HTTP response' => [true],
        ];
    }

    #[DataProvider('parserOutcomes')]
    public function testEligibleResponseUsesSubjectLayoutAndPreservesResult(?TypeError $exception): void
    {
        $response = $this->createStub(HttpResponse::class);
        $layout = $this->createStub(LayoutInterface::class);
        $subject = $this->createStub(Layout::class);
        $subject->method('getLayout')->willReturn($layout);
        $checker = $this->createMock(ResponseChecker::class);
        $checker->expects($this->once())->method('canAddLinks')->with($response)->willReturn(true);
        $parser = $this->createMock(LinkParser::class);
        $parse = $parser->expects($this->once())->method('parse')->with($response, $layout);
        $logger = $this->createMock(LoggerInterface::class);
        if ($exception === null) {
            $logger->expects($this->never())->method('error');
        } else {
            $parse->willThrowException($exception);
            $logger->expects($this->once())->method('error')->with(
                'Yireo_LinkPreload: Could not parse links',
                ['exception' => $exception]
            );
        }
        $plugin = new LayoutResultPlugin($checker, $parser, $logger);
        $result = new \stdClass();

        self::assertSame($result, $plugin->afterRenderResult($subject, $result, $response));
    }

    /**
     * @return array<string, array{?TypeError}>
     */
    public static function parserOutcomes(): array
    {
        return [
            'successful parsing' => [null],
            'parser throws an error' => [new TypeError('Could not parse links')],
        ];
    }

    public function testHtmlResponseIsParsedWithoutConsultingTheRequest(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('enabled')->willReturn(true);
        $response = $this->createStub(HttpResponse::class);
        $response->method('isRedirect')->willReturn(false);
        $response->method('getHeader')->willReturn(false);
        $response->method('getContent')->willReturn('<!doctype html><html></html>');
        $layout = $this->createStub(LayoutInterface::class);
        $subject = $this->createStub(Layout::class);
        $subject->method('getLayout')->willReturn($layout);
        $parser = $this->createMock(LinkParser::class);
        $parser->expects($this->once())->method('parse')->with($response, $layout);
        $plugin = new LayoutResultPlugin(
            new ResponseChecker($config),
            $parser,
            $this->createStub(LoggerInterface::class)
        );
        $result = new \stdClass();

        self::assertSame($result, $plugin->afterRenderResult($subject, $result, $response));
    }
}
