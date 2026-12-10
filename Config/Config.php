<?php declare(strict_types=1);

namespace Yireo\LinkPreload\Config;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Store\Model\ScopeInterface;

/***
 * Class Config
 * @package Yireo\LinkPreload\Config
 */
class Config
{
    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;
    /**
     * @var ModuleListInterface
     */
    private $moduleList;

    /**
     * Config constructor.
     * @param ScopeConfigInterface $scopeConfig
     * @param ModuleListInterface $moduleList
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        ModuleListInterface $moduleList
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->moduleList = $moduleList;
    }

    /**
     * @return bool
     */
    public function enabled(): bool
    {
        return (bool)$this->scopeConfig->getValue('system/yireo_linkpreload/enabled', ScopeInterface::SCOPE_STORE);
    }

    /**
     * @return bool
     */
    public function useCookie(): bool
    {
        return (bool)$this->scopeConfig->getValue('system/yireo_linkpreload/use_cookie', ScopeInterface::SCOPE_STORE);
    }

    /**
     * @return bool
     */
    public function skipImages(): bool
    {
        if ($this->isModuleEnabled('Yireo_Webp2')) {
            return true;
        }

        return (bool)$this->scopeConfig->getValue('system/yireo_linkpreload/skip_images', ScopeInterface::SCOPE_STORE);
    }

    /**
     * @param string $module
     * @return bool
     */
    private function isModuleEnabled(string $module): bool
    {
        return (bool)$this->moduleList->has($module);
    }
    
    /**
     * @return bool
     */
    public function isCriticalEnabled(): bool
    {
        return (bool)$this->scopeConfig->getValue('dev/css/use_css_critical_path', ScopeInterface::SCOPE_STORE);
    }

    /**
     * @return int
     */
    public function getMaxLinks(): int
    {
        return max(0, (int)$this->scopeConfig->getValue(
            'system/yireo_linkpreload/max_links',
            ScopeInterface::SCOPE_STORE
        ));
    }

    /**
     * @return int
     */
    public function getMaxHeaderLength(): int
    {
        return max(0, (int)$this->scopeConfig->getValue(
            'system/yireo_linkpreload/max_header_length',
            ScopeInterface::SCOPE_STORE
        ));
    }

    /**
     * @return bool
     */
    public function logDroppedLinks(): bool
    {
        return (bool)$this->scopeConfig->getValue(
            'system/yireo_linkpreload/log_dropped_links',
            ScopeInterface::SCOPE_STORE
        );
    }
}
