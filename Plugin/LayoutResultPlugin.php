<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Plugin;

use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\View\Result\Layout;
use Psr\Log\LoggerInterface;
use Yireo\LinkPreload\Link\LinkParser;
use Yireo\LinkPreload\Link\ResponseChecker;

/**
 * Plugin to add the Link header and preload tags before the page is saved into the Full Page Cache
 */
class LayoutResultPlugin
{
    /**
     * @param ResponseChecker $responseChecker
     * @param LinkParser $linkParser
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResponseChecker $responseChecker,
        private readonly LinkParser $linkParser,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Add the links once the layout result has been rendered into the response
     *
     * @param Layout $subject
     * @param mixed $result
     * @param ResponseInterface $response
     * @return mixed
     */
    public function afterRenderResult(Layout $subject, mixed $result, ResponseInterface $response): mixed
    {
        if (!$response instanceof HttpResponse) {
            return $result;
        }

        if (!$this->responseChecker->canAddLinks($response)) {
            return $result;
        }

        try {
            $this->linkParser->parse($response, $subject->getLayout());
        } catch (\Throwable $exception) {
            $this->logger->error('Yireo_LinkPreload: '.$exception->getMessage(), ['exception' => $exception]);
        }

        return $result;
    }
}
