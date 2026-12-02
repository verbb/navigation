<?php
namespace verbb\navigation\services;

use verbb\navigation\deprecations\ActiveMatcherDeprecations;
use verbb\navigation\elements\Node as NodeElement;
use verbb\navigation\helpers\NodeHierarchy;
use verbb\navigation\models\NodeActiveState;
use verbb\navigation\models\ProjectedNode;

use Craft;
use craft\base\Component;
use craft\helpers\ArrayHelper;
use craft\helpers\UrlHelper;

class ActiveMatcher extends Component
{
    // Constants
    // =========================================================================

    private const MATCH_NONE = 0;
    private const MATCH_PATH = 1;
    private const MATCH_EXACT = 2;


    // Traits
    // =========================================================================

    use ActiveMatcherDeprecations;


    // Properties
    // =========================================================================

    // The request doesn't change during a pass, so its URL and the sites' base URLs are read once.
    private ?string $_passCurrentUrl = null;
    private array $_passSiteUrls = [];


    // Public Methods
    // =========================================================================

    /**
     * Resolves current/active/hasActiveChild flags for all nodes in one pass.
     */
    public function resolve(array $nodes): void
    {
        $nodes = $this->_withLoadedDescendants($nodes);

        if ($this->_shouldSkipActiveResolution()) {
            foreach ($nodes as $node) {
                if ($node instanceof NodeElement) {
                    $node->clearActiveState();
                }
            }

            return;
        }

        $childrenByParentKey = NodeHierarchy::childrenByParent($nodes);
        $statesByKey = [];
        $matchTypes = [];
        $this->_passCurrentUrl = $this->normalizeCurrentUrl();
        $this->_passSiteUrls = [];

        try {
            foreach ($nodes as $node) {
                if (!$node instanceof NodeElement) {
                    continue;
                }

                $key = $this->_nodeSiteKey($node);
                $matchTypes[$key] = $this->_matchType($node);
                $statesByKey[$key] = new NodeActiveState([
                    'isCurrent' => $matchTypes[$key] === self::MATCH_EXACT,
                ]);
            }
        } finally {
            $this->_passCurrentUrl = null;
            $this->_passSiteUrls = [];
        }

        $levels = array_unique(array_map(
            static fn(NodeElement $node): int => max(1, (int)$node->level),
            array_filter($nodes, static fn($node): bool => $node instanceof NodeElement),
        ));
        rsort($levels);

        foreach ($levels as $level) {
            foreach ($nodes as $node) {
                if (!$node instanceof NodeElement || (int)$node->level !== $level) {
                    continue;
                }

                $key = $this->_nodeSiteKey($node);
                $state = $statesByKey[$key];
                $children = $childrenByParentKey[$key] ?? [];

                foreach ($children as $child) {
                    $childState = $statesByKey[$this->_nodeSiteKey($child)] ?? null;

                    if ($childState && ($childState->isCurrent || $childState->hasActiveChild)) {
                        $state->hasActiveChild = true;

                        break;
                    }
                }

                $matchType = $matchTypes[$key];
                $state->isActive = $state->isCurrent
                    || $state->hasActiveChild
                    || $matchType === self::MATCH_PATH;
            }
        }

        foreach ($nodes as $node) {
            if (!$node instanceof NodeElement) {
                continue;
            }

            $node->setActiveState($statesByKey[$this->_nodeSiteKey($node)] ?? new NodeActiveState());
        }
    }

    /**
     * Returns the deepest exact-match (current) node, which may be a stored node or projected child.
     */
    public function findActiveNode(array $nodes, bool $includeChildren = false): NodeElement|ProjectedNode|null
    {
        if ($includeChildren) {
            foreach ($this->findCurrentNodes($nodes) as $node) {
                return $node;
            }

            $pathMatches = [];

            foreach ($nodes as $node) {
                if ($node instanceof NodeElement && $this->_matchType($node) === self::MATCH_PATH) {
                    $pathMatches[] = $node;
                } elseif ($node instanceof ProjectedNode && $this->_matchProjectedType($node) === self::MATCH_PATH) {
                    $pathMatches[] = $node;
                }
            }

            return $this->_sortByLevelDesc($pathMatches)[0] ?? null;
        }

        return $this->findCurrentNodes($nodes)[0] ?? null;
    }

