<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Integration;

use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Yireo\LinkPreload\Config\Config;

class ConfigTest extends TestCase
{
    public function testDefaultValues()
    {
        $config = Bootstrap::getObjectManager()->get(Config::class);

        $this->assertTrue($config->enabled());
        $this->assertFalse($config->useCookie());
        $this->assertTrue($config->skipImages());
        $this->assertSame(30, $config->getMaxLinks());
        $this->assertSame(4096, $config->getMaxHeaderLength());
        $this->assertFalse($config->logDroppedLinks());
    }

    /**
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 0
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 0
     * @magentoAdminConfigFixture system/yireo_linkpreload/use_cookie 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/use_cookie 1
     * @magentoAdminConfigFixture system/yireo_linkpreload/max_links 5
     * @magentoConfigFixture current_store system/yireo_linkpreload/max_links 5
     * @magentoAdminConfigFixture system/yireo_linkpreload/max_header_length 100
     * @magentoConfigFixture current_store system/yireo_linkpreload/max_header_length 100
     * @magentoAdminConfigFixture system/yireo_linkpreload/log_dropped_links 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/log_dropped_links 1
     * @magentoAdminConfigFixture dev/css/use_css_critical_path 1
     * @magentoConfigFixture current_store dev/css/use_css_critical_path 1
     */
    public function testConfiguredValues()
    {
        $config = Bootstrap::getObjectManager()->get(Config::class);

        $this->assertFalse($config->enabled());
        $this->assertTrue($config->useCookie());
        $this->assertTrue($config->isCriticalEnabled());
        $this->assertSame(5, $config->getMaxLinks());
        $this->assertSame(100, $config->getMaxHeaderLength());
        $this->assertTrue($config->logDroppedLinks());
    }
}
