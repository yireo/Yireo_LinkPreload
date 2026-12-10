<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Test\Integration;

use Magento\Framework\App\Response\Http;

class BodyTest extends AbstractTestCase
{
    /**
     * @magentoAppArea frontend
     * @magentoAdminConfigFixture system/yireo_linkpreload/enabled 1
     * @magentoConfigFixture current_store system/yireo_linkpreload/enabled 1
     */
    public function testIfLinkHeadersExistsWhenModuleIsEnabled()
    {
        $this->assertEnabledValue(1);
        $this->dispatch('/');
        /** @var Http $response */
        $response = $this->getResponse();
        $body = (string)$response->getBody();
        foreach ((new LinkDataProvider())->getLinks() as $link) {
            $this->assertBodyContainsLink($link[0], $link[1], $body);
        }

        $this->assertMatchesRegularExpression(
            '#<link rel="preload" as="style" href="[^"]*css/styles-l\.css" media="screen and \(min-width: 768px\)" />#',
            $body
        );
        $this->assertDoesNotMatchRegularExpression('#<link rel="preload"[^>]*css/print\.css#', $body);
    }

    private function assertBodyContainsLink(string $type, string $uri, string $body)
    {
        preg_match_all('#<link(.*)rel="preload"(.*)>#', $body, $matches);

        $foundUri = false;
        foreach ($matches[0] as $match) {
            if (strstr($match, $uri)) {
                $foundUri = true;
            }
        }

        $this->assertTrue($foundUri, 'URI "'.$uri.'" not found in body: '.$body);
    }
}
