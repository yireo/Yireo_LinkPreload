<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Unit\Link;

use Magento\Framework\App\Response\Http as HttpResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yireo\LinkPreload\Config\Config;
use Yireo\LinkPreload\Link\ResponseChecker;

final class ResponseCheckerTest extends TestCase
{
    #[DataProvider('responses')]
    public function testOnlyEnabledNonRedirectHtmlResponsesAreEligible(
        bool $enabled,
        bool $redirect,
        string|false $content,
        bool $expected
    ): void {
        $config = $this->createStub(Config::class);
        $config->method('enabled')->willReturn($enabled);
        $response = $this->createStub(HttpResponse::class);
        $response->method('isRedirect')->willReturn($redirect);
        $response->method('getHeader')->willReturn(false);
        $response->method('getContent')->willReturn($content);

        self::assertSame($expected, (new ResponseChecker($config))->canAddLinks($response));
    }

    /**
     * @return array<string, array{bool, bool, string|false, bool}>
     */
    public static function responses(): array
    {
        $html = '<!doctype html><html></html>';

        return [
            'HTML document' => [true, false, $html, true],
            'module disabled' => [false, false, $html, false],
            'redirect' => [true, true, $html, false],
            'no content' => [true, false, false, false],
            'no HTML document' => [true, false, '{"a":1}', false],
        ];
    }
}
