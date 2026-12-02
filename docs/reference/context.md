# Context

A `NavigationContext` describes the current page’s position in a menu. Obtain it in Twig with `craft.navigation.context('mainMenu')`, or pass node criteria as a second argument: `craft.navigation.context('mainMenu', { siteId: currentSite.id })`.

The current node is the deepest exact URL match and can be a stored Node or a ProjectedNode. See [Build a Section Sidebar](/user-guides/templating/build-a-section-sidebar-with-context-api) for a complete use case.

## Methods

::: reference
### `current()`

**Returns:** [Node](/reference/node)`|`[Projected Node](/reference/projected-node)`|null`

Returns the node for the current page, meaning the deepest node whose URL exactly matches the request URL. It’s `null` when no node matches.
:::

::: reference
### `currentNodes()`

**Returns:** `array`

Returns every node whose URL exactly matches the request URL, deepest first. A page can appear in a menu more than once, so this can hold several nodes.
:::

::: reference
### `activeNodes()`

**Returns:** `array`

Returns every node that is active for the current page, meaning nodes that match it exactly, contain it in their URL path or have a descendant that matches it.
:::

::: reference
### `activeStateKey()`

**Returns:** `string`

Returns a key that changes only when the menu’s current or active nodes change, such as `mainMenu:current=12:active=10,12`. Pages that no node matches, either exactly or by URL path, all get the same key. Use it in a template cache key to cache a rendered menu once for each active state rather than once for each URL, as shown in [Cache the Rendered Menu](/frontend/performance-caching#cache-the-rendered-menu).

The key follows `Node::EVENT_NODE_ACTIVE` overrides, as `getActive()` does. It covers the nodes this context was resolved with and the children loaded with them, so a context for `level: 1` still gives pages that differ in deeper nodes their own keys. Criteria that leave out nodes the menu outputs, such as a node type filter, leave those nodes out of the key too. The key doesn’t include the site, because Craft’s `{% cache %}` tag already keeps a separate copy for each site. Add the site yourself if you use the key in another cache.
:::

::: reference
### `parent()`

**Returns:** [Node](/reference/node)`|`[Projected Node](/reference/projected-node)`|null`

Returns the parent of the [current()](#current) node. It’s `null` when there’s no current node or the current node is at the top level.
:::

::: reference
### `ancestors()`

**Returns:** `array`

Returns the ancestors of the [current()](#current) node, from the top level down to its parent. Use it for breadcrumbs.
:::

::: reference
### `siblings()`

**Returns:** `array`

Returns the nodes that share the [current()](#current) node’s parent, including the current node itself. For a top-level node, this is every top-level node in the menu.
:::

::: reference
### `children()`

**Returns:** `array`

Returns the direct children of the [current()](#current) node.
:::

::: reference
### `branch()`

**Returns:** `array`

Returns the [ancestors()](#ancestors) followed by the [siblings()](#siblings), which is the usual set of links for a section sidebar.
:::


When no node exactly matches the request URL, `current()` and `parent()` return `null`, and the methods based on that current node return empty arrays. `activeNodes()` can still contain path-active nodes. Supplying criteria does not replace the request URL used for matching.
