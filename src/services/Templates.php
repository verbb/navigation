<?php
namespace verbb\navigation\services;

use verbb\navigation\Navigation;

use Craft;
use craft\elements\User;
use craft\helpers\UrlHelper;

use verbb\base\services\Templates as BaseTemplates;

use Throwable;

use Twig\TwigFunction;

class Templates extends BaseTemplates
{
    // Properties
    // =========================================================================

    public string $pluginClass = Navigation::class;
    public string|false|null $sandboxedAutoescape = false;

    private bool $_nodeTwigConfigured = false;


    // Public Methods
    // =========================================================================

    public function getSandboxedVariables(): array
    {
        return $this->getSiteTemplateVariables();
    }

    public function getDefaultSandboxedAllowedFilters(): array
    {
        return array_merge(parent::getDefaultSandboxedAllowedFilters(), ['url_encode']);
    }

    public function getDefaultSandboxedAllowedFunctions(): array
    {
        // Craft's URL builders only format URLs, so node values that build links with them keep working.
        return array_merge(parent::getDefaultSandboxedAllowedFunctions(), ['alias', 'siteUrl', 'url']);
    }

    public function getDefaultSandboxedAllowedMethods(): array
    {
        return [
            User::class => ['can', 'isInGroup'],
        ] + parent::getDefaultSandboxedAllowedMethods();
    }

    /**
     * Renders an author-entered node value in the sandbox. A value the sandbox rejects renders empty,
     * so one node can't take down every page that shows its navigation.
     */
    public function renderNodeTemplate(string $template, mixed $object): string
    {
        try {
            $this->_configureNodeTwig();

            return $this->renderSandboxedObjectTemplate($template, $object);
        } catch (Throwable $e) {
            Craft::warning('Unable to render a Navigation node template: ' . $e->getMessage(), __METHOD__);

            return '';
        }
    }


    // Private Methods
    // =========================================================================

    private function _configureNodeTwig(): void
    {
        if ($this->_nodeTwigConfigured) {
            return;
        }

        $this->_nodeTwigConfigured = true;

        // Functions must be added before the environment's first render. This is the same environment
        // `renderSandboxedObjectTemplate()` uses, since both follow `sandboxedAutoescape`.
        $twig = $this->getSandboxedTwig();

        // Match Craft's front-end rendering, where a missing value such as a guest's username renders empty.
        $twig->disableStrictVariables();

        $twig->addFunction(new TwigFunction('alias', [Craft::class, 'getAlias']));
        $twig->addFunction(new TwigFunction('siteUrl', [UrlHelper::class, 'siteUrl']));
        $twig->addFunction(new TwigFunction('url', [UrlHelper::class, 'url']));
    }
}
