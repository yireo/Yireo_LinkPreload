<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Unit\Config;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\ModuleListInterface;
use PHPUnit\Framework\TestCase;
use Yireo\LinkPreload\Config\Config;

class ConfigTest extends TestCase
{
    public function testFlagsAreCastToBoolean()
    {
        $config = $this->getConfig([
            'system/yireo_linkpreload/enabled' => '1',
            'system/yireo_linkpreload/use_cookie' => '0',
            'system/yireo_linkpreload/skip_images' => '1',
            'dev/css/use_css_critical_path' => '1',
        ]);

        $this->assertTrue($config->enabled());
        $this->assertFalse($config->useCookie());
        $this->assertTrue($config->skipImages());
        $this->assertTrue($config->isCriticalEnabled());
    }

    public function testLogDroppedLinksIsCastToBoolean()
    {
        $this->assertTrue($this->getConfig(['system/yireo_linkpreload/log_dropped_links' => '1'])->logDroppedLinks());
        $this->assertFalse($this->getConfig(['system/yireo_linkpreload/log_dropped_links' => '0'])->logDroppedLinks());
    }

    public function testMissingValuesAreFalse()
    {
        $config = $this->getConfig([]);

        $this->assertFalse($config->enabled());
        $this->assertFalse($config->useCookie());
        $this->assertFalse($config->skipImages());
        $this->assertFalse($config->isCriticalEnabled());
        $this->assertFalse($config->logDroppedLinks());
        $this->assertSame(0, $config->getMaxLinks());
        $this->assertSame(0, $config->getMaxHeaderLength());
    }

    public function testSkipImagesIsForcedWhenWebp2IsInstalled()
    {
        $config = $this->getConfig(['system/yireo_linkpreload/skip_images' => '0'], ['Yireo_Webp2']);

        $this->assertTrue($config->skipImages());
    }

    public function testSkipImagesFollowsConfigurationWithoutWebp2()
    {
        $config = $this->getConfig(['system/yireo_linkpreload/skip_images' => '0'], ['Yireo_Other']);

        $this->assertFalse($config->skipImages());
    }

    public function testLimitsAreCastToInteger()
    {
        $config = $this->getConfig([
            'system/yireo_linkpreload/max_links' => '30',
            'system/yireo_linkpreload/max_header_length' => '4096',
        ]);

        $this->assertSame(30, $config->getMaxLinks());
        $this->assertSame(4096, $config->getMaxHeaderLength());
    }

    public function testNegativeLimitsBecomeZero()
    {
        $config = $this->getConfig([
            'system/yireo_linkpreload/max_links' => '-5',
            'system/yireo_linkpreload/max_header_length' => '-1',
        ]);

        $this->assertSame(0, $config->getMaxLinks());
        $this->assertSame(0, $config->getMaxHeaderLength());
    }

    private function getConfig(array $values, array $modules = []): Config
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            fn (string $path) => $values[$path] ?? null
        );

        $moduleList = $this->createStub(ModuleListInterface::class);
        $moduleList->method('has')->willReturnCallback(
            fn (string $module) => in_array($module, $modules, true)
        );

        return new Config($scopeConfig, $moduleList);
    }
}
