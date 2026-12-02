<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Integration;

use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Interception\DefinitionInterface;
use Magento\Framework\Interception\PluginList\PluginList;
use Magento\Framework\View\Layout;
use Magento\Framework\View\Result\Layout as LayoutResult;
use Magento\Framework\View\Result\Page;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Yireo\LinkPreload\Plugin\LayoutPlugin;
use Yireo\LinkPreload\Plugin\LayoutResultPlugin;
use Yireo\LinkPreload\Plugin\ResponsePlugin;

class PluginTest extends TestCase
{
    /**
     * @magentoAppArea frontend
     */
    public function testPluginIsRegisteredInFrontend(): void
    {
        $pluginList = $this->getPluginList();
        $plugins = (array)$pluginList->get(ResponseInterface::class, []);

        $this->assertArrayHasKey('linkpreload-response', $plugins);
        $this->assertSame(ResponsePlugin::class, $plugins['linkpreload-response']['instance']);

        $layoutPlugins = (array)$pluginList->get(Layout::class, []);
        $this->assertArrayHasKey('linkpreload-layout', $layoutPlugins);
        $this->assertSame(LayoutPlugin::class, $layoutPlugins['linkpreload-layout']['instance']);
        $layoutPlugins = (array)$pluginList->get(LayoutResult::class, []);
        $this->assertArrayHasKey('linkpreload-layout-result', $layoutPlugins);
        $layoutPlugin = $layoutPlugins['linkpreload-layout-result'];
        $this->assertSame(LayoutResultPlugin::class, $layoutPlugin['instance']);
        $this->assertLessThan(0, (int)$layoutPlugin['sortOrder']);
    }

    /**
     * @magentoAppArea frontend
     */
    public function testLayoutPluginRunsBeforeBuiltInPageCacheSavesThePage(): void
    {
        $pluginList = $this->getPluginList();
        $afterPlugins = [];
        $code = '__self';
        while ($code !== null) {
            $plugins = $pluginList->getNext(Page::class, 'renderResult', $code);
            $afterPlugins = array_merge($plugins[DefinitionInterface::LISTENER_AFTER] ?? [], $afterPlugins);
            $code = $plugins[DefinitionInterface::LISTENER_AROUND] ?? null;
        }

        $layoutPosition = array_search('linkpreload-layout-result', $afterPlugins, true);
        $cachePosition = array_search('result-builtin-cache', $afterPlugins, true);
        $this->assertNotFalse($layoutPosition);
        $this->assertNotFalse($cachePosition);
        $this->assertLessThan($cachePosition, $layoutPosition);
    }

    /**
     * @magentoAppArea adminhtml
     */
    public function testPluginIsNotRegisteredInAdminhtml(): void
    {
        $pluginList = $this->getPluginList();
        $this->assertArrayNotHasKey('linkpreload-response', (array)$pluginList->get(ResponseInterface::class, []));
        $this->assertArrayNotHasKey('linkpreload-layout', (array)$pluginList->get(Layout::class, []));
        $this->assertArrayNotHasKey('linkpreload-layout-result', (array)$pluginList->get(LayoutResult::class, []));
    }

    private function getPluginList(): PluginList
    {
        return Bootstrap::getObjectManager()->create(PluginList::class);
    }
}
