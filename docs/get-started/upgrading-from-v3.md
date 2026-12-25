# Upgrading from v3

Use this page when upgrading Navigation 3 to Navigation 4. The database migration updates stored menu data; templates and custom modules can also need changes. Navigation 4 requires Craft CMS 5.9.11 or greater and PHP 8.2 or later.

## Breaking Changes

Review custom SQL, node-type filters, event handlers, links to other plugins’ elements, and templates that depend on active-node or nullable child-state results. These require changes even when the original method call still executes.

### Custom URL References

Custom URLs no longer expand environment variables or aliases. Replace existing references with relative paths such as `/contact`, literal destinations, or a sandboxed site token such as `{site.baseUrl}contact`. Use a **Site** node when the link should point to a site's base URL. Review these destinations before publishing your upgraded menus.

### Database Tables

If you have custom SQL or reports that reference Navigation tables directly, update them to the new names:

| Navigation 3 | Navigation 4 |
| --- | --- |
| `navigation_navs` | `navigation_menus` |
| `navigation_navs_sites` | `navigation_menus_sites` |
| `navigation_nodes.navId` | `navigation_nodes.menuId` |
| `navigation.navs` (project config) | `navigation.menus` |

Per-site URLs and link settings now live in **`navigation_nodes_sites`**.

### Menu IDs and Feed Me Node Feeds

Navigation 4 stores each menu as a Craft element, so every menu needs an ID that no other element uses. Navigation 3 numbered menus on their own, starting at 1, so a menu's old ID often belongs to an entry, user or other element as well. Element 1 is usually the first admin user, for example. The upgrade gives each of those menus a new ID and updates Navigation's own tables, but anything outside Navigation that saved the old ID keeps it.

Feed Me node feeds save the ID of their menu. After the upgrade, a Navigation Node feed for a menu with a new ID fails on every row with an `Invalid menu ID` error in Feed Me's logs. It doesn't update existing nodes or create new ones. Before you run each Navigation Node feed again, open its settings in Feed Me, choose the menu again in the **Navigation** setting, check that it's the menu you expect and save the feed.

Templates, GraphQL queries and custom code that pick a menu by a hard-coded ID, such as `craft.navigation.nodes().navId(1)`, return no nodes once that menu has a new ID. Use the menu's handle instead, such as `craft.navigation.nodes('mainMenu')`.

### Custom Node Type Class Names

If you compare `node.type` (or filter node queries by type), update any references to the new class names. The migration updates stored rows automatically.

| Navigation 3 | Navigation 4 |
| --- | --- |
| `craft\elements\Entry` | `verbb\navigation\nodetypes\Entry` |
| `craft\elements\Category` | `verbb\navigation\nodetypes\Category` |
| `craft\elements\Asset` | `verbb\navigation\nodetypes\Asset` |
| `craft\commerce\elements\Product` | `verbb\navigation\nodetypes\Product` |

Other built-in types use the same namespace (e.g. `Custom`, `Passive`, `Site`, `GroupColumn`, `Dynamic`).

Menu **Permissions** settings use the same node type classes as keys (not Craft element FQCNs or v3 `*Type` names). The migration rewrites stored keys automatically.

### Nodes That Link to Other Element Types

Navigation 3 let editors link to any element type with URLs, including elements from other plugins. Navigation 4 includes node types for entries, categories, assets and Commerce products only. Until you register a node type for another element type, editors can’t add links to it, and existing nodes that link to it are output without a URL.

Create a class for each of these element types in a module or plugin. This one is for an `Event` element:

```php
<?php
namespace modules\sitemodule\nodetypes;

use modules\sitemodule\elements\Event;
use verbb\navigation\base\ElementNodeType;

class EventNode extends ElementNodeType
{
    public static function displayName(): string
    {
        return 'Events';
    }

    public static function getElementType(): string
    {
        return Event::class;
    }
}
```

