<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Unit\Link;

use Laminas\Http\Header\GenericHeader;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\View\Asset\Repository;
use Magento\Framework\View\Element\Text;
use Magento\Framework\View\LayoutInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Yireo\LinkPreload\Config\Config;
use Yireo\LinkPreload\Link\LinkParser;
use Yireo\LinkPreload\Plugin\LayoutPlugin;

class LinkParserTest extends TestCase
{
    private string $header = '';

    private array $logMessages = [];

    private ?string $marker = null;

    public function testScriptWithIntegrityGetsIntegrityAndCrossoriginInPreloadTag()
    {
        $body = $this->parse(
            '<script type="text/javascript" src="/static/a.js" integrity="sha256-abc" crossorigin="anonymous"></script>'
        );

        $this->assertStringContainsString(
            '<link rel="preload" as="script" href="/static/a.js" integrity="sha256-abc" crossorigin="anonymous" />',
            $body
        );
    }

    public function testScriptWithIntegrityAndNoCrossoriginDefaultsToAnonymous()
    {
        $body = $this->parse('<script type="text/javascript" src="/static/a.js" integrity="sha256-abc"></script>');

        $this->assertStringContainsString(
            '<link rel="preload" as="script" href="/static/a.js" integrity="sha256-abc" crossorigin="anonymous" />',
            $body
        );
    }

    public function testScriptCrossoriginValueIsKept()
    {
        $body = $this->parse(
            '<script type="text/javascript" src="/static/a.js" integrity="sha256-abc" crossorigin="use-credentials"></script>'
        );

        $this->assertStringContainsString(
            '<link rel="preload" as="script" href="/static/a.js" integrity="sha256-abc" crossorigin="use-credentials" />',
            $body
        );
    }

    public function testScriptWithoutIntegrityIsUnchanged()
    {
        $body = $this->parse('<script type="text/javascript" src="/static/a.js"></script>');

        $this->assertStringContainsString(
            '<link rel="preload" as="script" href="/static/a.js" />',
            $body
        );
        $this->assertSame('</static/a.js>; rel="preload"; as="script"', $this->header);
    }

    public function testScriptWithEmptyCrossoriginAndIntegrityGetsAnonymous()
    {
        $body = $this->parse(
            '<script type="text/javascript" src="/static/a.js" integrity="sha256-abc" crossorigin=""></script>'
        );

        $this->assertStringContainsString(
            '<link rel="preload" as="script" href="/static/a.js" integrity="sha256-abc" crossorigin="anonymous" />',
            $body
        );
    }

    public function testScriptWithCrossoriginWithoutIntegrityKeepsCrossorigin()
    {
        $body = $this->parse(
            '<script type="text/javascript" src="https://cdn.example.org/a.js" crossorigin="anonymous"></script>'
        );

        $this->assertStringContainsString(
            '<link rel="preload" as="script" href="https://cdn.example.org/a.js" crossorigin="anonymous" />',
            $body
        );
    }

    public function testScriptWithEmptyCrossoriginWithoutIntegrityGetsAnonymous()
    {
        $body = $this->parse('<script type="text/javascript" src="/static/a.js" crossorigin></script>');

        $this->assertStringContainsString(
            '<link rel="preload" as="script" href="/static/a.js" crossorigin="anonymous" />',
            $body
        );
    }

    public function testInvalidCrossoriginValueBecomesAnonymous()
    {
        $body = $this->parse(
            '<script type="text/javascript" src="/static/a.js" integrity="sha256-abc" crossorigin="foobar"></script>'
        );

        $this->assertStringContainsString(
            '<link rel="preload" as="script" href="/static/a.js" integrity="sha256-abc" crossorigin="anonymous" />',
            $body
        );
        $this->assertStringNotContainsString('foobar', $this->getPreloadTags($body));
    }

    public function testCrossoriginValueIsCaseInsensitive()
    {
        $body = $this->parse(
            '<script type="text/javascript" src="/static/a.js" integrity="sha256-abc" crossorigin="USE-CREDENTIALS"></script>'
        );

        $this->assertStringContainsString('crossorigin="use-credentials" />', $body);
    }

