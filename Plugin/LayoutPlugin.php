<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Plugin;

use Magento\Framework\View\LayoutInterface;
use WeakMap;

class LayoutPlugin
{
    /**
     * @var WeakMap<LayoutInterface, bool>
     */
    private WeakMap $pendingBuilds;

    public function __construct()
    {
        $this->pendingBuilds = new WeakMap();
    }

    /**
     * @param LayoutInterface $subject
     * @param mixed $result
     * @return mixed
     */
    public function afterSetBuilder(LayoutInterface $subject, mixed $result): mixed
    {
        $this->pendingBuilds[$subject] = true;
        return $result;
    }

    /**
     * @param LayoutInterface $subject
     * @param mixed $result
     * @return mixed
     */
    public function afterGenerateElements(LayoutInterface $subject, mixed $result): mixed
    {
        unset($this->pendingBuilds[$subject]);
        return $result;
    }

    /**
     * @param LayoutInterface $layout
     * @return bool
     */
    public function isBuildPending(LayoutInterface $layout): bool
    {
        return isset($this->pendingBuilds[$layout]);
    }
}