    /**
     * Returns all exact-match (current) nodes, deepest first.
     */
    public function findCurrentNodes(array $nodes): array
    {
        $currentNodes = [];

        foreach ($nodes as $node) {
            if ($node instanceof NodeElement && $this->isCurrent($node)) {
                $currentNodes[] = $node;
            } elseif ($node instanceof ProjectedNode && $this->isProjectedCurrent($node)) {
                $currentNodes[] = $node;
            }
        }

        return $this->_sortByLevelDesc($currentNodes);
    }

    /**
     * Returns all branch-active nodes (current, path, or has active descendant).
     */
    public function findActiveNodes(array $nodes): array
    {
        $activeNodes = [];

        foreach ($nodes as $node) {
            if ($node instanceof NodeElement && $this->isActive($node)) {
                $activeNodes[] = $node;
            } elseif ($node instanceof ProjectedNode && $this->isProjectedActive($node)) {
                $activeNodes[] = $node;
            }
        }

        return $activeNodes;
    }

    public function isCurrent(NodeElement $node): bool
    {
        if ($node->hasResolvedActiveState()) {
            return $node->getActiveState()->isCurrent;
        }

        return $this->_matchType($node) === self::MATCH_EXACT;
    }

    public function isActive(NodeElement $node): bool
    {
        if ($node->hasResolvedActiveState()) {
            return $node->getActiveState()->isActive;
        }

        return $this->_matchType($node) !== self::MATCH_NONE;
    }

    public function hasActiveChild(NodeElement $node): bool
    {
        if ($node->hasResolvedActiveState()) {
            return $node->getActiveState()->hasActiveChild;
        }

        return false;
    }

    public function normalizeCurrentUrl(): string
    {
        $request = Craft::$app->getRequest();
        $pageTrigger = Craft::$app->getConfig()->getGeneral()->getPageTrigger();
        // Browsers don't send a fragment, but drop one in case. The query string is dropped while
        // normalizing, the same way as for node URLs. Custom node URLs are decoded the same way.
        $currentUrl = preg_replace('/#.*/s', '', $request->getAbsoluteUrl());
        $currentUrl = $this->_normalizeUrlString($currentUrl);

        if (!str_starts_with($pageTrigger, '?')) {
            $pageTrigger = preg_quote($pageTrigger, '/');

            if (preg_match("/^(?:(.*)\/)?$pageTrigger(\d+)$/", $currentUrl, $match)) {
                $currentUrl = $match[1];
            }
        }

        return $currentUrl;
    }

    /**
     * Resolves active/current state for projected Dynamic children.
     */
    public function resolveProjections(array $nodes): void
    {
        if ($this->_shouldSkipActiveResolution()) {
            return;
        }

        foreach ($nodes as $node) {
            if (!$node instanceof NodeElement) {
                continue;
            }

            $this->_resolveProjectionsForNode($node);
        }
    }

    public function isProjectedCurrent(ProjectedNode $node): bool
    {
        return $this->_matchProjectedType($node) === self::MATCH_EXACT;
    }

    public function isProjectedActive(ProjectedNode $node): bool
    {
        return $this->_matchProjectedType($node) !== self::MATCH_NONE;
    }

    public function findDeepestMatchInChildren(NodeElement $node): mixed
    {
        $deepest = null;
        $deepestLevel = 0;

        foreach ($node->getChildren()->all() as $child) {
            if ($child instanceof NodeElement) {
                if ($this->isCurrent($child) && (int)$child->level >= $deepestLevel) {
                    $deepest = $child;
                    $deepestLevel = (int)$child->level;
                }

                $nested = $this->findDeepestMatchInChildren($child);

                if ($nested && (int)($nested->level ?? 0) >= $deepestLevel) {
                    $deepest = $nested;
                    $deepestLevel = (int)($nested->level ?? 0);
                }
            } elseif ($child instanceof ProjectedNode) {
                if ($this->isProjectedCurrent($child) && $child->level >= $deepestLevel) {
                    $deepest = $child;
                    $deepestLevel = $child->level;
                }
            }
        }

        return $deepest;
    }