    public function testIntegrityIsEscaped()
    {
        $body = $this->parse(
            '<script type="text/javascript" src="/static/a.js" integrity="sha256-&quot;&gt;&lt;x"></script>'
        );

        $tags = $this->getPreloadTags($body);
        $this->assertStringContainsString('integrity="sha256-&quot;&gt;&lt;x"', $tags);
        $this->assertStringNotContainsString('<x', $tags);
    }

    public function testHrefIsEscaped()
    {
        $body = $this->parse('<script type="text/javascript" src="/static/a.js?x=1&amp;z=1"></script>');

        $this->assertStringContainsString('href="/static/a.js?x=1&amp;z=1"', $this->getPreloadTags($body));
    }

    #[DataProvider('getMaliciousUrls')]
    public function testUrlWithUnsafeCharactersIsSkipped(string $src)
    {
        $body = $this->parse(
            '<script type="text/javascript" src="' . $src . '"></script>'
            . '<script type="text/javascript" src="/static/ok.js"></script>'
        );

        $this->assertSame('</static/ok.js>; rel="preload"; as="script"', $this->header);
        $this->assertSame(
            '<link rel="preload" as="script" href="/static/ok.js" />',
            $this->getPreloadTags($body)
        );
    }

    public static function getMaliciousUrls(): array
    {
        return [
            'greater than' => ['/a.js&gt;; rel=stylesheet'],
            'less than' => ['/a.js&lt;x'],
            'quote' => ['/a.js&quot;x'],
            'single quote' => ["/a.js&#39;x"],
            'space' => ['/a.js x'],
            'newline entity' => ['/a.js&#10;Set-Cookie: x=1'],
            'carriage return entity' => ['/a.js&#13;&#10;X: 1'],
            'tab entity' => ['/a.js&#9;x'],
            'injected entry' => ['/a.js&gt;; rel=preload, &lt;https://evil.example/x.css&gt;; rel=stylesheet'],
            'javascript scheme' => ['javascript:alert(1)'],
        ];
    }

    public function testCommaAndSemicolonAreEncodedInHeaderOnly()
    {
        $body = $this->parse('<script type="text/javascript" src="/static/a.js?x=1,2;3"></script>');

        $this->assertSame('</static/a.js?x=1%2C2%3B3>; rel="preload"; as="script"', $this->header);
        $this->assertStringContainsString('href="/static/a.js?x=1,2;3"', $body);
    }

    public function testNonAsciiCharactersArePercentEncoded()
    {
        $this->parse('<script type="text/javascript" src="/static/café.js"></script>');

        $this->assertSame('</static/caf%C3%A9.js>; rel="preload"; as="script"', $this->header);
    }

    public function testDollarAndBackslashInUrlAreNotTreatedAsBackReference()
    {
        $body = $this->parse('<script type="text/javascript" src="/static/a$0\\1.js"></script>');

        $this->assertStringContainsString('href="/static/a$0\\1.js"', $body);
        $this->assertSame(1, substr_count($body, '</title>'));
    }

    public function testTagsAreInsertedAfterHeadTitleOnly()
    {
        $html = '<!doctype html><html><head>'
            . '<script type="text/javascript" src="/static/a.js"></script></head>'
            . '<body><svg><title>Icon</title></svg></body></html>';
        $body = $this->parse('', $html);

        $this->assertStringContainsString('<svg><title>Icon</title></svg>', $body);
        $this->assertStringContainsString(
            "<head>\n" . '<link rel="preload" as="script" href="/static/a.js" />',
            $body
        );
    }

    public function testTagsAreNotInsertedWithoutHead()
    {
        $html = '<svg><title>Icon</title></svg><script type="text/javascript" src="/static/a.js"></script>';
        $body = $this->parse('', $html);

        $this->assertSame($html, $body);
        $this->assertSame('</static/a.js>; rel="preload"; as="script"', $this->header);
    }

    public function testMaximumNumberOfLinksIsApplied()
    {
        $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>'
            . '<script type="text/javascript" src="/static/b.js"></script>'
            . '<script type="text/javascript" src="/static/c.js"></script>',
            null,
            2
        );

