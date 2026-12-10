<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Integration;

use Magento\Framework\App\Response\Http;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\LayoutInterface;
use Yireo\LinkPreload\Link\LinkParser;

class LayoutTest extends AbstractTestCase
{
    /**
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     */
    public function testLinkPreloadBlockContainsDefaultScripts()
    {
        $this->dispatch('/');

        $block = $this->getLayout()->getBlock('link-preload');
        $this->assertInstanceOf(AbstractBlock::class, $block, 'Block "link-preload" not found');
        $this->assertSame(
            ['jquery' => 'jquery.js', 'mage-dataPost' => 'mage/dataPost.js', 'mage-bootstrap' => 'mage/bootstrap.js'],
            $block->getData('scripts')
        );
    }

    /**
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/use_cookie 1
     */
    public function testCookieScriptIsAddedWhenCookieIsUsed()
    {
        $this->dispatch('/');

        $this->assertNotFalse($this->getLayout()->getBlock('linkpreload'));
        $this->assertStringContainsString('"linkpreload": {}', $this->getBody());
    }

    /**
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/use_cookie 0
     */
    public function testCookieScriptIsNotAddedWhenCookieIsNotUsed()
    {
        $this->dispatch('/');

        $this->assertFalse($this->getLayout()->getBlock('linkpreload'));
        $this->assertStringNotContainsString('"linkpreload": {}', $this->getBody());
    }

    /**
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/use_cookie 1
     */
    public function testHyvaHandleReplacesLumaScriptsAndCookieScript()
    {
        $layout = $this->loadHyvaLayout();

        $block = $layout->getBlock('link-preload');
        $this->assertInstanceOf(AbstractBlock::class, $block, 'Block "link-preload" not found');
        $this->assertSame(
            ['jquery' => false, 'mage-dataPost' => false, 'mage-bootstrap' => false],
            $block->getData('scripts')
        );
        $this->assertSame(['styles' => 'css/styles.css'], $block->getData('styles'));

        $this->assertFalse($layout->getBlock('linkpreload'));
        $cookieBlock = $layout->getBlock('linkpreload.hyva');
        $this->assertInstanceOf(AbstractBlock::class, $cookieBlock, 'Block "linkpreload.hyva" not found');
        $this->assertSame('before.body.end', $layout->getParentName('linkpreload.hyva'));
        $this->assertStringContainsString(
            "document.cookie = 'linkpreload=1; path=/; SameSite=Lax'",
            $cookieBlock->toHtml()
        );

        $response = $this->_objectManager->create(Http::class);
        $response->setBody('<!doctype html><html><head><title>T</title></head><body></body></html>');
        $this->_objectManager->get(LinkParser::class)->parse($response);

        $linkHeader = (string)$response->getHeader('Link')->getFieldValue();
        $this->assertStringContainsString('css/styles.css', $linkHeader);
        $this->assertStringNotContainsString('jquery.js', $linkHeader);
        $this->assertStringNotContainsString('mage/dataPost.js', $linkHeader);
        $this->assertStringNotContainsString('mage/bootstrap.js', $linkHeader);
    }

    /**
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/use_cookie 0
     */
    public function testHyvaCookieScriptIsNotAddedWhenCookieIsNotUsed()
    {
        $layout = $this->loadHyvaLayout();

        $this->assertFalse($layout->getBlock('linkpreload'));
        $this->assertFalse($layout->getBlock('linkpreload.hyva'));
    }

    private function loadHyvaLayout(): LayoutInterface
    {
        $layout = $this->getLayout();
        $layout->getUpdate()->load(['1column', 'default', 'hyva_default']);
        $layout->generateXml();
        $layout->generateElements();

        return $layout;
    }

    private function getLayout(): LayoutInterface
    {
        return $this->_objectManager->get(LayoutInterface::class);
    }

    private function getBody(): string
    {
        /** @var Http $response */
        $response = $this->getResponse();

        return (string)$response->getBody();
    }
}