    // Private Methods
    // =========================================================================

    private function _withLoadedDescendants(array $nodes): array
    {
        // A filtered query can return only roots while its eager-loaded hierarchy
        // contains the current page. Resolve that hierarchy without issuing queries.
        $resolved = [];

        while ($nodes) {
            $node = array_pop($nodes);

            if (!$node instanceof NodeElement || isset($resolved[spl_object_id($node)])) {
                continue;
            }

            $resolved[spl_object_id($node)] = $node;

            foreach ($node->getEagerLoadedElements('children') ?? [] as $child) {
                if ($child instanceof NodeElement) {
                    $nodes[] = $child;
                }
            }
        }

        return array_values($resolved);
    }

    private function _matchType(NodeElement $node): int
    {
        $request = Craft::$app->getRequest();

        if ($this->_shouldSkipActiveResolution()) {
            return self::MATCH_NONE;
        }

        $siteUrl = $this->_passCurrentUrl !== null
            ? $this->_passSiteUrls[(int)$node->siteId] ??= $this->_siteUrl($node)
            : $this->_siteUrl($node);
        $nodeUrl = $this->_resolveMatchUrl($node, $request);

        if ($nodeUrl === null) {
            return self::MATCH_NONE;
        }

        $currentUrl = $this->_passCurrentUrl ?? $this->normalizeCurrentUrl();

        if ($node->getRawElementUrl() === '__home__') {
            return $currentUrl === $nodeUrl ? self::MATCH_EXACT : self::MATCH_NONE;
        }

        if ($currentUrl === $nodeUrl) {
            return self::MATCH_EXACT;
        }

        if ($this->_matchesPathPrefix($node, $currentUrl, $nodeUrl, $siteUrl)) {
            return self::MATCH_PATH;
        }

        return self::MATCH_NONE;
    }

    private function _siteUrl(NodeElement $node): string
    {
        return $this->_normalizeUrlString(UrlHelper::siteUrl('', null, null, $node->siteId), false);
    }

    private function _resolveMatchUrl(NodeElement $node, mixed $request): ?string
    {
        $rawElementUrl = $node->getRawElementUrl();

        if ($rawElementUrl !== null) {
            // Reuse the joined URI without loading the element, but retain the linked
            // site's domain and base path exactly as the rendered link does.
            $nodeUrl = $node->getElementUrl();

            if (!$nodeUrl) {
                return null;
            }

            if ($node->urlSuffix) {
                $nodeUrl .= $node->urlSuffix;
            }

            return $this->_normalizeNodeUrl($node, $nodeUrl, $request, false);
        }

        $nodeUrl = (string)$node->getUrl(true);

        if ($nodeUrl === '' && !$node->isCustom() && !$node->isSite()) {
            return null;
        }

        // A Custom URL that is only a query, such as `?sort=asc`, resolves against the site's
        // home page. With queries ignored it would match the home page, so it never matches.
        if (str_starts_with($nodeUrl, '?')) {
            return null;
        }

        // Element URLs come from Craft already decoded. Only URLs an editor typed or pasted,
        // such as Custom node URLs copied from the address bar, can be percent-encoded.
        return $this->_normalizeNodeUrl($node, $nodeUrl, $request, !$node->isElement());
    }

    private function _matchesPathPrefix(NodeElement $node, string $currentUrl, string $nodeUrl, string $siteUrl): bool
    {
        if ($nodeUrl === '' || !str_starts_with($currentUrl, $nodeUrl . '/')) {
            return false;
        }

        if ($node->isSite()) {
            // A root site's base URL also prefixes every page of a sibling site in a subfolder, such
            // as `/fr/`. The page belongs to that site, so only a Site node within it is active.
            $owningSiteUrl = $this->_owningSiteUrl($currentUrl);

            return $owningSiteUrl === null
                || $nodeUrl === $owningSiteUrl
                || str_starts_with($nodeUrl, $owningSiteUrl . '/');
        }

        return $nodeUrl !== $siteUrl;
    }