        $this->assertSame(
            '</static/a.js>; rel="preload"; as="script", </static/b.js>; rel="preload"; as="script"',
            $this->header
        );
        $this->assertSame('2', $this->marker);
    }

    public function testMaximumHeaderLengthIsApplied()
    {
        $entry = '</static/a.js>; rel="preload"; as="script"';
        $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>'
            . '<script type="text/javascript" src="/static/b.js"></script>',
            null,
            0,
            strlen($entry) + 1
        );

        $this->assertSame($entry, $this->header);
    }

    public function testStylesArePrioritizedOverScriptsInHeader()
    {
        $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>'
            . '<link rel="stylesheet" href="/static/a.css" />',
            null,
            1,
            0,
            false
        );

        $this->assertSame('</static/a.css>; rel="preload"; as="style"', $this->header);
    }

    public function testExternalUrlContainingBaseUrlIsNotMadeRelative()
    {
        $this->parse(
            '<script type="text/javascript" src="https://cdn.example.org/https://example.com/a.js"></script>'
        );

        $this->assertSame(
            '<https://cdn.example.org/https://example.com/a.js>; rel="preload"; as="script"',
            $this->header
        );
    }

    public function testBaseUrlIsMadeRelative()
    {
        $this->parse('<script type="text/javascript" src="https://example.com/static/a.js"></script>');

        $this->assertSame('</static/a.js>; rel="preload"; as="script"', $this->header);
    }

    public function testDeferredScriptWithIntegrityIsSkipped()
    {
        $body = $this->parse(
            '<script type="text/javascript" src="/static/a.js" integrity="sha256-abc" defer></script>'
        );

        $this->assertStringNotContainsString('rel="preload"', $body);
        $this->assertSame('', $this->header);
    }

    public function testAsyncScriptWithIntegrityIsSkipped()
    {
        $body = $this->parse(
            '<script type="text/javascript" src="/static/a.js" integrity="sha256-abc" async></script>'
        );

        $this->assertStringNotContainsString('rel="preload"', $body);
        $this->assertSame('', $this->header);
    }

    public function testLinkHeaderContainsCrossoriginForScriptWithIntegrity()
    {
        $this->parse(
            '<script type="text/javascript" src="/static/a.js" integrity="sha256-abc" crossorigin="use-credentials"></script>'
        );

        $this->assertSame('</static/a.js>; rel="preload"; as="script"; crossorigin="use-credentials"', $this->header);
        $this->assertStringNotContainsString('integrity', $this->header);
    }

    public function testLinkHeaderContainsCrossoriginForScriptWithCrossoriginOnly()
    {
        $this->parse('<script type="text/javascript" src="/static/a.js" crossorigin="anonymous"></script>');

        $this->assertSame('</static/a.js>; rel="preload"; as="script"; crossorigin="anonymous"', $this->header);
    }

    public function testStylesheetsAreAddedWhenCriticalCssIsDisabled()
    {
        $body = $this->parse(
            '<link rel="stylesheet" href="/static/a.css" />'
            . '<link rel="stylesheet" href="/static/high.css" fetchpriority="high" />'
            . '<link rel="stylesheet" href="/static/low.css" fetchpriority="low" />',
            criticalEnabled: false
        );

        $this->assertSame(
            '</static/a.css>; rel="preload"; as="style", </static/high.css>; rel="preload"; as="style"',
            $this->header
        );
        $this->assertStringContainsString('<link rel="preload" as="style" href="/static/a.css" />', $body);
        $this->assertStringNotContainsString('low.css', $this->getPreloadTags($body));
    }

    public function testStylesheetsAreSkippedWhenCriticalCssIsEnabled()
    {
        $body = $this->parse('<link rel="stylesheet" href="/static/a.css" />', criticalEnabled: true);

        $this->assertSame('', $this->header);
        $this->assertSame('', $this->getPreloadTags($body));
    }

    public function testStylesheetMediaIsAddedToHeaderAndPreloadTag()
    {
        $body = $this->parse(
            '<link rel="stylesheet" href="/static/styles-m.css" />'
            . '<link rel="stylesheet" href="/static/styles-l.css" media="screen and (min-width: 768px)" />',
            criticalEnabled: false
        );

        $this->assertSame(
            '</static/styles-m.css>; rel="preload"; as="style", '
            . '</static/styles-l.css>; rel="preload"; as="style"; media="screen and (min-width: 768px)"',
            $this->header
        );
        $this->assertStringContainsString(
            '<link rel="preload" as="style" href="/static/styles-l.css" media="screen and (min-width: 768px)" />',
            $body
        );
    }

    #[DataProvider('getPrintMedia')]
    public function testPrintStylesheetIsSkipped(string $media)
    {
        $body = $this->parse(
            '<link rel="stylesheet" href="/static/print.css" media="' . $media . '" />'
            . '<link rel="stylesheet" href="/static/a.css" />',
            criticalEnabled: false
        );

        $this->assertSame('</static/a.css>; rel="preload"; as="style"', $this->header);
        $this->assertStringNotContainsString('print.css', $this->getPreloadTags($body));
    }

    public static function getPrintMedia(): array
    {
        return [
            'lowercase' => ['print'],
            'uppercase with whitespace' => [' PRINT '],
        ];
    }

    #[DataProvider('getMediaWithoutQuery')]
    public function testMediaMatchingAllScreensIsNotAdded(string $media)
    {
        $body = $this->parse(
            '<link rel="stylesheet" href="/static/a.css" media="' . $media . '" />',
            criticalEnabled: false
        );

        $this->assertSame('</static/a.css>; rel="preload"; as="style"', $this->header);
        $this->assertSame('<link rel="preload" as="style" href="/static/a.css" />', $this->getPreloadTags($body));
    }

    public static function getMediaWithoutQuery(): array
    {
        return [
            'empty' => [''],
            'all' => ['all'],
            'screen' => ['Screen'],
        ];
    }

    #[DataProvider('getUnsafeMedia')]
    public function testUnsafeMediaIsDroppedButStylesheetIsKept(string $media)
    {
        $body = $this->parse(
            '<link rel="stylesheet" href="/static/a.css" media="' . $media . '" />',
            criticalEnabled: false
        );

        $this->assertSame('</static/a.css>; rel="preload"; as="style"', $this->header);
        $this->assertSame('<link rel="preload" as="style" href="/static/a.css" />', $this->getPreloadTags($body));
    }

    public static function getUnsafeMedia(): array
    {
        return [
            'quote' => ['screen&quot;; rel=stylesheet'],
            'semicolon' => ['screen; rel=stylesheet'],
            'backslash' => ['screen\\'],
            'control character' => ['screen&#1;'],
            'non-ascii' => ['écran'],
            'too long' => [str_repeat('(min-width: 1px) and ', 20) . 'screen'],
        ];
    }

    public function testMediaWhitespaceIsCollapsed()
    {
        $this->parse(
            '<link rel="stylesheet" href="/static/a.css" media="screen&#10;and&#9; (min-width: 768px)" />',
            criticalEnabled: false
        );

        $this->assertSame(
            '</static/a.css>; rel="preload"; as="style"; media="screen and (min-width: 768px)"',
            $this->header
        );
    }

    public function testMediaRangeSyntaxIsEscapedInPreloadTag()
    {
        $body = $this->parse(
            '<link rel="stylesheet" href="/static/a.css" media="(width &gt;= 768px)" />',
            criticalEnabled: false
        );

        $this->assertSame('</static/a.css>; rel="preload"; as="style"; media="(width >= 768px)"', $this->header);
        $this->assertSame(
            '<link rel="preload" as="style" href="/static/a.css" media="(width &gt;= 768px)" />',
            $this->getPreloadTags($body)
        );
    }

    public function testStylesheetWithMediaCanBeRemovedViaLayout()
    {
        $body = $this->parse(
            '<link rel="stylesheet" href="/static/frontend/Magento/luma/en_US/css/styles-m.css" />'
            . '<link rel="stylesheet" href="/static/frontend/Magento/luma/en_US/css/styles-l.css"'
            . ' media="screen and (min-width: 768px)" />',
            criticalEnabled: false,
            layoutData: ['styles' => ['css/styles-l.css' => false]]
        );

        $this->assertSame(
            '</static/frontend/Magento/luma/en_US/css/styles-m.css>; rel="preload"; as="style"',
            $this->header
        );
        $this->assertStringNotContainsString('styles-l.css', $this->getPreloadTags($body));
    }

    public function testImagesAreAddedUnlessLazyWhenNotSkipped()
    {
        $html = '<!doctype html><html><head><title>T</title></head><body>'
            . '<img src="/media/a.png" alt="" /><img src="/media/lazy.png" loading="lazy" alt="" />'
            . '</body></html>';
        $body = $this->parse('', $html, skipImages: false);

        $this->assertSame('</media/a.png>; rel="preload"; as="image"', $this->header);
        $this->assertSame('<link rel="preload" as="image" href="/media/a.png" />', $this->getPreloadTags($body));
    }

    public function testImagesAreSkippedWhenConfigured()
    {
        $html = '<!doctype html><html><head><title>T</title></head><body><img src="/media/a.png" alt="" /></body></html>';
        $this->parse('', $html, skipImages: true);

        $this->assertSame('', $this->header);
    }

    public function testLayoutLinksAreAdded()
    {
        $body = $this->parse('', layoutData: [
            'scripts' => ['my-script' => 'js/a.js'],
            'fonts' => ['my-font' => 'fonts/a.woff2'],
            'images' => ['my-image' => 'images/a.png'],
            'styles' => ['my-style' => 'css/a.css'],
        ]);

        $prefix = '/static/frontend/Magento/luma/en_US/';
        $this->assertSame(
            '<' . $prefix . 'js/a.js>; rel="preload"; as="script", '
            . '<' . $prefix . 'fonts/a.woff2>; rel="preload"; as="font"; crossorigin="anonymous", '
            . '<' . $prefix . 'images/a.png>; rel="preload"; as="image", '
            . '<' . $prefix . 'css/a.css>; rel="preload"; as="style"',
            $this->header
        );
        $this->assertStringContainsString(
            '<link rel="preload" as="font" href="' . $prefix . 'fonts/a.woff2" crossorigin="anonymous" />',
            $body
        );
        $this->assertSame(4, substr_count($this->getPreloadTags($body), 'rel="preload"'));
    }

    public function testFontHeaderContainsCrossorigin()
    {
        $this->parse('', layoutData: ['fonts' => ['my-font' => 'fonts/a.woff2']]);

        $this->assertStringContainsString('as="font"; crossorigin="anonymous"', $this->header);
    }

    public function testLayoutIsSkippedWhenItsBuildIsPending()
    {
        $this->parse('', layoutData: ['fonts' => ['my-font' => 'fonts/a.woff2']], layoutBuildPending: true);

        $this->assertSame('', $this->header);
    }

    public function testSuppliedLayoutTakesPrecedenceOverInjectedLayout(): void
    {
        $body = $this->parse(
            '',
            layoutData: ['scripts' => ['global' => 'js/global.js']],
            renderingLayout: $this->getLayout(['styles' => ['result' => 'css/result.css']])
        );

        $url = '/static/frontend/Magento/luma/en_US/css/result.css';
        self::assertSame('<' . $url . '>; rel="preload"; as="style"', $this->header);
        self::assertSame('1', $this->marker);
        self::assertSame('<link rel="preload" as="style" href="' . $url . '" />', $this->getPreloadTags($body));
    }

    public function testLayoutLinksArePrioritizedInHeader()
    {
        $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>',
            maxLinks: 1,
            layoutData: ['fonts' => ['my-font' => 'fonts/a.woff2']]
        );

        $this->assertStringContainsString('fonts/a.woff2', $this->header);
        $this->assertStringNotContainsString('/static/a.js', $this->header);
    }

    public function testLayoutLinkSetToFalseRemovesLinkByUrlEnding()
    {
        $body = $this->parse(
            '<script type="text/javascript" src="/static/version1/Vendor_Module/js/remove.js"></script>'
            . '<script type="text/javascript" src="/static/keep.js"></script>',
            layoutData: ['scripts' => ['Vendor_Module/js/remove.js' => false]]
        );

        $this->assertSame('</static/keep.js>; rel="preload"; as="script"', $this->header);
        $this->assertStringNotContainsString('remove.js', $this->getPreloadTags($body));
    }

    public function testLayoutLinkSetToFalseRemovesLinkById()
    {
        $this->parse('', layoutData: [
            'scripts' => ['jquery' => 'jquery.js'],
            'styles' => ['jquery' => false],
        ]);

        $this->assertSame('', $this->header);
    }

    public function testUrlFromHtmlAndLayoutIsAddedOnce()
    {
        $prefix = 'https://example.com/static/frontend/Magento/luma/en_US/';
        $body = $this->parse(
            '<link rel="stylesheet" href="' . $prefix . 'css/styles.css" />',
            criticalEnabled: false,
            layoutData: ['styles' => ['styles' => 'css/styles.css']]
        );

        $this->assertSame(
            '</static/frontend/Magento/luma/en_US/css/styles.css>; rel="preload"; as="style"',
            $this->header
        );
        $this->assertSame(1, substr_count($this->getPreloadTags($body), 'css/styles.css'));
    }

    public function testSameUrlWithDifferentNotationIsAddedOnce()
    {
        $body = $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>'
            . '<script type="text/javascript" src="https://example.com/static/a.js"></script>'
        );

        $this->assertSame('</static/a.js>; rel="preload"; as="script"', $this->header);
        $this->assertSame(1, substr_count($this->getPreloadTags($body), '/static/a.js'));
    }

    public function testBaseUrlWithSubdirectoryKeepsPath()
    {
        $this->parse(
            '<script type="text/javascript" src="https://example.com/shop/static/a.js"></script>',
            baseUrl: 'https://example.com/shop/'
        );

        $this->assertSame('</shop/static/a.js>; rel="preload"; as="script"', $this->header);
    }

    public function testBaseUrlWithStoreCodeKeepsPath()
    {
        $this->parse(
            '<script type="text/javascript" src="https://example.com/default/static/a.js"></script>',
            baseUrl: 'https://example.com/default/'
        );

        $this->assertSame('</default/static/a.js>; rel="preload"; as="script"', $this->header);
    }

    public function testBaseUrlWithSubdirectoryKeepsPathForLayoutLinks()
    {
        $this->parse('', layoutData: ['scripts' => ['a' => 'js/a.js']], baseUrl: 'https://example.com/shop/');

        $this->assertSame(
            '</shop/static/frontend/Magento/luma/en_US/js/a.js>; rel="preload"; as="script"',
            $this->header
        );
    }

    public function testProtocolRelativeUrlIsKept()
    {
        $this->parse('<script type="text/javascript" src="//cdn.example.org/a.js"></script>');

        $this->assertSame('<//cdn.example.org/a.js>; rel="preload"; as="script"', $this->header);
    }

    #[DataProvider('getSkippedUrls')]
    public function testUnsupportedUrlIsSkipped(string $src)
    {
        $body = $this->parse('<script type="text/javascript" src="' . $src . '"></script>');

        $this->assertSame('', $this->header);
        $this->assertSame('', $this->getPreloadTags($body));
    }

    public static function getSkippedUrls(): array
    {
        return [
            'relative without slash' => ['static/a.js'],
            'data url' => ['data:text/javascript,alert(1)'],
            'ftp url' => ['ftp://example.com/a.js'],
            'empty' => [''],
        ];
    }

    public function testBodyLargerThanMaximumIsIgnored()
    {
        $html = '<!doctype html><html><head><title>T</title>'
            . '<script type="text/javascript" src="/static/a.js"></script></head><body>'
            . str_repeat('x', 2097152) . '</body></html>';
        $body = $this->parse('', $html);

        $this->assertSame('', $this->header);
        $this->assertSame($html, $body);
    }

    public function testResponseWithoutLinksIsUnchanged()
    {
        $html = '<!doctype html><html><head><title>T</title></head><body></body></html>';
        $body = $this->parse('', $html);

        $this->assertSame('', $this->header);
        $this->assertSame('0', $this->marker);
        $this->assertSame($html, $body);
    }

    public function testTagsAreInsertedAfterHeadWithAttributesWithoutTitle()
    {
        $html = '<!doctype html><html><head lang="en">'
            . '<script type="text/javascript" src="/static/a.js"></script></head><body></body></html>';
        $body = $this->parse('', $html);

        $this->assertStringContainsString(
            "<head lang=\"en\">\n" . '<link rel="preload" as="script" href="/static/a.js" />',
            $body
        );
    }

    public function testFirstEntryLongerThanMaximumHeaderLengthSetsNoHeader()
    {
        $body = $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>',
            maxHeaderLength: 10
        );

        $this->assertSame('', $this->header);
        $this->assertStringContainsString('<link rel="preload" as="script" href="/static/a.js" />', $body);
    }

    public function testExistingLinkHeaderIsKept()
    {
        $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>',
            existingLinkHeader: '<https://example.org>; rel="preconnect"'
        );

        $this->assertSame(
            '<https://example.org>; rel="preconnect", </static/a.js>; rel="preload"; as="script"',
            $this->header
        );
        $this->assertSame('1', $this->marker);
    }

    public function testExistingLinkHeaderCountsTowardsMaximumNumberOfLinks()
    {
        $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>'
            . '<script type="text/javascript" src="/static/b.js"></script>',
            maxLinks: 2,
            existingLinkHeader: '<https://example.org>; rel="preconnect"'
        );

        $this->assertSame(
            '<https://example.org>; rel="preconnect", </static/a.js>; rel="preload"; as="script"',
            $this->header
        );
    }

    public function testExistingLinkHeaderCountsTowardsMaximumHeaderLength()
    {
        $existing = '<https://example.org>; rel="preconnect"';
        $entry = '</static/a.js>; rel="preload"; as="script"';
        $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>'
            . '<script type="text/javascript" src="/static/b.js"></script>',
            maxHeaderLength: strlen($existing) + 2 + strlen($entry),
            existingLinkHeader: $existing
        );

        $this->assertSame($existing . ', ' . $entry, $this->header);
    }

    public function testUrlInExistingLinkHeaderIsNotRepeated()
    {
        $existing = '</static/a.js>; rel="preload"; as="script"';
        $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>'
            . '<script type="text/javascript" src="/static/b.js"></script>',
            existingLinkHeader: $existing
        );

        $this->assertSame($existing . ', </static/b.js>; rel="preload"; as="script"', $this->header);
    }

    public function testExistingLinkHeaderIsUntouchedWithoutNewLinks()
    {
        $this->parse('', existingLinkHeader: '<https://example.org>; rel="preconnect"');

        $this->assertSame('', $this->header);
        $this->assertSame('0', $this->marker);
    }

    public function testDroppedLinksByMaximumNumberOfLinksAreLogged()
    {
        $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>'
            . '<script type="text/javascript" src="/static/b.js"></script>'
            . '<script type="text/javascript" src="/static/c.js"></script>',
            maxLinks: 1,
            logDroppedLinks: true
        );

        $this->assertSame('</static/a.js>; rel="preload"; as="script"', $this->header);
        $this->assertCount(1, $this->logMessages);
        $this->assertStringContainsString('2 link(s) dropped', $this->logMessages[0]);
        $this->assertStringContainsString('limit: max_links=1', $this->logMessages[0]);
        $this->assertStringContainsString('path: /some/page)', $this->logMessages[0]);
    }

    public function testDroppedLinksByMaximumHeaderLengthAreLogged()
    {
        $entry = '</static/a.js>; rel="preload"; as="script"';
        $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>'
            . '<script type="text/javascript" src="/static/b.js"></script>',
            maxHeaderLength: strlen($entry) + 5,
            logDroppedLinks: true
        );

        $this->assertSame($entry, $this->header);
        $this->assertCount(1, $this->logMessages);
        $this->assertStringContainsString('1 link(s) dropped', $this->logMessages[0]);
        $this->assertStringContainsString('limit: max_header_length=' . (strlen($entry) + 5), $this->logMessages[0]);
        $this->assertStringContainsString('header length: ' . strlen($entry), $this->logMessages[0]);
    }

    public function testNothingIsLoggedWithoutDroppedLinks()
    {
        $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>',
            maxLinks: 5,
            maxHeaderLength: 4096,
            logDroppedLinks: true
        );

        $this->assertSame([], $this->logMessages);
    }

    public function testDuplicatesOfExistingLinkHeaderAreNotCountedAsDropped()
    {
        $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>',
            maxLinks: 1,
            existingLinkHeader: '</static/a.js>; rel="preload"; as="script"',
            logDroppedLinks: true
        );

        $this->assertSame([], $this->logMessages);
    }

    public function testNothingIsLoggedWhenLoggingIsDisabled()
    {
        $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>'
            . '<script type="text/javascript" src="/static/b.js"></script>',
            maxLinks: 1
        );

        $this->assertSame('</static/a.js>; rel="preload"; as="script"', $this->header);
        $this->assertSame([], $this->logMessages);
    }

    public function testLoggedPathContainsNoQueryStringOrControlCharacters()
    {
        $this->parse(
            '<script type="text/javascript" src="/static/a.js"></script>'
            . '<script type="text/javascript" src="/static/b.js"></script>',
            maxLinks: 1,
            logDroppedLinks: true,
            requestUri: "/some/\npage?token=secret#hash"
        );

        $this->assertCount(1, $this->logMessages);
        $this->assertStringContainsString('path: /some/page)', $this->logMessages[0]);
        $this->assertStringNotContainsString('secret', $this->logMessages[0]);
        $this->assertStringNotContainsString("\n", $this->logMessages[0]);
    }

    private function getPreloadTags(string $body): string
    {
        preg_match_all('#<link rel="preload"[^>]*>#', $body, $matches);
        return implode("\n", $matches[0]);
    }

    private function parse(
        string $scriptTag,
        ?string $html = null,
        int $maxLinks = 0,
        int $maxHeaderLength = 0,
        bool $criticalEnabled = true,
        bool $skipImages = true,
        array $layoutData = [],
        string $baseUrl = 'https://example.com/',
        ?string $existingLinkHeader = null,
        bool $layoutBuildPending = false,
        bool $logDroppedLinks = false,
        string $requestUri = '/some/page',
        ?LayoutInterface $renderingLayout = null
    ): string {
        $html = $html ?? '<html><head><title>T</title>' . $scriptTag . '</head><body></body></html>';
        $this->header = '';
        $this->marker = null;

        /** @var HttpResponse&Stub $response */
        $response = $this->createStub(HttpResponse::class);
        $response->method('getContent')->willReturn($html);
        $response->method('getBody')->willReturn($html);
        $response->method('getHeader')->willReturnCallback(
            function (string $name) use ($existingLinkHeader) {
                if ($name !== 'Link' || $existingLinkHeader === null) {
                    return false;
                }

                return new GenericHeader('Link', $existingLinkHeader);
            }
        );
        $result = $html;
        $response->method('setBody')->willReturnCallback(
            function (string $body) use (&$result, $response) {
                $result = $body;
                return $response;
            }
        );
        $response->method('setHeader')->willReturnCallback(
            function (string $name, string $value, bool $replace) use ($response): HttpResponse {
                if ($name === 'Link') {
                    $this->header = $value;
                }
                if ($name === LinkParser::MARKER_HEADER) {
                    self::assertTrue($replace);
                    $this->marker = $value;
                }
                return $response;
            }
        );

        $config = $this->createStub(Config::class);
        $config->method('isCriticalEnabled')->willReturn($criticalEnabled);
        $config->method('skipImages')->willReturn($skipImages);
        $config->method('getMaxLinks')->willReturn($maxLinks);
        $config->method('getMaxHeaderLength')->willReturn($maxHeaderLength);
        $config->method('logDroppedLinks')->willReturn($logDroppedLinks);

        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturn($baseUrl);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $assetRepository = $this->createStub(Repository::class);
        $assetRepository->method('getUrlWithParams')->willReturnCallback(
            fn (string $fileId) => $baseUrl . 'static/frontend/Magento/luma/en_US/' . $fileId
        );

        $layout = $this->getLayout($layoutData);
        $layoutPlugin = new LayoutPlugin();
        if ($layoutBuildPending) {
            $layoutPlugin->afterSetBuilder($layout, null);
        }

        $request = $this->createStub(HttpRequest::class);
        $request->method('getRequestUri')->willReturn($requestUri);

        $this->logMessages = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function ($message) {
            $this->logMessages[] = (string)$message;
        });

        $parser = new LinkParser($config, $storeManager, $layout, $assetRepository, $layoutPlugin, $request, $logger);
        $parser->parse($response, $renderingLayout);

        return $result;
    }

    /**
     * @param array<string, array<string, string|false>> $layoutData
     */
    private function getLayout(array $layoutData): LayoutInterface
    {
        $layout = $this->createStub(LayoutInterface::class);
        if ($layoutData === []) {
            $layout->method('getBlock')->willReturn(false);
            return $layout;
        }

        $block = $this->createStub(Text::class);
        $block->method('getData')->willReturnCallback(
            static fn (string $key = ''): ?array => $layoutData[$key] ?? null
        );
        $layout->method('getBlock')->willReturnCallback(
            static fn (string $name): Text|false => $name === 'link-preload' ? $block : false
        );

        return $layout;
    }
}
