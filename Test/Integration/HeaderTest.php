<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Integration;

use Magento\Framework\App\Cache\Manager;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Laminas\Http\Header\HeaderInterface;
use Magento\Framework\App\Response\Http;

class HeaderTest extends AbstractTestCase
{
    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     */
    public function testIfLinkHeadersExistsWhenModuleIsEnabled()
    {
        $this->assertEnabledValue(1);
        $linkHeaders = $this->getLinkHeaders();
        $this->assertTrue(count($linkHeaders) > 0, 'No Link-headers found');
        foreach ((new LinkDataProvider())->getLinks() as $link) {
            $this->assertLinkHeadersContain($link[0], $link[1], $linkHeaders);
        }
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     */
    public function testIfStylesheetMediaIsRespected()
    {
        $linkHeader = implode(', ', $this->getLinkHeaders());
        $this->assertMatchesRegularExpression(
            '#css/styles-l\.css>; rel="preload"; as="style"; media="screen and \(min-width: 768px\)"#',
            $linkHeader
        );
        $this->assertStringNotContainsString('css/print.css', $linkHeader);
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoCache full_page enabled
     * @magentoDbIsolation enabled
     * @magentoAppIsolation enabled
     */
    public function testIfLinkHeadersExistsWhenModuleIsEnabledAndWithFullPageCache()
    {
        $this->assertEnabledValue(1);

        if (constant('TESTS_CLEANUP') === 'disabled') {
            $this->markTestSkipped('Test does not work with TESTS_CLEANUP disabled');
        }

        //$this->markTestSkipped('Test does not work with TESTS_CLEANUP enabled');
        $cache = $this->_objectManager->get(Manager::class);
        $cache->clean(['full_page']);

        $this->getLinkHeaders();
        $this->getLinkHeaders();
        /** @var Http $response */
        $response = $this->getResponse();
        $allHeaders = $response->getHeaders();
        $this->assertTrue(count($allHeaders) > 0, 'No headers found: '.$allHeaders->toString());

        $linkHeaders = $this->getLinkHeaders();
        $this->assertTrue(count($linkHeaders) > 0, 'No Link-headers found: '.$allHeaders->toString());
    }

    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 0
     */
    public function testIfLinkHeadersExistsWhenModuleIsDisabled()
    {
        $this->assertEnabledValue(0);
        $linkHeaders = $this->getLinkHeaders();
        $this->assertFalse(count($linkHeaders) > 0, 'Expected no Link-header, but found headers anyway');
    }

    private function getLinkHeaders(): array
    {
        $this->dispatch('/');
        /** @var Http $response */
        $response = $this->getResponse();
        $headers = $response->getHeaders();

        $linkHeaders = [];
        foreach ($headers as $header) {
            /** @var HeaderInterface $header */
            if (preg_match('/^Link:/', $header->toString())) {
                $this->assertValidLinkHeader($header->toString());
                $linkHeaders[] = $header->toString();
                break;
            }
        }

        return $linkHeaders;
    }

    private function assertValidLinkHeader(string $linkHeader): void
    {
        $linkHeader = str_replace('Link:', '', $linkHeader);
        $links = explode(',', $linkHeader);
        foreach ($links as $link) {
            $this->assertValidLink($link);
        }
    }

    private function assertValidLink(string $link): void
    {
        $link = trim($link, " \f\n\r\t\v\x00");
        $linkParams = explode(';', $link);
        $linkUri = trim(array_shift($linkParams), " \f\n\r\t\v\x00");
        $this->assertStringStartsWith('<', $linkUri);
        $this->assertStringEndsWith('>', $linkUri);

        foreach ($linkParams as $linkParam) {
            $linkParam = explode('=', $linkParam);
            $this->assertEquals(2, count($linkParam));
            $linkParamName = trim($linkParam[0], " \f\n\r\t\v\x00");
            $linkParamValue = str_replace('"', '', trim($linkParam[1], " \f\n\r\t\v\x00"));
            $this->assertContains($linkParamName, ['rel', 'as', 'crossorigin', 'media']);

            if ($linkParamName === 'crossorigin') {
                $this->assertContains($linkParamValue, ['anonymous', 'use-credentials']);
            }

            if ($linkParamName === 'rel') {
                $this->assertEquals('preload', $linkParamValue);
            }

            if ($linkParamName === 'as') {
                $this->assertContains($linkParamValue, ['style', 'script', 'font', 'image']);
            }
        }
    }

    private function assertLinkHeadersContain(string $type, string $uri, array $linkHeaders): void
    {
        $match = false;
        foreach ($linkHeaders as $linkHeader) {
            if (strstr($linkHeader, $uri)) {
                $match = true;
            }
        }

        $this->assertTrue($match, 'Failed to find '.$type.' "'.$uri.'"');
    }
}
