<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Link;

use Composer\InstalledVersions;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Asset\Repository;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\LayoutInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DomCrawler\Crawler;
use Yireo\LinkPreload\Config\Config;
use Yireo\LinkPreload\Plugin\LayoutPlugin;

class LinkParser
{
    public const MARKER_HEADER = 'X-Yireo-LinkPreload';

    private const MAX_BODY_SIZE = 2097152;

    private const MAX_MEDIA_LENGTH = 256;

    private const TYPE_PRIORITIES = [
        'style' => 1,
        'script' => 2,
        'image' => 3,
    ];

    /**
     * @var Config
     */
    private $config;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var LayoutInterface
     */
    private $layout;

    /**
     * @var Repository
     */
    private $assetRepository;

    /**
     * @var LayoutPlugin
     */
    private $layoutPlugin;

    /**
     * @var HttpRequest
     */
    private $request;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var Link[]
     */
    private $links = [];

    /**
     * @param Config $config
     * @param StoreManagerInterface $storeManager
     * @param LayoutInterface $layout
     * @param Repository $assetRepository
     * @param LayoutPlugin $layoutPlugin
     * @param HttpRequest $request
     * @param LoggerInterface $logger
     */
    public function __construct(
        Config $config,
        StoreManagerInterface $storeManager,
        LayoutInterface $layout,
        Repository $assetRepository,
        LayoutPlugin $layoutPlugin,
        HttpRequest $request,
        LoggerInterface $logger
    ) {
        $this->config = $config;
        $this->storeManager = $storeManager;
        $this->layout = $layout;
        $this->assetRepository = $assetRepository;
        $this->layoutPlugin = $layoutPlugin;
        $this->request = $request;
        $this->logger = $logger;
    }

    /**
     * Intercept the sendResponse call
     *
     * @param HttpResponse $response
     * @param LayoutInterface|null $layout
     *
     * @throws NoSuchEntityException
     */
    public function parse(HttpResponse $response, ?LayoutInterface $layout = null)
    {
        $this->reset();
        $this->addLinkHeadersFromResponse($response);
        $this->addLinkHeadersFromLayout($layout ?? $this->layout);
        $count = $this->processHeaders($response);
        $response->setHeader(self::MARKER_HEADER, (string)$count, true);
        $this->processBody($response);
        $this->reset();
    }

    /**
     * Add the Link header and return the number of entries that were added
     *
     * @param HttpResponse $response
     * @return int
     */
    private function processHeaders(HttpResponse $response): int
    {
        if (empty($this->links)) {
            return 0;
        }

        $maxLinks = $this->config->getMaxLinks();
        $maxLength = $this->config->getMaxHeaderLength();
        $existingValue = implode(', ', $this->getExistingLinkHeaderValues($response));
        $entries = [];
        $count = (int)preg_match_all('/<[^>]*>/', $existingValue);
        $length = strlen($existingValue);
        $dropped = 0;
        $limit = '';

        foreach ($this->getPrioritizedLinks() as $link) {
            $entry = $link->getHeader();
            if ($existingValue !== '' && str_contains($existingValue, strstr($entry, '>', true).'>')) {
                continue;
            }

            if ($limit === '' && $maxLinks > 0 && $count >= $maxLinks) {
                $limit = 'max_links='.$maxLinks;
            }

            $newLength = $length + strlen($entry) + ($length === 0 ? 0 : 2);
            if ($limit === '' && $maxLength > 0 && $newLength > $maxLength) {
                $limit = 'max_header_length='.$maxLength;
            }

            if ($limit !== '') {
                $dropped++;
                continue;
            }

            $entries[] = $entry;
            $count++;
            $length = $newLength;
        }

        $this->logDroppedLinks($dropped, $limit, $length);

        if (empty($entries)) {
            return 0;
        }

        $addedCount = count($entries);
        if ($existingValue !== '') {
            array_unshift($entries, $existingValue);
        }

        $response->setHeader('Link', implode(', ', $entries), true);

        return $addedCount;
    }

