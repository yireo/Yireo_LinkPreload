<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Integration;

use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\LayoutInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Yireo\LinkPreload\Link\LinkParser;

class LayoutLinkTest extends TestCase
{
    /**
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     */
    public function testLayoutLinksAreAddedAsStaticUrls()
    {
        $response = $this->parse('', [
            'scripts' => ['my-script' => 'mage/bootstrap.js'],
            'fonts' => ['my-font' => 'fonts/opensans/regular/opensans-400.woff2'],
            'styles' => ['my-style' => 'mage/calendar.css'],
        ]);

        $linkHeader = $this->getLinkHeader($response);
        $this->assertMatchesRegularExpression('#<[^>]*/static/[^>]*/mage/bootstrap\.js>; rel="preload"; as="script"#', $linkHeader);
        $this->assertMatchesRegularExpression(
            '#<[^>]*/static/[^>]*/fonts/opensans/regular/opensans-400\.woff2>; rel="preload"; as="font"; crossorigin="anonymous"#',
            $linkHeader
        );
        $this->assertMatchesRegularExpression('#<[^>]*/static/[^>]*/mage/calendar\.css>; rel="preload"; as="style"#', $linkHeader);

        $body = (string)$response->getBody();
        $this->assertMatchesRegularExpression(
            '#<link rel="preload" as="font" href="[^"]*/opensans-400\.woff2" crossorigin="anonymous" />#',
            $body
        );
    }

    /**
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     */
    public function testLayoutLinkSetToFalseRemovesLinkFromHtml()
    {
        $response = $this->parse(
            '<script type="text/javascript" src="/static/version1/frontend/Magento/luma/en_US/Vendor_Module/js/remove.js"></script>'
            . '<script type="text/javascript" src="/static/keep.js"></script>',
            ['scripts' => ['Vendor_Module/js/remove.js' => false]]
        );

        $this->assertSame('</static/keep.js>; rel="preload"; as="script"', $this->getLinkHeader($response));
        $this->assertStringNotContainsString('<link rel="preload" as="script" href="/static/version1', (string)$response->getBody());
    }

    /**
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     */
    public function testUrlFromHtmlAndLayoutIsAddedOnce()
    {
        $objectManager = Bootstrap::getObjectManager();
        $url = $objectManager->get(\Magento\Framework\View\Asset\Repository::class)->getUrl('mage/calendar.css');

        $response = $this->parse(
            '<link rel="stylesheet" href="' . $url . '" />',
            ['styles' => ['calendar' => 'mage/calendar.css']]
        );

        $this->assertSame(1, substr_count($this->getLinkHeader($response), 'mage/calendar.css'));
        $this->assertSame(1, substr_count((string)$response->getBody(), 'rel="preload" as="style"'));
    }

    private function parse(string $tags, array $layoutData): HttpResponse
    {
        $objectManager = Bootstrap::getObjectManager();
        $objectManager->get(LayoutInterface::class)->createBlock(Template::class, 'link-preload', ['data' => $layoutData]);

        $response = $objectManager->create(HttpResponse::class);
        $response->setBody('<!doctype html><html><head><title>T</title>' . $tags . '</head><body></body></html>');
        $objectManager->get(LinkParser::class)->parse($response);

        return $response;
    }

    private function getLinkHeader(HttpResponse $response): string
    {
        $header = $response->getHeader('Link');

        return $header ? (string)$header->getFieldValue() : '';
    }
}
