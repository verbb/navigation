<?php
namespace verbb\navigation\services;

use verbb\navigation\Navigation;

use Craft;
use craft\elements\User;

use verbb\base\services\Templates as BaseTemplates;

use Throwable;

class Templates extends BaseTemplates
{
    // Properties
    // =========================================================================

    public string $pluginClass = Navigation::class;
    public string|false|null $sandboxedAutoescape = false;


    // Public Methods
    // =========================================================================

    public function getSandboxedVariables(): array
    {
        return $this->getSiteTemplateVariables();
    }

    public function getDefaultSandboxedAllowedMethods(): array
    {
        return [
            User::class => ['isInGroup'],
        ] + parent::getDefaultSandboxedAllowedMethods();
    }

    /**
     * Renders an author-entered node value in the sandbox. A value the sandbox rejects renders empty,
     * so one node can't take down every page that shows its navigation.
     */
    public function renderNodeTemplate(string $template, mixed $object): string
    {
        try {
            return $this->renderSandboxedObjectTemplate($template, $object);
        } catch (Throwable $e) {
            Craft::warning('Unable to render a Navigation node template: ' . $e->getMessage(), __METHOD__);

            return '';
        }
    }
}
