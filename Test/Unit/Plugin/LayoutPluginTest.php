<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Unit\Plugin;

use Magento\Framework\View\LayoutInterface;
use PHPUnit\Framework\TestCase;
use Yireo\LinkPreload\Plugin\LayoutPlugin;

class LayoutPluginTest extends TestCase
{
    public function testNewLayoutIsNotPending()
    {
        $this->assertFalse((new LayoutPlugin())->isBuildPending($this->createStub(LayoutInterface::class)));
    }

    public function testLayoutWithBuilderIsPending()
    {
        $plugin = new LayoutPlugin();
        $layout = $this->createStub(LayoutInterface::class);

        $this->assertSame('result', $plugin->afterSetBuilder($layout, 'result'));
        $this->assertTrue($plugin->isBuildPending($layout));
    }

    public function testGeneratedLayoutIsNotPending()
    {
        $plugin = new LayoutPlugin();
        $layout = $this->createStub(LayoutInterface::class);

        $plugin->afterSetBuilder($layout, null);
        $this->assertNull($plugin->afterGenerateElements($layout, null));
        $this->assertFalse($plugin->isBuildPending($layout));
    }

    public function testPendingStateIsPerLayout()
    {
        $plugin = new LayoutPlugin();
        $layout = $this->createStub(LayoutInterface::class);

        $plugin->afterSetBuilder($layout, null);
        $this->assertFalse($plugin->isBuildPending($this->createStub(LayoutInterface::class)));
    }
}
