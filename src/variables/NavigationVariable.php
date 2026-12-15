<?php
namespace verbb\navigation\variables;

use verbb\navigation\Navigation;
use verbb\navigation\deprecations\NavigationVariableDeprecations;
use verbb\navigation\elements\db\MenuQuery;
use verbb\navigation\elements\db\NodeQuery;
use verbb\navigation\elements\Menu;
use verbb\navigation\elements\Node as NodeElement;
use verbb\navigation\migrations\plugins\MigrationResult;
use verbb\navigation\models\NavigationContext;
use verbb\navigation\models\ProjectedNode;

use Craft;
use craft\fields\BaseRelationField;
use craft\helpers\Template;
use craft\web\View;

use Twig\Markup;

class NavigationVariable
{
    // Traits
    // =========================================================================

    use NavigationVariableDeprecations;


    // Public Methods
    // =========================================================================

    public function getPluginName(): string
    {
        return Navigation::$plugin->getPluginName();
    }

    public function getRegisteredNodeTypes(): array
    {
        return Navigation::$plugin->getNodeTypes()->getRegisteredNodeTypes();
    }

    public function menu($handle): MenuQuery
    {
        return Menu::find()->handle($handle);
    }

    public function nodes($criteria = null): NodeQuery
    {
        if ($criteria instanceof NodeQuery) {
            // Queries are already configured; iterating one as config would execute it.
            return $criteria;
        }

        $query = NodeElement::find();

        if ($criteria) {
            if (is_string($criteria)) {
                $criteria = ['handle' => $criteria];
            } elseif (is_array($criteria)) {
                $criteria = $this->normalizeDeprecatedNodeCriteria($criteria);
            }

            Craft::configure($query, $criteria);
        }

        return $query;
    }

    public function render($criteria = null, array $options = []): Markup
    {
        // Rendering consumes linked titles/URLs for the whole tree. Hydrate them
        // in batches rather than allowing one element query per rendered link.
        $nodes = $this->nodes($criteria)->withNodeHierarchy(true)->withLinkedElements(true)->all();

        $template = Craft::$app->getView()->renderTemplate('navigation/_special/render', [
            'nodes' => $nodes,
            'options' => $options,
        ], View::TEMPLATE_MODE_CP);

        return Template::raw($template);
    }

    /**
     * URL-segment breadcrumbs (Craft element URIs along the request path).
     */
    public function urlBreadcrumbs(array $options = []): array
    {
        return Navigation::$plugin->getBreadcrumbs()->getBreadcrumbs($options);
    }

    public function menuBreadcrumbs(string $menuHandle): array
    {
        return Navigation::$plugin->getMenuBreadcrumbs()->getBreadcrumbs($menuHandle);
    }

    public function context(string $menuHandle, mixed $criteria = null): NavigationContext
    {
        return Navigation::$plugin->getContextResolver()->resolve($menuHandle, $criteria);
    }

    public function tree($criteria = null, array $options = []): array
    {
        $includeLinkedElements = (bool)($options['withLinkedElements'] ?? false);
        $nodes = $this->nodes($criteria)->withNodeHierarchy(true)->all();

        // These nodes are only serialized, so load relation field values for all of them at once
        $this->_eagerLoadRelationFieldsForSerialization($nodes);

        return Navigation::$plugin->getNodeRead()->buildNodeTree($nodes, $includeLinkedElements, true);
    }

    public function getActiveNode($criteria = null, $includeChildren = false): NodeElement|ProjectedNode|null
    {
        return Navigation::$plugin->getActiveMatcher()->findActiveNode(
            $this->nodes($criteria)->withNodeHierarchy()->all(),
            $includeChildren,
        );
    }

    public function getActiveNodes($criteria = null): array
    {
        return Navigation::$plugin->getActiveMatcher()->findActiveNodes(
            $this->nodes($criteria)->withNodeHierarchy()->all(),
        );
    }

