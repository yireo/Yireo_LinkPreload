<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Integration;

use Magento\Framework\App\Response\Http;
use Magento\TestFramework\TestCase\AbstractBackendController;

class AdminTest extends AbstractBackendController
{
    /**
     * @magentoAppArea adminhtml
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     */
    public function testAdminResponseHasNoLinkHeader()
    {
        $this->dispatch('backend/admin/dashboard/index');

        /** @var Http $response */
        $response = $this->getResponse();
        $this->assertNotEmpty((string)$response->getBody());
        $this->assertFalse($response->getHeader('Link'));
        $this->assertStringNotContainsString('<link rel="preload" as="script"', (string)$response->getBody());
    }
}
