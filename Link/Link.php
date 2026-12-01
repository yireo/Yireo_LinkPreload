<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Link;

class Link
{
    /**
     * @var string
     */
    private $url;

    /**
     * @var string
     */
    private $type;

    /**
     * @var string
     */
    private $originalHtml;

    /**
     * @var string
     */
    private $integrity;

    /**
     * @var string
     */
    private $crossorigin;

    /**
     * @var string
     */
    private $media;

    /**
     * Link constructor.
     * @param string $url
     * @param string $type
     * @param string $originalHtml
     * @param string $integrity
     * @param string $crossorigin
     * @param string $media
     */
    public function __construct(
        string $url,
        string $type,
        string $originalHtml,
        string $integrity = '',
        string $crossorigin = '',
        string $media = ''
    ) {
        $this->url = $url;
        $this->type = $type;
        $this->originalHtml = $originalHtml;
        $this->integrity = $integrity;
        $this->crossorigin = $crossorigin === '' && $type === 'font' ? 'anonymous' : $crossorigin;
        $this->media = $media;
    }

    /**
     * @return string
     */
    public function getUrl(): string
    {
        return $this->url;
    }

    /**
     * @return string
     */
    public function getType(): string
    {
        return $this->type;
    }

    /**
     * @return string
     */
    public function getOriginalHtml(): string
    {
        return $this->originalHtml;
    }

    /**
     * @return string
     */
    public function getIntegrity(): string
    {
        return $this->integrity;
    }

    /**
     * @return string
     */
    public function getCrossorigin(): string
    {
        return $this->crossorigin;
    }

    /**
     * @return string
     */
    public function getMedia(): string
    {
        return $this->media;
    }

    /**
     * @return string
     */
    public function getHeader(): string
    {
        $url = str_replace([',', ';'], ['%2C', '%3B'], $this->getUrl());
        $header = '<'.$url.'>; rel="preload"; as="'.$this->getType().'"';
        if ($this->getCrossorigin() !== '') {
            $header .= '; crossorigin="'.$this->getCrossorigin().'"';
        }

        if ($this->getMedia() !== '') {
            $header .= '; media="'.$this->getMedia().'"';
        }

        return $header;
    }
}
