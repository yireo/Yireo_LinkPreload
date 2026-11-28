<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Integration;

use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Interception\PluginList\PluginList;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Yireo\LinkPreload\Plugin\ResponsePlugin;

class PluginTest extends TestCase
{
    /**
     * @magentoAppArea frontend
     */
    public function testPluginIsRegisteredInFrontend()
    {
        $plugins = $this->getPlugins();

        $this->assertArrayHasKey('linkpreload-response', $plugins);
        $this->assertSame(ResponsePlugin::class, $plugins['linkpreload-response']['instance']);
    }

    /**
     * @magentoAppArea adminhtml
     */
    public function testPluginIsNotRegisteredInAdminhtml()
    {
        $this->assertArrayNotHasKey('linkpreload-response', $this->getPlugins());
    }

    private function getPlugins(): array
    {
        $pluginList = Bootstrap::getObjectManager()->create(PluginList::class);

        return (array)$pluginList->get(ResponseInterface::class, []);
    }
}
