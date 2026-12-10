<?php

declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Integration;

use Laminas\Http\Header\HeaderInterface;
use Magento\Framework\App\Cache\StateInterface;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Http;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\ResponseInterface;
use Magento\TestFramework\TestCase\AbstractController;
use Yireo\LinkPreload\Link\LinkParser;
use Yireo\LinkPreload\Plugin\ResponsePlugin;

/**
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 */
class FullPageCacheTest extends AbstractController
{
    private const CACHE_TYPE = 'full_page';
    private ?bool $originalCacheState = null;

    protected function setUp(): void
    {
        parent::setUp();

        $cacheState = $this->_objectManager->get(StateInterface::class);
        $this->originalCacheState = $cacheState->isEnabled(self::CACHE_TYPE);
        $cacheState->setEnabled(self::CACHE_TYPE, true);
        $this->_objectManager->get(TypeListInterface::class)->cleanType(self::CACHE_TYPE);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->originalCacheState !== null) {
                $this->_objectManager->get(TypeListInterface::class)->cleanType(self::CACHE_TYPE);
                $this->_objectManager->get(StateInterface::class)
                    ->setEnabled(self::CACHE_TYPE, $this->originalCacheState);
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * @magentoAdminConfigFixture system/full_page_cache/caching_application 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/use_cookie 0
     * @magentoConfigFixture current_store system/yireo_linkpreload/use_cookie 0
     */
    public function testCacheHitKeepsLayoutPreloadsWithoutDuplicatingBodyTags(): void
    {
        $this->warmCache();
        $response = $this->dispatchHomePage();

        $this->assertSame('HIT', $this->getHeaderValue($response, 'X-Magento-Cache-Debug'));
        $cachedLink = $this->getHeaderValue($response, 'Link');
        $this->assertStringContainsString('jquery.js>; rel="preload"; as="script"', $cachedLink);
        $this->_objectManager->get(ResponsePlugin::class)->beforeSendResponse($response);

        $this->assertSame($cachedLink, $this->getHeaderValue($response, 'Link'));
        $this->assertPreloadTagsAppearOnce($response);
        $this->assertFalse($response->getHeader(LinkParser::MARKER_HEADER));
    }

    /**
     * @magentoAdminConfigFixture system/full_page_cache/caching_application 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/use_cookie 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/use_cookie 1
     */
    public function testCookieSuppressesCachedLinkHeadersButKeepsBodyPreloads(): void
    {
        $originalCookies = $_COOKIE;
        unset($_COOKIE['linkpreload']);

        try {
            $this->warmCache();
            $_COOKIE['linkpreload'] = '1';
            $response = $this->dispatchHomePage();

            $this->assertSame('HIT', $this->getHeaderValue($response, 'X-Magento-Cache-Debug'));
            $this->assertStringContainsString('jquery.js>', $this->getHeaderValue($response, 'Link'));
            $this->_objectManager->get(ResponsePlugin::class)->beforeSendResponse($response);

            $this->assertStringNotContainsString('rel="preload"', $this->getHeaderValue($response, 'Link'));
            $this->assertPreloadTagsAppearOnce($response);
            $this->assertFalse($response->getHeader(LinkParser::MARKER_HEADER));
        } finally {
            $_COOKIE = $originalCookies;
        }
    }

    /**
     * @magentoAdminConfigFixture system/full_page_cache/caching_application 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/use_cookie 0
     * @magentoConfigFixture current_store system/yireo_linkpreload/use_cookie 0
     */
    public function testAjaxRequestWarmsCacheWithLayoutPreloads(): void
    {
        $this->warmCache(true);
        $response = $this->dispatchHomePage();

        $this->assertSame('HIT', $this->getHeaderValue($response, 'X-Magento-Cache-Debug'));
        $link = $this->getHeaderValue($response, 'Link');
        $this->assertStringContainsString('jquery.js>; rel="preload"; as="script"', $link);
        $this->_objectManager->get(ResponsePlugin::class)->beforeSendResponse($response);

        $this->assertPreloadTagsAppearOnce($response);
        $this->assertFalse($response->getHeader(LinkParser::MARKER_HEADER));
    }

    private function warmCache(bool $ajax = false): void
    {
        $response = $this->dispatchHomePage($ajax);
        $this->assertSame('MISS', $this->getHeaderValue($response, 'X-Magento-Cache-Debug'));
        $this->_objectManager->get(ResponsePlugin::class)->beforeSendResponse($response);
    }

    private function dispatchHomePage(bool $ajax = false): HttpResponse
    {
        $this->resetRequest();
        $this->_objectManager->removeSharedInstance(ResponseInterface::class);
        $request = $this->getRequest();
        $this->assertInstanceOf(HttpRequest::class, $request);
        $request->setMethod('GET');
        $request->setRequestUri('/');
        if ($ajax) {
            $request->getHeaders()->addHeaderLine('X-Requested-With', 'XMLHttpRequest');
            $this->assertTrue($request->isAjax());
        }

        // A cache hit returns a different response instance than AbstractController::getResponse().
        $response = $this->_objectManager->create(Http::class)->launch();
        $this->assertInstanceOf(HttpResponse::class, $response);
        $this->assertSame(200, $response->getHttpResponseCode());

        return $response;
    }

    private function getHeaderValue(HttpResponse $response, string $name): string
    {
        $header = $response->getHeader($name);

        return $header instanceof HeaderInterface ? (string)$header->getFieldValue() : '';
    }

    private function assertPreloadTagsAppearOnce(HttpResponse $response): void
    {
        preg_match_all('#<link rel="preload"[^>]+>#', (string)$response->getBody(), $matches);
        $tags = $matches[0];
        $this->assertCount(count(array_unique($tags)), $tags, 'Duplicate preload tags found.');
        foreach ((new LinkDataProvider())->getLinks() as [, $uri]) {
            $assetTags = array_filter($tags, static fn (string $tag): bool => str_contains($tag, '/' . $uri . '"'));
            $this->assertCount(1, $assetTags, 'Expected one preload tag for ' . $uri);
        }
    }
}
