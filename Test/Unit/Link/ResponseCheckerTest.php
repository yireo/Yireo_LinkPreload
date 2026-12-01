<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Unit\Link;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yireo\LinkPreload\Config\Config;
use Yireo\LinkPreload\Link\ResponseChecker;

final class ResponseCheckerTest extends TestCase
{
    #[DataProvider('requestTypes')]
    public function testOnlyNonAjaxHtmlResponsesAreEligible(bool $ajax): void
    {
        $config = $this->createStub(Config::class);
        $config->method('enabled')->willReturn(true);
        $request = $this->createStub(HttpRequest::class);
        $request->method('isAjax')->willReturn($ajax);
        $response = $this->createMock(HttpResponse::class);
        $response->method('isRedirect')->willReturn(false);
        $response->method('getHeader')->willReturn(false);
        $response->expects($ajax ? $this->never() : $this->once())
            ->method('getContent')
            ->willReturn('<!doctype html><html></html>');

        self::assertSame(!$ajax, (new ResponseChecker($config, $request))->canAddLinks($response));
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function requestTypes(): array
    {
        return [
            'non-Ajax' => [false],
            'Ajax' => [true],
        ];
    }
}