    public function getCurrentNodes($criteria = null): array
    {
        return Navigation::$plugin->getActiveMatcher()->findCurrentNodes(
            $this->nodes($criteria)->withNodeHierarchy()->all(),
        );
    }

    public function getMenuByHandle($handle): ?Menu
    {
        return Menu::find()->handle($handle)->one();
    }

    public function getMenuById($id): ?Menu
    {
        return Menu::find()->id($id)->one();
    }

    public function getAllMenus(): array
    {
        return Menu::find()->all();
    }

    public function invalidateCache(?string $handle = null): void
    {
        Navigation::$plugin->getNavigationCache()->invalidateByHandle($handle);
    }

    public function getBuilderTabs($nav): array
    {
        return Navigation::$plugin->getMenus()->getBuilderTabs($nav);
    }

    public function getSettingsNavItems(): array
    {
        $navItems = [
            'general' => ['title' => Craft::t('navigation', 'General Settings')],
            'performance' => ['title' => Craft::t('navigation', 'Performance')],
            'import-export' => ['title' => Craft::t('navigation', 'Import/Export')],
        ];

        $migrations = [];

        foreach (Navigation::$plugin->getMigrations()->getSources() as $sourceId => $source) {
            if (!($source['ready'] ?? false)) {
                continue;
            }

            $migrations['migrate/' . $sourceId] = ['title' => $source['label']];
        }

        if ($migrations !== []) {
            $navItems['migrations-heading'] = ['heading' => Craft::t('navigation', 'Migrations')];
            $navItems = array_merge($navItems, $migrations);
        }

        return $navItems;
    }

    public function renderMigrationOutput(array $lines): Markup
    {
        return Template::raw(MigrationResult::renderLinesHtml($lines));
    }


    // Private Methods
    // =========================================================================

    /**
     * Craft serializes a relation field that isn't eager-loaded with a query of its own, so `tree()` would run one
     * query per node for each relation field in the menu's node layout. Eager-load them with the criteria Craft's
     * `BaseRelationField` serializes with (any status, drafts and site), as `NavigationCache` does for cache writes.
     * The nodes come from a query `tree()` runs itself and are never returned, so templates don't see these values.
     */
    private function _eagerLoadRelationFieldsForSerialization(array $nodes): void
    {
        $nodes = array_values($nodes);
        $groups = [];
        $seen = [];

        // Eager-loading resolves fields per source site, and a handle can be a relation field in one layout but a
        // different field type in another, so batch per site and layout. Filtered results still serialize their
        // children, so include those.
        for ($i = 0; $i < count($nodes); $i++) {
            $node = $nodes[$i];

            if (!$node instanceof NodeElement || isset($seen[spl_object_id($node)])) {
                continue;
            }

            $seen[spl_object_id($node)] = true;

            // Only follow children the hierarchy already wired, which never runs a query
            if ($node->hasEagerLoadedElements('children')) {
                array_push($nodes, ...$node->getEagerLoadedElements('children')->all());
            }

            $handles = [];

            foreach ($node->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                // Keep values the caller eager-loaded with its own criteria
                if ($field instanceof BaseRelationField && !$node->hasEagerLoadedElements($field->handle)) {
                    $handles[] = $field->handle;
                }
            }

            if (!$handles) {
                continue;
            }

            $groupKey = $node->siteId . ':' . $node->fieldLayoutId . ':' . implode(',', $handles);
            $groups[$groupKey]['handles'] = $handles;
            $groups[$groupKey]['nodes'][] = $node;
        }

        foreach ($groups as $group) {
            $with = array_map(fn(string $handle) => [$handle, [
                'status' => null,
                'drafts' => null,
                'siteId' => '*',
                'unique' => true,
            ]], $group['handles']);

            Craft::$app->getElements()->eagerLoadElements(NodeElement::class, $group['nodes'], $with);
        }
    }
}
