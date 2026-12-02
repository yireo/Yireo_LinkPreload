<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Plugin;

use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Psr\Log\LoggerInterface;
use Yireo\LinkPreload\Config\Config;
use Yireo\LinkPreload\Link\LinkParser;
use Yireo\LinkPreload\Link\ResponseChecker;

/**
 * Plugin to add a Link header for each static asset
 */
class ResponsePlugin
{
    /**
     * @var Config
     */
    private $config;

    /**
     * @var HttpRequest
     */
    private $request;

    /**
     * @var CookieManagerInterface
     */
    private $cookieManager;

    /**
     * @var ResponseChecker
     */
    private $responseChecker;

    /**
     * @var LinkParser
     */
    private $linkParser;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param Config $config
     * @param HttpRequest $request
     * @param CookieManagerInterface $cookieManager
     * @param ResponseChecker $responseChecker
     * @param LinkParser $linkParser
     * @param LoggerInterface $logger
     */
    public function __construct(
        Config $config,
        HttpRequest $request,
        CookieManagerInterface $cookieManager,
        ResponseChecker $responseChecker,
        LinkParser $linkParser,
        LoggerInterface $logger
    ) {
        $this->config = $config;
        $this->request = $request;
        $this->cookieManager = $cookieManager;
        $this->responseChecker = $responseChecker;
        $this->linkParser = $linkParser;
        $this->logger = $logger;
    }

    /**
     * Intercept the sendResponse call
     *
     * @param ResponseInterface $response
     *
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function beforeSendResponse(ResponseInterface $response)
    {
        if (!$response instanceof HttpResponse) {
            return;
        }

        $markerHeader = $response->getHeader(LinkParser::MARKER_HEADER);
        if ($markerHeader) {
            $this->processMarker($response, $markerHeader);
            return;
        }

        if (!$this->shouldAddLinkHeader($response)) {
            return;
        }

        try {
            $this->linkParser->parse($response);
        } catch (\Throwable $exception) {
            $this->logger->error('Yireo_LinkPreload: '.$exception->getMessage(), ['exception' => $exception]);
        }

        $response->clearHeader(LinkParser::MARKER_HEADER);
    }

    /**
     * Handle a response that already received its links while rendering the layout (possibly from the FPC)
     *
     * @param HttpResponse $response
     * @param mixed $markerHeader
     */
    private function processMarker(HttpResponse $response, mixed $markerHeader)
    {
        $header = $markerHeader instanceof \ArrayIterator ? $markerHeader->current() : $markerHeader;
        $value = trim((string)$header->getFieldValue(), " \f\n\r\t\v\0");
        $count = ctype_digit($value) ? (int)$value : 0;

        $response->clearHeader(LinkParser::MARKER_HEADER);

        if ($count > 0 && $this->config->enabled() && $this->hasCookie()) {
            $this->removeAddedLinks($response, $count);
        }
    }

    /**
     * Remove the last entries of the Link header, which were added by this module
     *
     * @param HttpResponse $response
     * @param int $count
     */
    private function removeAddedLinks(HttpResponse $response, int $count)
    {
        $entries = $this->splitLinkHeader(implode(', ', $this->getLinkHeaderValues($response)));
        if (empty($entries)) {
            return;
        }

        $entries = array_slice($entries, 0, max(0, count($entries) - $count));
        $response->clearHeader('Link');
        if (!empty($entries)) {
            $response->setHeader('Link', implode(', ', $entries), true);
        }
    }

    /**
     * @param HttpResponse $response
     * @return string[]
     */
    private function getLinkHeaderValues(HttpResponse $response): array
    {
        $header = $response->getHeader('Link');
        if (!$header) {
            return [];
        }

        $headers = $header instanceof \ArrayIterator ? iterator_to_array($header) : [$header];
        $values = [];
        foreach ($headers as $linkHeader) {
            $values[] = (string)$linkHeader->getFieldValue();
        }

        return $values;
    }

    /**
     * Split a Link header value into its entries, ignoring commas within quotes and URLs
     *
     * @param string $value
     * @return string[]
     */
    private function splitLinkHeader(string $value): array
    {
        preg_match_all('/(?:<[^>]*>|"(?:[^"\\\\]|\\\\.)*"|[^,"<]|["<])+/', $value, $matches);

        $entries = [];
        foreach ($matches[0] as $entry) {
            $entry = trim($entry, " \f\n\r\t\v\0");
            if ($entry !== '') {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Check if the headers needs to be sent.
     *
     * @param HttpResponse $response
     *
     * @return bool
     */
    private function shouldAddLinkHeader(HttpResponse $response)
    {
        if ($this->request->isAjax()) {
            return false;
        }

        if (false === $this->responseChecker->canAddLinks($response)) {
            return false;
        }

        return !$this->hasCookie();
    }

    /**
     * @return bool
     */
    private function hasCookie(): bool
    {
        if (!$this->config->useCookie()) {
            return false;
        }

        return (int)$this->cookieManager->getCookie('linkpreload') === 1;
    }
}