Register it with the `registerNodeTypes` event, as described in [Custom Node Types](/developers/custom-node-types#register-the-node-type). Existing nodes still have the element’s class as their type, so change it to your node type in a content migration:

```php
$this->update('{{%navigation_nodes}}', ['type' => EventNode::class], ['type' => Event::class]);
```

This also replaces `verbb\navigation\services\Elements::EVENT_REGISTER_NAVIGATION_ELEMENT`. Handlers for that event no longer add element types to the builder.

### Menu Event Handlers

Event handlers registered on `verbb\navigation\services\Navs` don’t run in Navigation 4, and they don’t log a deprecation notice. Register them on `verbb\navigation\services\Menus` with the new constant names instead:

| Navigation 3 | Navigation 4 |
| --- | --- |
| `verbb\navigation\services\Navs::EVENT_*_NAV` | `verbb\navigation\services\Menus::EVENT_*_MENU` |

For example, `Event::on(Navs::class, Navs::EVENT_AFTER_SAVE_NAV, …)` becomes `Event::on(Menus::class, Menus::EVENT_AFTER_SAVE_MENU, …)`.

### Active Node Resolution

`craft.navigation.getActiveNode()` (default, without the second argument) now returns the **deepest node whose URL exactly matches the current page** — not the first branch-active ancestor encountered while walking the tree.

**Example menu:**

```
Products   → /products
  Widget   → /products/widget
```

**On `/products/widget`:**

| | Navigation 3 | Navigation 4 |
| --- | --- | --- |
| `getActiveNode()` | **Products** — first branch-active node in structure order (parent matches as active before the child is considered) | **Widget** — deepest exact URL match |
| `node.active` on Products | `true` | `true` |
| `node.getCurrent()` on Widget | `true` | `true` |

Update templates that used the first active ancestor to choose a section. Passing `true` as the second argument permits a path fallback when there is no exact match; it does **not** force a parent to be returned when an exact match exists.

For a sidebar that lists the current page’s siblings, replace the ancestor-based query with the Context API. These snippets belong where the sidebar obtains its items:

::: code-group
```twig [Navigation 3]
{% set activeNode = craft.navigation.getActiveNode({ handle: 'mainMenu' }) %}
{% set items = activeNode ? craft.navigation.nodes().handle('mainMenu').descendantOf(activeNode).all() : [] %}
```

```twig [Navigation 4]
{% set items = craft.navigation.context('mainMenu').siblings() %}
```
:::

This example deliberately selects direct siblings. If your design needs all descendants, choose the intended section root explicitly instead. The [section sidebar guide](/user-guides/templating/build-a-section-sidebar-with-context-api) explains the available choices.

A parent is also no longer active when a child only matches by path. If a passive **Resources** node has a **Pages** child at `/pages`, visiting `/pages/about` makes **Pages** active, but **Resources** isn’t active and its `hasActiveChild()` returns `false`. Navigation 3 marked **Resources** as well. Only a current child, whose URL exactly matches the page, marks its parent. Templates that open a dropdown for any page in a child’s section can check each child’s `active` state instead.

### `hasActiveChild()` Return Type

`hasActiveChild()` returns a `bool` in Navigation 4. If custom PHP checks strictly for `null` to detect the absence of an active child, replace that condition with `false`:

| Navigation 3 | Navigation 4 |
| --- | --- |
| `$node->hasActiveChild() === null` | `$node->hasActiveChild() === false` |

Ordinary truthy checks can remain unchanged.

### Sites That Ran a Beta

A few sites that ran a Navigation 4 beta ended up with menu elements that took over the IDs of other elements. If your site ran a beta, run the [`navigation/menus/fix-menu-element-collisions`](/developers/console-commands#repairs) command after upgrading. It restores the affected elements, moves the colliding menus to their own elements, recreates missing menu elements and restores empty titles on linked entry nodes. Sites that upgrade straight from Navigation 3 don’t need it.

## Deprecated Changes

These continue to work with deprecation notices. Work through **Utilities → Deprecation Warnings** at your own pace.

| Navigation 3 | Navigation 4 |
| --- | --- |
| `verbb\navigation\models\Nav` | `verbb\navigation\models\MenuSettings` |
| `verbb\navigation\services\Navs` | `verbb\navigation\services\Menus` |
| `verbb\navigation\events\NavEvent` | `verbb\navigation\events\MenuEvent` |
| `$node->navId` / `$node->deletedWithNav` | `$node->menuId` / `$node->deletedWithMenu` |
| GraphQL `navigationNavs.*` scopes | GraphQL `navigationMenus.*` scopes |

Deprecated method names (`getNavByHandle()`, `.navHandle()`, etc.) still work; use the menu equivalents when updating your project.

### Twig and PHP Naming (Nav → Menu)

| Navigation 3 | Navigation 4 |
| --- | --- |
| `craft.navigation.nav()` | `craft.navigation.menu()` |
| `craft.navigation.getNavByHandle()` | `craft.navigation.getMenuByHandle()` |
| `craft.navigation.getAllNavs()` | `craft.navigation.getAllMenus()` |
| `craft.navigation.breadcrumbs()` | `craft.navigation.urlBreadcrumbs()` |
| `Navigation::$plugin->getNavs()` | `Navigation::$plugin->getMenus()` |
| `verbb\navigation\services\Navs::getNavByHandle()` / `saveNav()` / etc. | `verbb\navigation\services\Menus::getMenuByHandle()` / `saveMenu()` / etc. |

**`craft.navigation.getMenuByHandle()`** returns a **`verbb\navigation\elements\Menu`**. Deprecated **`getNavByHandle()`** still returns **`verbb\navigation\models\MenuSettings`**. When you migrate call sites, use the return type that matches your needs (settings vs element field values).

### Node Queries and Properties

| Navigation 3 | Navigation 4 |
| --- | --- |
| `.navHandle()` / `.nav()` / `.navId()` on node queries | `.handle()` / `.menu()` / `.menuId()` |
| Criteria keys `navHandle`, `nav`, `navId` | `handle`, `menuId` |
| `$node->navId` | `$node->menuId` |
| `verbb\navigation\elements\Node::getNav()` | `verbb\navigation\elements\Node::getMenu()` |
| `verbb\navigation\elements\Node::getIsActive()` | `verbb\navigation\elements\Node::getActive()` / `getActiveState()` |

### PHP Classes

| Navigation 3 | Navigation 4 |
| --- | --- |
| `verbb\navigation\models\Nav` | `verbb\navigation\models\MenuSettings` |
| `verbb\navigation\services\Navs` | `verbb\navigation\services\Menus` |
| `verbb\navigation\events\NavEvent` | `verbb\navigation\events\MenuEvent` |
| `verbb\navigation\events\NavEvent::$nav` | `verbb\navigation\events\MenuEvent::$menu` |

### GraphQL

| Navigation 3 | Navigation 4 |
| --- | --- |
| Args `navHandle`, `nav`, `navId` | `menuHandle`, `menuId` |
| Fields `navId`, `navHandle`, `navName` | `menuId`, `menuHandle`, `menuName` |
| Schema scope `navigationNavs.*` | `navigationMenus.*` |

### Control Panel and Console

| Navigation 3 | Navigation 4 |
| --- | --- |
| CP URLs `navigation/navs/*` | `navigation/menus/*` |
| `./craft resave/navigation-nodes --navId=` | `--menuId=` |

### Imported Node Type Aliases

JSON imports accept legacy Navigation 3 node-type aliases and convert them to the registered Navigation 4 class names. Use the current class names when creating export data in custom code; see the mapping under Breaking Changes.

## Changes at a Glance

Not every v4 improvement requires migration work.

### Menu Element and Menu Fields

```twig
{% set menu = craft.navigation.menu('mainMenu').one() %}
{{ menu.myMenuField }}
```

**Settings** (`verbb\navigation\models\MenuSettings`, project config) and **field values** (`verbb\navigation\elements\Menu`) use separate save paths; both are editable from the menu settings screen.

### Context API and Menu Breadcrumbs

```twig
{% set ctx = craft.navigation.context('mainMenu') %}
{% set trail = craft.navigation.menuBreadcrumbs('mainMenu') %}
```

### Read Pipeline

v4 improves read performance without changing typical template output:

- **`withLinkedElements()`** — batch-loads linked Craft elements before the query returns. Without it, reading **`node.url`** or **`node.element`** loads pending linked elements from the query result together on first access.
- **`withNodeHierarchy()`** — wires parent/child relationships in memory after the query. **`node.children`** and the `{% nav %}` tag still work without it (children load on demand). On menu-scoped front-end reads, hierarchy wiring is enabled automatically when you omit the flag; pass **`withNodeHierarchy(false)`** to opt out of that loading.
- **Tree caching** — defaults to **`auto`** on front-end menu reads. Active/current state is always resolved after a cache hit, so highlight behaviour stays correct. Set **`cacheMode`** to **`off`** in **Navigation → Settings → Performance** only when debugging or when you need every read to hit the database.
- **`craft.navigation.tree()`** — returns nested arrays; including linked element data in the output is **opt-in** via `{ withLinkedElements: true }`. Use **`nodes()`** when you want node objects with linked elements available on demand.
- **Passive / group nodes** — use **`node.getTag()`** in custom templates (`span` vs `a`); the default `render()` helper respects this for accessibility.

See [Node Queries](/getting-elements/node-queries) and [Performance & Caching](/frontend/performance-caching).
