<?php
namespace verbb\navigation\models;

use verbb\navigation\elements\Node as NodeElement;
use verbb\navigation\models\ProjectedNode;

use craft\base\Model;

class NavigationContext extends Model
{
    // Properties
    // =========================================================================

    public string $menuHandle;
    public array $nodes = [];
    public NodeElement|ProjectedNode|null $current = null;
    public array $currentNodes = [];
    public array $activeNodes = [];


    // Public Methods
    // =========================================================================

    public function current(): NodeElement|ProjectedNode|null
    {
        return $this->current;
    }

    public function currentNodes(): array
    {
        return $this->currentNodes;
    }

    public function activeNodes(): array
    {
        return $this->activeNodes;
    }

    /**
     * Returns a key that only changes when this menu's current or active nodes change.
     *
     * Use it in a template cache key so a rendered menu is shared by every page with
     * the same highlights, instead of being cached once per URL.
     */
    public function activeStateKey(): string
    {
        $current = [];
        $active = [];
        $visited = [];
        $pending = $this->nodes;

        // Walk the hierarchy loaded with the context, so a context for `level: 1` still covers the
        // deeper nodes and projected children a menu outputs through `node.children`. Only loaded
        // children are read, so this runs no queries.
        while ($pending) {
            $node = array_pop($pending);

            if (!$node instanceof NodeElement && !$node instanceof ProjectedNode) {
                continue;
            }

            if (isset($visited[spl_object_id($node)])) {
                continue;
            }

            $visited[spl_object_id($node)] = true;

            if ($node->getCurrent()) {
                $current[] = (string)$node->id;
            }

            // `getActive()` rather than the context's `activeNodes`, so `EVENT_NODE_ACTIVE`
            // overrides change the key as they change the rendered menu.
            if ($node->getActive()) {
                $active[] = (string)$node->id;
            }

            if ($node instanceof ProjectedNode) {
                array_push($pending, ...$node->getChildren());

                continue;
            }

            foreach ($node->getEagerLoadedElements('children') ?? [] as $child) {
                $pending[] = $child;
            }

            array_push($pending, ...$node->getProjectedChildren());
        }

        sort($current, SORT_STRING);
        sort($active, SORT_STRING);

        return sprintf(
            '%s:current=%s:active=%s',
            $this->menuHandle,
            implode(',', array_unique($current)),
            implode(',', array_unique($active)),
        );
    }

    public function parent(): NodeElement|ProjectedNode|null
    {
        $current = $this->current();

        if (!$current) {
            return null;
        }

        if ($current instanceof ProjectedNode) {
            return $current->parent;
        }

        return $current->getParent();
    }

    public function ancestors(): array
    {
        $current = $this->current();

        if (!$current) {
            return [];
        }

        if ($current instanceof ProjectedNode) {
            $ancestors = [];

            if ($current->parent instanceof NodeElement) {
                $ancestors = $current->parent->getAncestors()->all();
                $ancestors[] = $current->parent;
            }

            return $ancestors;
        }

        return $current->getAncestors()->all();
    }

    public function siblings(): array
    {
        $current = $this->current();

        if (!$current) {
            return [];
        }

        if ($current instanceof ProjectedNode) {
            if ($current->parent instanceof NodeElement) {
                return $current->parent->getChildren()->all();
            }

            return [];
        }

        $parent = $current->getParent();

        if (!$parent) {
            return NodeElement::find()
                ->menuHandle($this->menuHandle)
                ->siteId($current->siteId)
                ->level(1)
                ->all();
        }

        return $parent->getChildren()->all();
    }

    public function children(): array
    {
        $current = $this->current();

        if (!$current) {
            return [];
        }

        if ($current instanceof ProjectedNode) {
            return $current->getChildren();
        }

        return $current->getChildren()->all();
    }

    public function branch(): array
    {
        return array_merge($this->ancestors(), $this->siblings());
    }
}