    /**
     * @param int $dropped
     * @param string $limit
     * @param int $length
     */
    private function logDroppedLinks(int $dropped, string $limit, int $length)
    {
        if ($dropped === 0 || !$this->config->logDroppedLinks()) {
            return;
        }

        $path = (string)strtok((string)$this->request->getRequestUri(), '?#');
        $path = (string)preg_replace('/[\x00-\x1F\x7F]/', '', $path);
        $this->logger->info(sprintf(
            'Yireo_LinkPreload: %d link(s) dropped from Link header (limit: %s, header length: %d, path: %s)',
            $dropped,
            $limit,
            $length,
            substr($path, 0, 255)
        ));
    }

    /**
     * @param HttpResponse $response
     * @return string[]
     */
    private function getExistingLinkHeaderValues(HttpResponse $response): array
    {
        $header = $response->getHeader('Link');
        if (!$header) {
            return [];
        }

        $headers = $header instanceof \ArrayIterator ? iterator_to_array($header) : [$header];
        $values = [];
        foreach ($headers as $existingHeader) {
            $value = trim((string)$existingHeader->getFieldValue(), " \f\n\r\t\v\0");
            if ($value !== '') {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * @return Link[]
     */
    private function getPrioritizedLinks(): array
    {
        $links = array_values($this->links);
        usort($links, function (Link $a, Link $b) {
            return $this->getPriority($a) <=> $this->getPriority($b);
        });

        return $links;
    }

    /**
     * @param Link $link
     * @return int
     */
    private function getPriority(Link $link): int
    {
        if ($link->getOriginalHtml() === '') {
            return 0;
        }

        return self::TYPE_PRIORITIES[$link->getType()] ?? 4;
    }

    /**
     * @param HttpResponse $response
     */
    private function processBody(HttpResponse $response)
    {
        if (empty($this->links)) {
            return;
        }

        $body = $response->getBody();
        $newTags = [];

        foreach ($this->links as $link) {
            $originalTag = $link->getOriginalHtml();
            if (strstr($originalTag, 'rel="preload"')) {
                continue;
            }

            $createTag = '<link rel="preload" as="'.$link->getType().'"';
            $createTag .= ' href="'.htmlspecialchars($link->getUrl(), ENT_QUOTES).'"';
            if ($link->getIntegrity() !== '') {
                $createTag .= ' integrity="'.htmlspecialchars($link->getIntegrity(), ENT_QUOTES).'"';
            }

            if ($link->getCrossorigin() !== '') {
                $createTag .= ' crossorigin="'.$link->getCrossorigin().'"';
            }

            if ($link->getMedia() !== '') {
                $createTag .= ' media="'.htmlspecialchars($link->getMedia(), ENT_QUOTES).'"';
            }

            $createTag .= ' />';

            $newTags[] = $createTag;
        }

        if (empty($newTags)) {
            return;
        }

        $body = (string)$body;
        $position = $this->getInsertPosition($body);
        if ($position === null) {
            return;
        }

        $response->setBody(substr_replace($body, "\n".implode("\n", $newTags), $position, 0));
    }

    /**
     * Find the position within the HTML head where to insert new tags
     *
     * @param string $body
     * @return int|null
     */
    private function getInsertPosition(string $body): ?int
    {
        $headEnd = stripos($body, '</head>');
        if ($headEnd === false) {
            return null;
        }

        $titleEnd = stripos($body, '</title>');
        if ($titleEnd !== false && $titleEnd < $headEnd) {
            return $titleEnd + strlen('</title>');
        }

        if (preg_match('/<head(\s[^>]*)?>/i', $body, $matches, PREG_OFFSET_CAPTURE)
            && $matches[0][1] < $headEnd) {
            return $matches[0][1] + strlen($matches[0][0]);
        }

        return null;
    }

    /**
     * Reset the links again
     */
    private function reset()
    {
        $this->links = [];
    }

    /**
     * Add Link header to the response, based on the content
     *
     * @param HttpResponse $response
     *
     * @throws NoSuchEntityException
     */
    private function addLinkHeadersFromResponse(HttpResponse $response)
    {
        $content = (string)$response->getContent();
        if (strlen($content) > self::MAX_BODY_SIZE) {
            return;
        }

        try {
            $crawler = new Crawler($content, useHtml5Parser: $this->useHtml5Parser());
        } catch (\Throwable $e) {
            return;
        }

        if (!$this->config->isCriticalEnabled()) {
            $this->addStylesheetsAsLinkHeader($crawler->filter('link[rel="stylesheet"]'));
        }

        $this->addScriptsAsLinkHeader($crawler->filter('script[type="text/javascript"][src]'));

        if ($this->config->skipImages() === false) {
            $this->addImagesAsLinkHeader($crawler->filter('img[src]'));
        }
    }

    /**
     * @return bool
     */
    private function useHtml5Parser(): bool
    {
        if (PHP_VERSION_ID < 80400) {
            return false;
        }

        try {
            $version = InstalledVersions::getVersion('symfony/dom-crawler');
        } catch (\OutOfBoundsException $e) {
            return false;
        }

        return $version !== null && version_compare($version, '7.4', '>=');
    }

    /**
     * @param Crawler $crawler
     * @throws NoSuchEntityException
     */
    private function addStylesheetsAsLinkHeader(Crawler $crawler)
    {
        $crawler->each(function (Crawler $crawler) {
            $priority = $crawler->extract(['fetchpriority'])[0];
            if ($priority && $priority != 'high') {
                return;
            }

            [$link, $media] = $crawler->extract(['href', 'media'])[0];
            $media = $this->prepareMedia((string)$media);
            if ($media === null) {
                return;
            }

            $this->addLink($link, $link, 'style', $crawler->outerHtml(), '', '', $media);
        });
    }

    /**
     * Return the media query to add to the preload, an empty string for none, or null to skip the stylesheet
     *
     * @param string $media
     * @return string|null
     */
    private function prepareMedia(string $media): ?string
    {
        $media = trim((string)preg_replace('/[\t\n\f\r ]+/', ' ', $media), ' ');
        $normalized = strtolower($media);
        if ($normalized === 'print') {
            return null;
        }

        if (in_array($normalized, ['', 'all', 'screen'], true)) {
            return '';
        }

        if (strlen($media) > self::MAX_MEDIA_LENGTH || preg_match('/[\x00-\x1F\x7F-\xFF"\\\\;]/', $media)) {
            return '';
        }

        return $media;
    }

    /**
     * @param Crawler $crawler
     * @throws NoSuchEntityException
     */
    private function addScriptsAsLinkHeader(Crawler $crawler)
    {
        $crawler->each(function (Crawler $crawler) {
            $node = $crawler->getNode(0);
            if ($node instanceof \DOMElement && ($node->hasAttribute('defer') || $node->hasAttribute('async'))) {
                return;
            }

            [$link, $integrity] = $crawler->extract(['src', 'integrity'])[0];
            $integrity = (string)$integrity;
            $crossorigin = $this->getCrossorigin($crawler, $integrity !== '');
            $this->addLink($link, $link, 'script', $crawler->outerHtml(), $integrity, $crossorigin);
        });
    }

    /**
     * Return the CORS mode of the element, limited to the values allowed for a preload
     *
     * @param Crawler $crawler
     * @param bool $required
     * @return string
     */
    private function getCrossorigin(Crawler $crawler, bool $required): string
    {
        $node = $crawler->getNode(0);
        if (!$node instanceof \DOMElement || !$node->hasAttribute('crossorigin')) {
            return $required ? 'anonymous' : '';
        }

        if (strtolower(trim($node->getAttribute('crossorigin'), " \f\n\r\t\v\0")) === 'use-credentials') {
            return 'use-credentials';
        }

        return 'anonymous';
    }

    /**
     * @param Crawler $crawler
     * @throws NoSuchEntityException
     */
    private function addImagesAsLinkHeader(Crawler $crawler)
    {
        $crawler->each(function (Crawler $crawler) {
            $loadType = $crawler->extract(['loading']);
            if (empty($loadType) || $loadType[0] !== "lazy") {
                $link =$crawler->extract(['src'])[0];
                $this->addLink($link, $link, 'image', $crawler->outerHtml());
            }
        });
    }

    /**
     * Construct link according to W3 specs, see https://www.w3.org/TR/preload/
     *
     * @param string $link
     * @param string $type
     * @param string $originalTag
     * @param string $integrity
     * @param string $crossorigin
     * @param string $media
     * @throws NoSuchEntityException
     */
    private function addLink(
        string $id,
        ?string $link,
        string $type,
        string $originalTag,
        string $integrity = '',
        string $crossorigin = '',
        string $media = ''
    ) {
        if ($link === null) {
            $this->removeLinks($id);
            return;
        }

        $link = $this->prepareLink($link);
        if ($link === '') {
            return;
        }

        foreach ($this->links as $key => $existingLink) {
            if ($key === $id || $existingLink->getUrl() !== $link) {
                continue;
            }

            if ($originalTag !== '') {
                return;
            }

            unset($this->links[$key]);
        }

        $this->links[$id] = new Link($link, $type, $originalTag, $integrity, $crossorigin, $media);
    }

    /**
     * Remove links by ID or by the end of their URL
     *
     * @param string $id
     */
    private function removeLinks(string $id)
    {
        if ($id === '') {
            return;
        }

        unset($this->links[$id]);
        foreach ($this->links as $key => $existingLink) {
            if (str_ends_with($existingLink->getUrl(), $id)) {
                unset($this->links[$key]);
            }
        }
    }

    /**
     * @param LayoutInterface $layout
     * @throws NoSuchEntityException
     */
    private function addLinkHeadersFromLayout(LayoutInterface $layout)
    {
        if ($this->layoutPlugin->isBuildPending($layout)) {
            return;
        }

        $block = $layout->getBlock('link-preload');
        if (false === $block instanceof AbstractBlock) {
            return;
        }

        $types = [
            'scripts' => 'script',
            'fonts' => 'font',
            'images' => 'image',
            'styles' => 'style',
        ];

        foreach ($types as $argumentName => $linkType) {
            $links = (array)$block->getData($argumentName);
            if (!empty($links)) {
                foreach ($links as $linkId => $link) {
                    if ($link === false) {
                        $this->addLink($linkId, null, $linkType, '');
                        continue;
                    }

                    $link = $this->assetRepository->getUrlWithParams($link, []);
                    $this->addLink($linkId, $link, $linkType, '');
                }
            }
        }
    }

    /**
     * Prepare and check the link
     *
     * @param string $link
     *
     * @return string
     * @throws NoSuchEntityException
     */
    private function prepareLink(string $link): string
    {
        if (empty($link) || preg_match('/[\x00-\x20\x7F<>"\']/', $link)) {
            return '';
        }

        $link = (string)preg_replace_callback('/[\x80-\xFF]/', function (array $matches) {
            return rawurlencode($matches[0]);
        }, $link);

        /** @var Store $store */
        $store = $this->storeManager->getStore();
        $baseUrl = $store->getBaseUrl();

        if ($link[0] === '/') {
            return $link;
        }

        $scheme = parse_url($link, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https'])) {
            return '';
        }

        if (str_starts_with($link, $baseUrl)) {
            $basePath = rtrim((string)parse_url($baseUrl, PHP_URL_PATH), '/');
            $link = $basePath.'/'.ltrim(substr($link, strlen($baseUrl)), '/');
        }

        return $link;
    }
}