    /**
     * The base URL of the site a URL belongs to: the longest site base URL that contains it. Base
     * URLs are read the way a Site node reads them, without the preview tokens or script name that
     * `UrlHelper::siteUrl()` can add.
     */
    private function _owningSiteUrl(string $currentUrl): ?string
    {
        $request = Craft::$app->getRequest();
        $owningSiteUrl = null;

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $baseUrl = $site->hasUrls ? (string)$site->getBaseUrl() : '';

            if ($baseUrl !== '' && UrlHelper::isRootRelativeUrl($baseUrl)) {
                $baseUrl = $request->hostInfo . '/' . ltrim($baseUrl, '/');
            }

            if (!UrlHelper::isAbsoluteUrl($baseUrl)) {
                continue;
            }

            $baseUrl = $this->_normalizeUrlString($baseUrl, false);

            if (($currentUrl === $baseUrl || str_starts_with($currentUrl, $baseUrl . '/'))
                && strlen($baseUrl) > strlen($owningSiteUrl ?? '')) {
                $owningSiteUrl = $baseUrl;
            }
        }

        return $owningSiteUrl;
    }

    private function _normalizeNodeUrl(NodeElement $node, string $nodeUrl, mixed $request, bool $decode): string
    {
        $nodeUrl = strtolower($nodeUrl);

        if (UrlHelper::isRootRelativeUrl($nodeUrl)) {
            $nodeUrl = $request->hostInfo . '/' . trim($nodeUrl, '/');
        }

        if (!UrlHelper::isAbsoluteUrl($nodeUrl)) {
            // Craft treats the path "0" as empty, so append that valid relative
            // destination to its resolved site base instead of losing it.
            $nodeUrl = $nodeUrl === '0'
                ? rtrim(UrlHelper::siteUrl('', null, null, $node->siteId), '/') . '/0'
                : UrlHelper::siteUrl($nodeUrl, null, null, $node->siteId);
        }

        return $this->_normalizeUrlString($nodeUrl, $decode);
    }

    /**
     * Trims and lowercases a URL for comparison. Decoding is for URLs in the form a browser sends,
     * like the current request, which Craft decodes before routing (`+` becomes a space). Element
     * URLs are already decoded, so decoding them again would break URIs that contain `+` or `%`.
     *
     * The query string is dropped, because it doesn't change the page. That applies to the current
     * URL and node URLs alike, so a node whose URL or URL suffix has a query matches its page, and
     * `/about/?x=1` and `/?utm_source=x` lose their trailing slash like `/about/` and `/` do. A
     * fragment is kept as it was. Without pretty URLs, the page is the path parameter after the
     * script name, so that is put back as the path first.
     */
    private function _normalizeUrlString(string $url, bool $decode = true): string
    {
        // Anything after `#` belongs to the fragment, even a `?`, so split that off first.
        [$url, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$url, $query] = array_pad(explode('?', $url, 2), 2, null);
        [$url, $path] = $this->_splitScriptNamePath($url, (string)$query);

        if ($decode) {
            $url = urldecode($url);
            $fragment = $fragment !== null ? urldecode($fragment) : null;
        }

        // The path parameter is decoded once already, so it's added after decoding the rest.
        if ($path !== null && trim($path, '/') !== '') {
            $url = rtrim($url, '/') . '/' . trim($path, '/');
        }

        if ($fragment !== null) {
            $url .= '#' . $fragment;
        }

        return strtolower(trim($url, '/'));
    }

    /**
     * Without pretty URLs, Craft generates URLs like `https://site/index.php?p=news/article`. This
     * removes the script name from such a URL and returns the decoded path parameter alongside it,
     * so the URL compares like `https://site/news/article`. The site's home page is the script
     * name with no path parameter, which compares like `https://site`. Other URLs are unchanged.
     */
    private function _splitScriptNamePath(string $url, string $query): array
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $pathParam = (string)$generalConfig->pathParam;

        // The same condition `UrlHelper` uses to put the path in a query parameter.
        if ($generalConfig->omitScriptNameInUrls || $generalConfig->usePathInfo || !$pathParam) {
            return [$url, null];
        }

        // `UrlHelper` uses the request's script file name, such as `index.php`.
        $scriptName = '/' . strtolower(basename(Craft::$app->getRequest()->getScriptUrl()));

        if (!str_ends_with(strtolower($url), $scriptName)) {
            return [$url, null];
        }

        $url = substr($url, 0, -strlen($scriptName));

        foreach (explode('&', $query) as $param) {
            [$name, $value] = array_pad(explode('=', $param, 2), 2, '');

            if (strtolower(urldecode($name)) === strtolower($pathParam)) {
                // A URL suffix appended with its own `?` ends up in this value, so stop there.
                return [$url, urldecode(explode('?', $value, 2)[0])];
            }
        }

        return [$url, null];
    }

    /**
     * Composite identity for multi-site node lists (same pattern as NodeQuery::populate).
     */
    private function _nodeSiteKey(NodeElement $node): string
    {
        return $node->id . ':' . (int)$node->siteId;
    }

    private function _sortByLevelDesc(array $nodes): array
    {
        ArrayHelper::multisort($nodes, fn(mixed $node): int => (int)($node->level ?? 0), SORT_DESC);

        return $nodes;
    }

    private function _resolveProjectionsForNode(NodeElement $node): void
    {
        // A newly duplicated/unplaced node has no stored children. Asking Craft
        // to resolve its child query reloads the same node and re-enters this pass.
        if (!$node->lft) {
            return;
        }

        // Projections are only attached while wiring the hierarchy, so a node with no
        // children in memory has nothing to project. Its child query would cost one
        // query per node and repeat this pass for every child it returns.
        if (!$node->hasEagerLoadedElements('children') && $node->getProjectedChildren() === []) {
            return;
        }

        $hasActiveChild = false;

        // Propagate the same way resolve() does: only a current descendant makes the
        // parent active. A child's own path-section match stays on that child.
        foreach ($node->getChildren()->all() as $child) {
            if ($child instanceof ProjectedNode) {
                $matchType = $this->_matchProjectedType($child);
                $isCurrent = $matchType === self::MATCH_EXACT;
                $isActive = $matchType !== self::MATCH_NONE;
                $child->setActiveState($isCurrent, $isActive);

                if ($isCurrent) {
                    $hasActiveChild = true;
                }
            } elseif ($child instanceof NodeElement) {
                $this->_resolveProjectionsForNode($child);

                if ($child->hasResolvedActiveState() && ($child->getActiveState()->isCurrent || $child->getActiveState()->hasActiveChild)) {
                    $hasActiveChild = true;
                }
            }
        }

        if ($hasActiveChild && $node->hasResolvedActiveState()) {
            $state = $node->getActiveState();
            $state->hasActiveChild = true;
            $state->isActive = $state->isActive || $state->hasActiveChild;
        }
    }

    private function _matchProjectedType(ProjectedNode $node): int
    {
        if ($this->_shouldSkipActiveResolution()) {
            return self::MATCH_NONE;
        }

        $nodeUrl = $node->getUrl();

        if (!$nodeUrl) {
            return self::MATCH_NONE;
        }

        $currentUrl = $this->normalizeCurrentUrl();
        // Projected children link to elements, whose URLs are already decoded.
        $nodeUrl = $this->_normalizeUrlString($nodeUrl, false);

        if ($node->uri === '__home__') {
            return $currentUrl === $nodeUrl ? self::MATCH_EXACT : self::MATCH_NONE;
        }

        if ($currentUrl === $nodeUrl) {
            return self::MATCH_EXACT;
        }

        if (str_starts_with($currentUrl, rtrim($nodeUrl, '/') . '/')) {
            return self::MATCH_PATH;
        }

        return self::MATCH_NONE;
    }

    private function _shouldSkipActiveResolution(): bool
    {
        $request = Craft::$app->getRequest();

        return $request->getIsConsoleRequest()
            || $request->getIsCpRequest()
            || $request->getIsPreview();
    }
}
