<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Link;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Yireo\LinkPreload\Config\Config;

/**
 * Check whether Link headers can be added to a response
 */
class ResponseChecker
{
    /**
     * @param Config $config
     * @param HttpRequest $request
     */
    public function __construct(
        private readonly Config $config,
        private readonly HttpRequest $request
    ) {
    }

    /**
     * @param HttpResponse $response
     * @return bool
     */
    public function canAddLinks(HttpResponse $response): bool
    {
        if (false === $this->config->enabled()) {
            return false;
        }

        if ($response->isRedirect()) {
            return false;
        }

        if ($this->request->isAjax()) {
            return false;
        }

        $content = $response->getContent();
        if ($content === false) {
            return false;
        }

        if (false === $this->isHtmlContentType($response)) {
            return false;
        }

        return $this->isHtmlDocument((string)$content);
    }

    /**
     * @param HttpResponse $response
     * @return bool
     */
    private function isHtmlContentType(HttpResponse $response): bool
    {
        $header = $response->getHeader('Content-Type');
        if (!$header) {
            return true;
        }

        $contentType = $header instanceof \ArrayIterator ? $header->current() : $header;
        $value = strtolower(trim((string)$contentType->getFieldValue(), " \f\n\r\t\v\0"));

        return $value === '' || str_starts_with($value, 'text/html');
    }

    /**
     * @param string $content
     * @return bool
     */
    private function isHtmlDocument(string $content): bool
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        $content = ltrim($content, " \f\n\r\t\v\0");

        return 0 === stripos($content, '<!doctype html');
    }
}
