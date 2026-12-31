# Changelog

## Unreleased

### Changed
- Changed checking whether a menu query can use the menu cache to no longer slow down with each custom field on the site, so cached menus read faster on sites with many fields. ([#494](https://github.com/verbb/navigation/issues/494))

### Fixed
- Fixed Craft’s own jobs for nodes and menus, such as resaving a menu’s nodes, stopping the rest of Craft’s queue while Navigation is disabled. Those jobs now fail instead, and can be retried from the queue manager once Navigation is enabled again.
- Fixed the queue jobs for saved menus showing `{nav}` instead of the menu’s name.
- Fixed node queries filtered by a custom field with a handle such as `criteria` or `cacheTags` sharing a cached menu with unfiltered queries, so either could return the wrong nodes.
- Fixed code that’s deprecated in PHP 8.4 and later.

## 4.3.2 - 2026-12-28

### Changed
- Updated Plugin Kit to 2.6.2 and the frontend build toolchain to Vite 8.4.6.

### Fixed
- Fixed Dynamic nodes that list a Commerce product type not being deleted when the product type is deleted.
- Fixed Navkit migrations dropping node custom field values. The migration now copies each menu’s node field layout.

## 4.3.1 - 2026-12-19

### Changed
- Previews now only show a Dynamic node’s unpublished items to a signed-in user who can view them. Other people opening a preview link see the live items, as do previews on a front end where the user isn’t signed in, such as one on another domain. Queries using `includePendingProjections()` still include every item.
- The `navigationContext` and `navigationMenuBreadcrumbs` GraphQL queries now return an error when the schema can’t query the site the request is made on.
- Changed updating a menu from an import, discarding menu builder changes that added nodes, and saving a menu after deleting nodes that have children to delete nodes deepest first, so they no longer move the remaining nodes each time one is deleted. This makes them much faster on large menus.
- Changed `craft.navigation.tree()` with `withLinkedElements` to load linked entries’ and categories’ parents and authors together, rather than running a database query for each linked element.
- Changed `craft.navigation.tree()` to load relation field values for all nodes together, rather than running a database query for each node for every relation field, such as an Assets or Entries field, in the menu’s field layout.
- Linked elements loaded lazily from node queries now load authors and eager-loaded relation fields for their whole batch at once, instead of running a separate query per element.
- Changed the Full cache profile to load linked elements’ parents and authors together when caching a menu, rather than with a query per element.
- Changed writing a menu to the cache with the Standard or Full profile to load Matrix fields in the menu’s field layout for all nodes at once, rather than with a database query for each node.
- Changed saving an element to check whether any node links to it before loading nodes, so saving or resaving content that no menu links to is faster.
- Changed moving, duplicating or importing nodes to no longer queue an “Updating element slugs and URIs” job for each node, as nodes don’t have URIs.
- Changed enabling, disabling, deleting, restoring or duplicating a node in the menu builder to no longer run a database query for each node in the menu when it returns the updated node list.
- Changed saving a menu in the menu builder after moving nodes to no longer run a database query for each node in the menu while validating the new structure.
- Changed the menu builder to create each node’s actions menu when it’s first opened, so menus with many expanded nodes load faster and use less memory.
- Changed the menu builder to work out each node’s available Move actions from one pass over the menu, so selecting, collapsing and expanding nodes responds faster in large menus with many nodes showing.

### Fixed
- Fixed two low-severity information disclosure vulnerabilities.
- Fixed a low-severity reverse tabnabbing vulnerability.
- Fixed importing or migrating a menu with nodes on several sites showing its disabled nodes on every site except the one they were imported from.
- Fixed importing a menu that was exported while a linked element was disabled re-enabling links an author had disabled, once the element was enabled again. Menus need exporting again to include this.
- Fixed menu exports leaving out Matrix entries that are disabled, scheduled or expired, which lost them when the menu was restored. They’re now imported as disabled entries. Menus need exporting again to include them.
- Fixed Navigate migrations copying another site’s menu tree instead of the primary site’s when the primary site isn’t the first one created.
- Fixed `nodeUri` removing the site’s URL from the middle of a custom URL, such as a share or calendar link with a page’s address in its query string.
- Fixed updating a menu from an import, or discarding or deleting nodes added in the menu builder, failing with “Exceeded maximum allowed nodes for this level.” when a level of the menu was at its node limit.
- Fixed `eagerly()` on node fields running a query for each node when the menu was read from the navigation cache.
- Fixed MCP clients being unable to create nodes that link to an element on another site, or set the site a Site node links to. Nodes now accept `linkedElementSiteId` and `linkedSiteId`, and a linked element that can’t be found is reported as not found rather than as an authorization error. ([#492](https://github.com/verbb/navigation/issues/492))

## 4.3.0 - 2026-12-02

### Added
- Added the **Cache Dynamic Node Items** setting (`cacheProjectedChildren`), which turns off caching for the items Dynamic nodes list.
- Added `DynamicSource::canCacheProjections()` and `DynamicSource::getNextProjectionChangeDate()`, so custom Dynamic sources can let Navigation cache their projected children.
- Added the `customLinkAttributes` GraphQL node field, which returns only the custom attributes Navigation renders on the node’s link, with their values rendered.
- Added `NavigationContext::activeStateKey()`, which returns a key for caching a rendered menu once for each active state rather than once for each page. See [Cache the Rendered Menu](https://verbb.io/craft-plugins/navigation/docs/v4/frontend/performance-caching#cache-the-rendered-menu). ([#488](https://github.com/verbb/navigation/issues/488))

### Changed
- Dynamic nodes now cache their projected children between requests, so a menu that lists a section, category group, volume or product type no longer queries it on every page view. The cache clears when content in the source is saved, deleted or moved, when the node or its menu changes, and when a projected item expires or a pending one reaches its post date. Dynamic nodes with a condition, previews and custom sources that don’t opt in still project on every read. Cached items are shared by every visitor, so sites with a plugin that filters elements per visitor through query events should turn off the new **Cache Dynamic Node Items** setting.
- Projected nodes served from the cache load their `element` on first access, together for each Dynamic node, and keep the URL their element had when the cache was written.
- Changed `craft.navigation.render()` and node queries using `withLinkedElements()` to use the menu cache, as other menu queries do. Linked elements still load fresh on each request, but node custom field values now come from the cache profile, so templates reading them through these queries get empty values on the Lite profile. Node query events that filter nodes for each visitor now apply to the cached result that every visitor shares.
- Changed active state to ignore query strings on node URLs as well as on the page’s URL, so a node whose URL or URL suffix adds a query, such as `?ref=nav`, is now current on its page. Nodes that differ only by their query are all current on that page.
- Changed deleting a node with its descendants through Craft’s element actions or, on Craft 5.10 and later, its `delete-elements/delete` action to refuse while another editor has unsaved changes beneath the node in the menu builder, as deleting it with descendants in the builder already does. Previously the node was deleted and the other editor’s unsaved nodes moved up a level.

### Fixed
- Fixed Navigation’s MCP tools being rejected by Claude and OpenAI clients, which don’t accept dots in tool names. The tools are now named `navigation_menus_list`, `navigation_menus_tree` and `navigation_nodes_move`, matching the names Craft uses for its own tools from Craft 5.12.1.
- Fixed the menu builder letting you drag a node inside one already at the menu’s **Max Levels**, or drag a node with children deeper than the limit allows, which then failed to save with “Maximum menu depth exceeded.” ([#490](https://github.com/verbb/navigation/issues/490))
- Fixed `node.getLink()` and `node.linkAttributes()` outputting a JSON array when passed a `rel`, `target`, `href` or custom attribute the node already has, such as `rel` on a link that opens in a new window. A passed `class` or `rel` is now added to the node’s own, and other attributes replace the node’s value.
- Fixed nodes copied to another site with “Use elements from target site” keeping the source site’s title, and no longer following renames of the linked element on that site.
- Fixed a linked node whose custom field value no longer meets the field’s settings, such as text over a lowered character limit, stopping its entry from being trashed or restored, or staying disabled when the entry is saved back to a site.
- Fixed writing a menu to the cache with the Standard or Full profile running a database query for each node for every relation field, such as an Assets or Entries field, in the menu’s field layout. ([#484](https://github.com/verbb/navigation/issues/484))
- Fixed node queries for a single menu, such as `craft.navigation.nodes('main')`, reading the structure data of every structure on the site, which slowed the first render of a menu after an entry save on sites with many sections or menus. ([#483](https://github.com/verbb/navigation/pull/483))
- Fixed node queries for several menus or none, such as `craft.navigation.nodes().level(1)` or GraphQL `navigationNodes` without a menu handle, reading the structure data of every structure on the site.
- Fixed a node query no longer using the menu cache once it had run, such as `query.all()` after `query.exists()`.
- Fixed a `{% cache %}` tag around a menu read from the menu cache not clearing when a node it didn’t output changed, such as a disabled node being enabled. `{% cache %}` tags around a menu now also clear when the menu is cleared from the menu cache, including after a menu builder publish or import and through `craft.navigation.invalidateCache()`. ([#486](https://github.com/verbb/navigation/issues/486))
- Fixed saving an entry that a menu links to re-saving the menu’s linked nodes, clearing its cache and firing the `invalidateNavigationCache` event when nothing the nodes store had changed.
- Fixed nodes that Craft eager-loads as children, such as GraphQL `children` without a menu handle or `.with(['children'])`, loading each linked element with its own query.
- Fixed marking active and current nodes reading the current URL again for every node, which slowed large menus on every request.
- Fixed the `navigation_menus_tree` MCP tool running a query for each linked entry’s parent and authors when it includes linked elements.
- Fixed the `invalidateNavigationCache` event firing a second time for the revision Craft saves alongside an entry.
- Fixed cached menus not marking a linked entry’s node as current after a parent entry’s slug change moved the entry to a new URL.
- Fixed users with the “View products” permission for a product type being unable to add or edit Products Dynamic nodes for it on Commerce 5.7 and later, and the deprecation warning those permission checks logged.
- Fixed URL suffixes that start with `?` producing broken links when the node’s URL already has a query string, such as a Custom URL with a query, when Craft shows `index.php` in URLs, or in Live Preview.
- Fixed `nodeUri` including `?p=` for linked nodes when Craft shows `index.php` in URLs.
- Fixed uncached GraphQL requests running a database query for every menu, including for schemas without access to Navigation.
- Fixed Feed Me imports linking nodes to an element of a different type, or to a draft or revision, when matching the element by slug or title.
- Fixed a module that references Navigation 3 class names, such as `verbb\navigation\services\Navs`, in its `init()` causing a fatal error. These names are aliases of their Navigation 4 replacements, and event handlers registered on them still don’t fire.
- Fixed duplicating a menu sharing its Matrix, Content Block or Addresses menu content with the original, so editing one changed both. Menus duplicated before this fix still share their content.
- Fixed importing a menu firing the `invalidateNavigationCache` event and rechecking structure limits once for every node. An import now fires the event once, after it’s saved, and an import that breaks a menu’s limits shows the specific limit in its error.
- Fixed Olivemenus migrations dropping the data attributes of menu items.
- Fixed Free Nav migrations dropping node custom attributes, and an error when outputting `customAttributesObject` for nodes migrated from Free Nav.
- Fixed tka Navigation migrations titling entry links with blank labels “Untitled” instead of using the entry’s title, and doubling the `#` in anchor links without an entry.
- Fixed plugin migrations copying custom URLs that use environment variables or aliases without notice. Navigation doesn’t expand these, so each one now logs a warning to update it after migrating.
- Fixed Menu plugin migrations clearing node URLs and URL suffixes on every site except the one each node was created on.
- Fixed Free Nav and Navkit migrations only reading each node’s primary-site title and status, so nodes on other sites got the primary site’s title and were always enabled.
- Fixed no linked node ever being current or active, and a home node being current or active on every page, when Craft shows `index.php` in URLs.

## 4.2.0 - 2026-11-29

### Changed
- Changed `node.active` and `node.hasActiveChild()` so a parent, such as a passive or Dynamic node, is no longer active or open when a child only matches because the current page is under that child’s URL. Only a current child now marks its parent. The child itself stays active.
- Changed new nodes linked to an element that’s disabled, or disabled on some sites, to start disabled on those sites and become enabled when the element is enabled, matching nodes whose element is disabled after it’s linked. Previously they started enabled. Existing nodes keep their current state, and pending or expired entries aren’t affected.
- Changed the node editor to refuse a new parent for a node while another editor has unsaved changes beneath it in the menu builder, as moving it in the builder already does. Previously the node moved and took the other editor’s unsaved nodes with it.
- Changed node queries using `withNodeHierarchy(false)` to stop loading children to resolve active states. A node whose children aren’t in the results, such as with `.level(1)`, now has `hasActiveChild()` return `false` and is only active when its own URL matches. Remove `withNodeHierarchy(false)` or eager-load `children` to keep the previous result.

### Fixed
- Fixed the menu builder failing to load, and Products Dynamic nodes failing to open, on Commerce 5.6 and earlier.
- Fixed lowered node or depth limits preventing editors from editing, reordering or deleting existing menu nodes.
- Fixed deleting a linked entry for one site leaving that site’s menu nodes enabled without a URL.
- Fixed Navigation fields accepting and returning values other than a menu handle.
- Fixed `one()`, `nth()` and `uid()` node queries, and the `navigationNode` GraphQL query, returning nodes without their children.
- Fixed node queries using `withNodeHierarchy(false)`, eager-loaded `children` or no menu running an extra database query for each node when resolving active states.
- Fixed the `menuHandle`, `menuName`, `navHandle` and `navName` GraphQL node fields, and `node.menu`, running a database query for each node.
- Fixed menu nodes not being current when the page URL has a query string after a trailing slash, such as `/about/?utm_source=x`, and the home page never being current or active with any query string.
- Fixed Custom node URLs with percent-encoded characters, such as `/pages/%C3%BCber` copied from the address bar, never matching the current page.
- Fixed a Custom node for the site’s base URL being active on every page when the base URL has uppercase letters.
- Fixed a Site node for a site at the root URL being active on every page of a sibling site in a subfolder, such as `/fr/`, and `getActiveNode()` returning it there instead of that site’s node.

## 4.1.1 - 2026-11-24

### Added
- Added a first-run screen to the Menus page, shown until the first menu exists, with a New menu button for people who can create menus.

### Changed
- Changed the menu builder’s empty-state headings, so an empty menu reads “Add your first node” and a status filter with no matches reads “No nodes match the selected status”.

## 4.1.0 - 2026-11-05

### Added
- Added support for Craft’s MCP server (Craft 5.12+): menu nodes in the `elements.*` tools, plus `navigation.menus.list`, `navigation.menus.tree` and `navigation.nodes.move`.

### Fixed
- Fixed hiding Singles overriding custom source filters in entry pickers.

## 4.0.14 - 2026-11-01

### Fixed
- Fixed the menu builder rendering twice when Craft’s `buildId` setting is configured ([#479](https://github.com/verbb/navigation/issues/479)).
- Fixed deleting a menu leaving its menu content field layout behind.
- Fixed an error on the Menus page when the `site` query parameter didn’t match a site.

## 4.0.13 - 2026-10-28

### Added
- Added migration support for Menu by Rewish.

### Fixed
- Fixed the menu builder loading twice when opening fields from the production JavaScript bundle.

## 4.0.12 - 2026-10-22

### Changed
- Updated Markdown-it to 14.3.3 and the frontend build toolchain to Vite 8.3.4.

## 4.0.11 - 2026-10-20

### Fixed
- Fixed Shift-click selection including nodes hidden inside collapsed branches.
- Fixed branch expand and collapse buttons missing accessible labels.
- Fixed node selection checkboxes reporting an incorrect checked state after keyboard selection.
- Fixed keyboard reordering allowing the selected node to scroll out of view in large menus.
- Fixed keyboard shortcuts reordering selected nodes while editing fields or using dialogs and menus.
- Fixed the View menu’s “Type” label not toggling its checkbox.
- Fixed menu content validation errors not appearing beside their fields.
- Fixed manually disabled linked nodes becoming enabled after their source element was disabled and re-enabled.
- Fixed linked node URL batching ignoring cached results supplied by custom element queries ([#477](https://github.com/verbb/navigation/issues/477)).
- Fixed retrying a duplicate action after a lost response creating additional copies of nodes.
- Fixed retrying a cross-site copy after a lost response creating additional copies of nodes.
- Fixed the copy-to-site dialog closing and resetting its options after a failed request.
- Fixed clicking the “Include descendants” label in the copy-to-site dialog not toggling its checkbox.

## 4.0.10 - 2026-10-17

### Changed
- Updated menu deletion confirmations on multi-site installs to clarify that the menu and all its nodes will be deleted across all sites.

### Fixed
- Fixed duplicate nodes being created when retrying an add after its response was lost.
- Fixed category and asset pickers offering content outside the editor’s view permissions.
- Fixed the menu builder overflowing narrow mobile screens.
- Fixed Dynamic menu rendering omitting projected children.
- Fixed entry pickers offering sources and entries outside the editor’s view permissions.
- Fixed invalid menu limits being saved instead of displaying validation errors.
- Fixed cache duration validation errors not appearing beside the setting.
- Fixed an authorization bypass vulnerability.
- Fixed reading linked node URLs issuing a separate element query for each node, including cached menus, while preserving independent Craft URL handlers, draft assignments, hydration callback changes, and custom query indexing configured during preparation ([#477](https://github.com/verbb/navigation/issues/477)).
- Fixed moving nodes in a menu with level limits causing subsequent edits or staged deletions in other menus to fail capacity validation.

## 4.0.9 - 2026-10-16

### Fixed
- Fixed node custom fields not eager-loading for front-end users without menu-management permissions, and repeated cached subset queries unnecessarily reloading the complete menu ([#476](https://github.com/verbb/navigation/issues/476)).

## 4.0.8 - 2026-10-15

### Added
- Added a Dynamic node setting for placing projected items before or after manually added children ([#469](https://github.com/verbb/navigation/issues/469)).

### Changed
- Updated Craft and Craft Commerce API usage to avoid deprecated calls ([#472](https://github.com/verbb/navigation/issues/472)).
- Clarified how Dynamic nodes remain in the hierarchy, include projected children by default, and work with recursive rendering ([#469](https://github.com/verbb/navigation/issues/469)).

### Fixed
- Fixed a medium-severity information disclosure vulnerability.
- Fixed menu publishing skipping custom node validation for structure-only changes, hiding validation or structure-move error messages, and incompletely restoring rejected structure drafts after reload ([#370](https://github.com/verbb/navigation/issues/370)).
- Fixed rapid node selection sometimes clearing existing selections, and made Shift-click range selection reliable for node checkboxes ([#468](https://github.com/verbb/navigation/issues/468)).
- Fixed stale builder-session references and incomplete Dynamic nodes leaving editable nodes read-only, and made genuinely read-only node controls consistently non-interactive ([#470](https://github.com/verbb/navigation/issues/470)).
- Fixed reordering a menu node replaying the entire tree through Craft’s structure service and triggering duplicate cache revalidation events ([#471](https://github.com/verbb/navigation/issues/471)).
- Fixed Dynamic node projected children being omitted when accessing the node's `children` property ([#469](https://github.com/verbb/navigation/issues/469)).
- Fixed propagated linked nodes retaining the source site's title instead of the linked element's translated title ([#467](https://github.com/verbb/navigation/issues/467)).
- Fixed field-layout refreshes allowing editors to substitute linked elements outside their current authoring scope.
- Fixed custom node title translation keys rendering through an unrestricted Twig environment.
- Fixed Craft's native duplicate action bypassing the menu's node authoring rules.
- Fixed URL breadcrumbs exposing metadata for content that is not publicly available.
- Fixed linked node authoring bypassing Craft's site and extension view authorization.
- Fixed Dynamic node conditions overriding their authorized source, site, and content-status scope.
- Fixed site-limited menu settings editors being able to change menu availability or content on other sites.

## 4.0.7 - 2026-10-09

### Fixed
- Fixed menu settings remaining accessible from the menu builder when administrative changes are disabled ([#466](https://github.com/verbb/navigation/issues/466)).

## 4.0.6 - 2026-10-08

### Fixed
- Fixed menu reordering in the control panel being discarded after refreshing the page ([#465](https://github.com/verbb/navigation/issues/465)).

## 4.0.5 - 2026-10-07

### Changed
- Require Verbb Base 3.0.20 or later so shared control-panel layouts use the current asset bundle namespace. ([verbb-base#3](https://github.com/verbb/verbb-base/issues/3))
- Standardized menu builder empty and failure feedback on the shared Plugin Kit state components.

### Fixed
- Fixed Feed Me feed listing errors and restored node custom-field mappings for Navigation 4 menus ([#462](https://github.com/verbb/navigation/issues/462)).
- Fixed stale or incomplete project config being able to remove every site association from upgraded menus, and added conservative recovery for existing affected menus.
- Fixed legacy `{siteUrl}` tokens and invalid author-entered templates causing front-end errors when rendering menus.
- Fixed menu builder initialization errors discarding their diagnostic details, preventing administrators from copying useful information for support.

## 4.0.4 - 2026-10-05

### Fixed
- Fixed a medium-severity information disclosure vulnerability.
- Fixed large menus forgetting a fully expanded node state and collapsing again on later visits.

## 4.0.3 - 2026-10-02

### Changed
- Updated the required version of `verbb/base` to 3.0.19.

### Fixed
- Fixed the Navigation sidebar subnavigation collapsing or losing its active item across Menus and Settings pages, and the menu builder’s Cmd/Ctrl+S shortcut becoming unavailable after Craft UI layers closed ([#461](https://github.com/verbb/navigation/issues/461)).
- Fixed direct Craft 4 to Craft 5 upgrades failing when migrating Navigation 2 content to Navigation 4 ([#460](https://github.com/verbb/navigation/issues/460)).

## 4.0.2 - 2026-09-30

### Changed
- Route plugin settings through the plugin’s authorized settings controller.

### Fixed
- Fixed linked navigation node synchronization failures preventing their source elements from being saved.
- Fixed Dynamic node quick-add forms not showing the selected source’s Section, Category Group, Volume, or Product Type field.
- Fixed Asset nodes pointing to files in subfolders being read-only and unable to be duplicated ([#459](https://github.com/verbb/navigation/issues/459)).
- Fixed braced environment variable syntax in Custom URL nodes being misinterpreted as a node template.
- Fixed a high-severity SQL injection vulnerability.
- Fixed low-severity authorization and preview disclosure vulnerabilities.
- Hardened stored element-condition configuration handling.

## 4.0.1 - 2026-09-23

### Changed
- Render author-entered node templates in proper Twig sandbox.

### Fixed
- Fixed non-admin users being unable to reorder menu nodes adjacent to nodes they cannot otherwise author ([#458](https://github.com/verbb/navigation/issues/458)).
- Fixed applying new sites and their menu settings from project config in read-only environments.
- Fixed saving one settings page resetting settings on the other pages.
- Fixed control panel redirect loops when Craft routes requests through its configured path query parameter ([#457](https://github.com/verbb/navigation/pull/457)).
- Fixed Navigation 3 node-type visibility conditions losing their selected value after upgrading to Navigation 4 ([#456](https://github.com/verbb/navigation/issues/456)).

## 4.0.0 - 2026-09-22

> {warning} Before upgrading to Navigation 4, review the [Upgrading from v3](https://verbb.io/craft-plugins/navigation/docs/v4/get-started/upgrading-from-v3) guide for breaking changes and required migration steps.

### Breaking Changes
- Menu builder changes are now staged until the menu is saved. Editors must save the menu to publish node additions, deletions, and structure changes.
- `craft.navigation.getActiveNode()` now returns the deepest exact current-page match instead of the first active ancestor.
- Custom URLs no longer expand environment variables or Craft aliases. Use relative URLs, literal destinations, or the `{site.baseUrl}` token.

### Added
- Added a React control panel menu builder with staged build sessions for structure moves, node additions and deletions, and menu content drafts, including publish and discard workflows.
- Added a `Menu` Craft element with menu-level custom fields, public menu queries, and dedicated **Menu Fields** and **Menu Content** editing interfaces.
- Added explicit node type classes and extensible schemas and editors for node creation and editing ([#413](https://github.com/verbb/navigation/issues/413)).
- Added the **Group/column** structural node type ([#416](https://github.com/verbb/navigation/issues/416)) and `Node::getTag()` support for passive and structural nodes ([#369](https://github.com/verbb/navigation/issues/369)).
- Added a unified **Dynamic** node type with extensible entry, category, asset, and Commerce product sources; read-time projected children; source conditions and ordering; optional limits; and pending/preview projections ([#413](https://github.com/verbb/navigation/issues/413)).
- Added per-site node link settings for URLs, suffixes, and linked elements ([#405](https://github.com/verbb/navigation/issues/405), [#360](https://github.com/verbb/navigation/issues/360)).
- Added menu title translation settings so node title overrides can propagate by site, site group, language, or custom key ([#394](https://github.com/verbb/navigation/issues/394)).
- Added controls for whether propagated nodes are enabled on other sites by default ([#400](https://github.com/verbb/navigation/issues/400)), an auto-enable-new-sites plugin setting ([#428](https://github.com/verbb/navigation/issues/428)), and Feed Me mapping for per-site linked elements ([#405](https://github.com/verbb/navigation/issues/405)).
- Added node copying between sites with per-copy element remapping ([#425](https://github.com/verbb/navigation/issues/425), [#453](https://github.com/verbb/navigation/issues/453)).
- Added migration support for MenuBuilder, [Navkit](https://plugins.craftcms.com/navkit), and FreeNav menus, including compatible hierarchy, site, element-link, attribute, and dynamic-source data.
- Added the Context API through `craft.navigation.context(handle)`, including sibling, branch, and ancestor helpers ([Discussion #368](https://github.com/verbb/navigation/discussions/368)).
- Added menu breadcrumbs through `craft.navigation.menuBreadcrumbs(handle)` ([#335](https://github.com/verbb/navigation/issues/335)) and URL-segment breadcrumbs through `craft.navigation.urlBreadcrumbs()`.
- Added batched linked-element hydration, in-memory hierarchy wiring, and tree assembly through the `NodeRead` service ([#341](https://github.com/verbb/navigation/issues/341), [#412](https://github.com/verbb/navigation/issues/412)).
- Added tagged front-end navigation caching with configurable modes and profiles, plus `craft.navigation.invalidateCache()` and `NavigationCache::EVENT_INVALIDATE` for custom cache integrations ([#367](https://github.com/verbb/navigation/issues/367)).
- Added node query controls for menu, linked-element, hierarchy, projected-child, and navigation-cache hydration, including automatic hierarchy wiring for navigation-scoped reads ([#341](https://github.com/verbb/navigation/issues/341), [#413](https://github.com/verbb/navigation/issues/413)).
- Added single-pass active-state resolution, `craft.navigation.getActiveNodes()`, `craft.navigation.getCurrentNodes()`, and `current` and `hasActiveChild` tree output ([#418](https://github.com/verbb/navigation/issues/418)).
- Added GraphQL menu, navigation context, and menu breadcrumb queries ([#325](https://github.com/verbb/navigation/issues/325), [#335](https://github.com/verbb/navigation/issues/335), [Discussion #368](https://github.com/verbb/navigation/discussions/368)), plus node hydration arguments and projected-node schema support ([#413](https://github.com/verbb/navigation/issues/413), [#422](https://github.com/verbb/navigation/issues/422)).
- Added an indicator when an element-linked node has a custom title and no longer follows its linked element’s title.
- Added Pest integration and coverage for build sessions, builder state, menu content, Dynamic node schemas, linked-element lifecycles, and active-state behavior ([#413](https://github.com/verbb/navigation/issues/413)).
- Added documentation for node query cache and hydration controls, active-state helpers, GraphQL site and language behavior, linked-element lifecycles, and cache invalidation ([#426](https://github.com/verbb/navigation/issues/426)).

### Changed
- Navigation now requires Craft CMS 5.9.11 or later.
- Renamed the `Navs` service and related APIs, database tables and columns, project config paths, permissions, GraphQL schema components, control panel routes, templates, events, and internal settings from “nav” to “menu”; deprecated compatibility shims and redirects remain where documented.
- Node `type` values and menu permission settings now use Navigation node type class names and are migrated automatically.
- Dynamic nodes are removed when their source section, category group, volume, or product type is deleted ([#385](https://github.com/verbb/navigation/issues/385)).
- Linked-element lifecycle handling now uses node type classes and per-site linked elements ([#386](https://github.com/verbb/navigation/issues/386)); soft deletion disables nodes while preserving their previous state, restoration re-enables them, and hard deletion removes them.
- Linked entry title synchronization now respects per-site node title overrides ([#230](https://github.com/verbb/navigation/issues/230), [#394](https://github.com/verbb/navigation/issues/394)).
- Active-state matching now includes per-site URL suffixes and skips control panel, console, and preview requests ([#360](https://github.com/verbb/navigation/issues/360), [#384](https://github.com/verbb/navigation/issues/384)).
- Improved active-state matching for entry-backed nodes on sites with path-based URLs ([#408](https://github.com/verbb/navigation/issues/408)), site nodes on descendant pages ([#435](https://github.com/verbb/navigation/issues/435)), and duplicate URL matches by returning the deepest current-page match ([#418](https://github.com/verbb/navigation/issues/418)).
- Improved `node.hasActiveChild()`, `craft.navigation.render()`, and `craft.navigation.tree()` to use resolved in-memory hierarchy and active-state data instead of recursive structure queries.
- Improved cache invalidation for menu and node changes; active and ancestor state is applied after cache hits rather than stored in cached payloads.
- Dynamic projections now default to Craft’s live/public statuses, with non-live sources available only through explicit pending or preview reads.
- Author-supplied URL, class, and custom-attribute tokens now render in Craft’s sandboxed Twig environment with bounded site context. Custom URLs no longer expand environment variables or aliases; use a relative URL, literal destination, or the sandboxed `{site.baseUrl}` token.
- Passive and group nodes can render as `<span>` rather than `<a>` through `getTag()`; custom templates that assume every node is an anchor must be updated ([#369](https://github.com/verbb/navigation/issues/369)).
- Restructured the plugin documentation into Menus, Templates, Frontend, GraphQL, Reference, and Integrations sections.

### Fixed
- Fixed cross-site node copies losing their hierarchy or returning empty `node.children`, including cached level-scoped queries ([#452](https://github.com/verbb/navigation/issues/452)).
- Fixed an error when restoring a soft-deleted menu through project config ([#415](https://github.com/verbb/navigation/issues/415)).
- Fixed N+1 queries when reading `node.children` without pre-wired hierarchy data ([#341](https://github.com/verbb/navigation/issues/341)), reading `node.element` without linked-element hydration, and propagating ancestor active states ([#412](https://github.com/verbb/navigation/issues/412)).
- Fixed per-site custom URLs and link settings being stored against shared node data instead of the corresponding site ([#405](https://github.com/verbb/navigation/issues/405), [#360](https://github.com/verbb/navigation/issues/360)).

### Deprecated
- Deprecated `craft.navigation.nav()`, `getNavByHandle()`, `getNavById()`, `getAllNavs()`, `breadcrumbs()`, and `getRegisteredElements()` in favor of the corresponding menu, URL breadcrumb, and node type APIs.
- Deprecated `Node::getNav()`, `getIsActive()`, and `setIsActive()` in favor of `getMenu()`, `getActive()`, and `getActiveState()`.
- Deprecated `Menu::getNav()` in favor of the Menu element API or `getMenuHandle()`.
- Deprecated `NodeQuery::nav()`, `navHandle()`, `navId()`, and `elementSiteId()` in favor of `menu()`, `menuHandle()` / `handle()`, `menuId()`, and per-site link settings.
- Deprecated the `navHandle`, `nav`, and `navId` node query criteria keys in favor of `handle` and `menuId`.
- Deprecated the `nav`, `navHandle`, and `navId` GraphQL node query arguments in favor of `menuHandle` and `menuId`, and the `navId`, `navHandle`, and `navName` fields in favor of their `menu*` equivalents.
- Deprecated the `Navs` plugin API, `PluginTrait::getNavs()`, `NavEvent`, `EVENT_*_NAV` events, and `$event->nav` in favor of their `Menu` equivalents.
- Deprecated the `Elements` service and `RegisterElementEvent` in favor of `NodeTypes` and `RegisterNodeTypeEvent` with `ElementNodeType` subclasses.
- Deprecated the `builderLiveStructure` plugin setting; structure changes are staged through build sessions by default.

### Removed
- Removed the `disabledElements` and `propagateSiteElements` plugin settings.
- Removed the legacy `_types/*/modal.html` Twig templates for Site, Custom URL, and Dynamic nodes; slide-out fields now render through PHP helpers ([#413](https://github.com/verbb/navigation/issues/413)).

## 3.0.23 - 2026-09-13

### Changed
- Normalize plugin settings.

## 3.0.22 - 2026-05-14

### Fixed
- Fix entry save crash when nav is disabled for site by skipping unsupported node sync and validating nav site `enabled` in `Node::beforeSave`.

## 3.0.21 - 2026-05-10

### Fixed
- Fix an issue with custom URLs and whitespace characters.

## 3.0.20 - 2026-04-16

### Fixed
- Fix a MySQL collation/charset error.

## 3.0.19 - 2026-04-11

### Fixed
- Fix MySQL join by casting siteId to slug type with dynamic collation to preserve index usage and avoid collation errors.

## 3.0.18 - 2026-03-15

### Fixed
- Fix node titles for element-based nodes using the “UI Label” value.

## 3.0.17 - 2026-02-07

### Added
- Add “Show Site Menu” setting for nav’s to prevent the site menu from showing when selecting an element for a node.

## 3.0.16 - 2026-01-23

### Fixed
- Fix parent selector showing on element slide-out for nodes when max levels was set to 1.
- Fix an error with max level validation and prepending to a level.
- Fix an error that displayed all sites when user only had access to a couple.

## 3.0.15 - 2025-11-08

### Fixed
- Fix an error determining node parents for max nodes limits.

## 3.0.14 - 2025-11-06

### Fixed
- Fix an error when moving nodes with a limit to other levels, when there are multiple nodes.

## 3.0.13 - 2025-09-16

### Changed
- Update migration-mode check.

## 3.0.12 - 2025-09-02

### Added
- Add support for long URLs for nodes.

### Fixed
- Fix an issue when enforcing max level nodes.

## 3.0.11 - 2025-08-13

### Fixed
- Fix field layout fields for nodes, when editing a navigation.

## 3.0.10 - 2025-07-18

### Changed
- Update English translations.

## 3.0.9 - 2025-07-10

### Fixed
- Fix an error for Craft 5.8+ and custom entry source headings.

## 3.0.8 - 2025-05-01

### Fixed
- Fix an error when importing nodes using FeedMe. (thanks @yakmoose).

## 3.0.7 - 2025-05-01

### Changed
- Update GraphQL resolvers to use `ElementCollection` correctly.

### Fixed
- Fix an error when merging node class attributes when set from various locations, using `craft.navigation.render()`.
- Fix some visual issues in Craft 5.6+.

## 3.0.6 - 2025-02-05

### Fixed
- Fix navigation settings not adhering to project config changes for fields.
- Fix a button alignment issue on Craft 5.5+.

## 3.0.5 - 2024-10-20

### Added
- Added Dutch translations. (thanks @jeroenlammerts).

### Fixed
- Fix nodes not respecting the enabled sites for the navigation for multi-site installs.
- Fix an alignment issue when re-ordering nodes.

## 3.0.4 - 2024-09-07

### Changed
- Improve validation message when maximum nodes per level is set (for Craft 4.11+ and 5.3+).

## 3.0.3 - 2024-07-21

### Fixed
- Fix an error when moving nodes between levels with level-limits set.
- Fix an error when adding multiple nodes when scrolled out of bounds.

## 3.0.2 - 2024-07-10

### Fixed
- Fix an error when editing nodes with specific multi-site permissions set.
- Fix node conditions not being available for node fields.
- Fix an error when a node’s linked element has been deleted.

## 3.0.1 - 2024-06-16

### Changed
- Update non-English translations.
- Update English translations.
- Element-based nodes now have their status synced to the linked-to element.

### Fixed
- Fix case sensitivity checks for active state of nodes.
- Fix node-update checks for element nodes checking against drafts.
- Fix Craft Team support.

## 3.0.0 - 2024-05-18

### Changed
- Now requires PHP `8.2.0+`.
- Now requires Craft `5.0.0+`.
- Update site menu to use breadcrumb.

## 2.1.4 - 2025-09-16

### Changed
- Update migration-mode check.

## 2.1.3 - 2025-07-16

### Changed
- Update English translations.

## 2.1.2 - 2025-05-01

### Fixed
- Fix an error when importing nodes using FeedMe. (thanks @yakmoose).

## 2.1.1 - 2024-09-07

### Changed
- Improve validation message when maximum nodes per level is set (for Craft 4.11+ and 5.3+).

## 2.1.0 - 2024-07-21

### Changed
- Now requires Craft 4.5.0+.

### Fixed
- Fix an error when moving nodes between levels with level-limits set.

## 2.0.28 - 2024-06-16

### Changed
- Update non-English translations.
- Update English translations.
- Element-based nodes now have their status synced to the linked-to element.

### Fixed
- Fix case sensitivity checks for active state of nodes.
- Fix node-update checks for element nodes checking against drafts.

## 2.0.27 - 2024-03-18

### Fixed
- Fix an issue with Node elements not being correctly displayed in element indexes, outside of navigation-editing contexts.

## 2.0.26 - 2024-03-04

### Fixed
- Fix order of operations when uninstalling the plugin.

## 2.0.25 - 2024-01-30

### Added
- Add support for active node state when using non-query string pagination.

### Fixed
- Fix icon alignment for nodes when new window or title override is set.

## 2.0.24 - 2024-01-06

### Fixed
- Fix not being able to manage navigations with `bypassProjectConfig` enabled.
- Fix the “Edit” button on nodes not appearing after saving a node.

## 2.0.23 - 2023-12-08

### Added
- Add `navigation/navs/fix-sites` console command to fix missing `navigation_navs_sites` entries for failed Craft 3 > 4 migrations.

### Changed
- Change max-level check when moving elements to base-plugin for performance.
- Swap `hasDescendants` with `children` to make use of eager-loading performance.

### Fixed
- Fix element node modal’s site not changing to the same site as the navigation.
- Fix validation checks when moving nodes between levels.
- Fix an error when adding elements to a navigation.
- Fix the “Edit” button on nodes not appearing after saving a node.

## 2.0.22 - 2023-10-25

### Added
- Add Markdown support for navigation intstructions.

### Fixed
- Fix being able to circumvent max nodes level settings when moving nodes in the structure.
- Fix custom UI for element index showing when viewing Nodes outside of Navigation.

## 2.0.21 - 2023-09-08

### Added
- Add the ability to use `NodeQuery` objects in all `craft.navigation.*` Twig calls.
- Add missing french translations. (thanks @pascalminator).

### Fixed
- Fix element fields not saving correctly in Craft 4.4+.
- Fix some custom field values not saving correctly.
- Fix an error when restoring a deleted nav.

## 2.0.20 - 2023-08-09

### Added
- Add `aria-current=“page”` to `craft.navigation.render()`.
- Add `Node::getCurrent()`.

### Fixed
- Fix an error when running `resave/navigation-nodes`.

## 2.0.19 - 2023-07-11

### Added
- Add `NodeType::beforeSaveNode`.
- Add `NodeType::getDefaultTitle`.

### Fixed
- Fix Site not not using the site name as the default title.

## 2.0.18 - 2023-05-27

### Fixed
- Fix incorrect sources for element nodes in the element slide-out.
- Fix when editing an existing navigation, being unable to pick site-specific elements (for element nodes).

## 2.0.17 - 2023-03-21

### Changed
- Improve querying nodes performanc for large sites (with a large project config).

### Fixed
- Fix an error when adding new nodes for large navigations.
- Fix search and sort filters showing when editing a navigation.
- Fix a JS error for users with the control panel set to a language containing special characters, and when switching sites when editing nodes.
- Fix being unable to delete a navigation from the edit screen.

## 2.0.16 - 2023-01-06

### Changed
- Only admins are now allowed to access plugin settings.

### Fixed
- Fix a Craft 3 > Craft 4 migration.

## 2.0.15 - 2022-12-14

### Fixed
- Fix an error when switching node types to non-elements.

## 2.0.14 - 2022-12-03

### Fixed
- Fix an issue where `navigation_sites` database entries weren’t being created correctly.

## 2.0.13 - 2022-11-22

### Fixed
- Fix an issue where `navigation_sites` database entries weren’t being created correctly for Craft 3 > Craft 4 upgrades.

## 2.0.12 - 2022-11-21

### Changed
- Element nodes now throw a validation error when a linked element is not selected.

### Fixed
- Fix an issue where empty custom attributes would create invalid HTML.

## 2.0.11 - 2022-11-09

### Added
- Add “Edit Nodes” button when editing a navigation’s settings.

### Fixed
- Fix validation not working correctly when setting “Max Levels”, “Max Nodes” or “Max Nodes per Level”.
- Fixed PHP errors that could occur when executing GraphQL queries.
- Fix GraphQL queries on a Navigation field when no navigation is chosen returning incorrect nodes.

## 2.0.10 - 2022-10-28

### Fixed
- Fix an error when migrating from 2.0.8.

## 2.0.9 - 2022-10-28

### Added
- Add the ability to set "Propagation Method" on navigations, to include site group, or language-specific propagation settings.
- Add “Max Nodes per Level” navigation setting to control the number of nodes per-level.
- Add ability to duplicate navigation.
- Add error-handling for GraphQL queries when the schema didn’t allow querying on linked element types.

### Changed
- Nodes are propagated to all enabled sites for the navigation by default (for multi-sites).
- When changing the "Propagation Method" for navigations, nodes are now re-saved via a queue job, to assist with large navigations.

### Fixed
- Fix some issues with node propagation.
- Fix element actions not appearing due to Craft 4.3 changes.

### Removed
- Removed A&M Nav and Navee Craft 2 migrations, as these are no longer applicable in Craft 4.

## 2.0.8 - 2022-10-25

### Added
- Add support for GraphQL querying on Navigation field within other elements.

## 2.0.7 - 2022-10-17

### Added
- Add the ability to set conditions on navigation field layout attributes and fields depending on node type.
- Add `element` and `elementType` to breadcrumb items.
- Add back `link` attribute for breadcrumbs.

### Changed
- Set dirty attributes for track changes when saving a node.

### Fixed
- Fix an error when saving a node, when switching its type.
- Fix a formatting issue when saving nodes and the toast notification.
- Fix the “Parent” value resetting after adding a node.

## 2.0.6 - 2022-09-25

### Changed
- Revamp `breadcrumbs()` function to include non-elements.

### Fixed
- Fix incorrect node/list names for `gatsby-source-craft` plugin.
- Fix reordering a navigation with `bypassProjectConfig` enabled.
- Fix deleting a navigation with `bypassProjectConfig` enabled.
- Fix a Craft 3 migration error when navigations contain no site settings.

## 2.0.5 - 2022-08-31

### Added
- Add migration to fix non-multi-site’s not being enabled.

### Fixed
- Fix a Craft 3 migration issue where site-specific navigations weren’t marked as enabled.
- Fix an error running `resave` console commands.

## 2.0.4 - 2022-08-25

### Added
- Add site dropdown to navigation index.
- Add missing English Translations.

### Fixed
- Fix `getSiteIds()` not returning correctly for just the enabled sites.
- Fix an error when uninstalling.

## 2.0.3 - 2022-07-02

### Added
- Changes from 1.4.27.

## 2.0.2 - 2022-06-01

### Fixed
- Fix an error when migrating non-multisites from Craft 3.
- Fix incorrect permission check for structure items, when editing nodes.
- Fix an error when trying to fetch parent nodes for a non-multi-site install when editing nodes.

## 2.0.1 - 2022-05-18

### Added
- Added `active`, `target` and `element` items to `buildNavTree`.
- Added French translation (thanks @pascalminator).
- Added `hasChildrenClass` setting to `navigation.render`. Now also includes a `nav-children` class on `<li>` elements that have children.

### Changed
- Using `navgation.render()` now uses eager-loading by default.
- Move `Add a …` strings to `navigation` translation strings.

### Fixed
- Fixed missing instruction text when editing a navigation.
- Fixed `node.hasActiveChild` returning `true` incorrectly.

## 2.0.0 - 2022-05-06

### Added
- When editing nodes, you can now toggle the status of nodes, view trashed nodes, and restore nodes.
- When editing nodes, you can now duplicate, duplicate with descendants, delete, delete with descendants with multiple nodes.
- When editing nodes, you can now add UI elements to node layouts.
- Added the ability to set the default placement of new nodes, when adding them to a navigation.
- Added the ability to set the color for custom nodes and registered elements, which show as the color indicator on the type of node in the navigation builder.
- Add nested node support for Feed Me.
- Add checks for registering events for performance.
- Add `project-config/rebuild` support.
- Add `archiveTableIfExists()` to install migration.

### Changed
- Now requires PHP `8.0.2+`.
- Now requires Craft `4.0.0+`.
- Now requires Navigation `1.4.24` in order to update from Craft 3.
- Redesigned UI for editing navigation nodes.
- When editing nodes, toggling the site is much quicker.
- When editing nodes, we now lazy-load collapsed nodes to improve performance.
- Editing nodes is now performed through slide-out menu, instead of HUD. This gives users much more room to edit content.
- Editing nodes now properly supports multi-tabs for custom fields and UI elements.
- All node attributes are now native fields. They can be included or excluded as needed, with the bonus of supporting conditions (show certain attributes based on user permissions). This can help simplify and streamline editing nodes for  users.
- When editing nodes, URL Suffix, Classes and Custom Attributes are now in an "Advanced" tab.
- Changed `Node::isManual()` to `Node::isCustom()`.
- Custom URL nodes are now a Node Type - `verbb\navigation\nodetypes\CustomType`.
- Rename base plugin methods.
- Support new `DefineElementInnerHtmlEvent` event for modifying element index html.

### Fixed
- Fix an error with GraphQL.
- Fix an error with incorrect NodeType casting.
- Fix an error if Commerce is is enabled, but doesn’t exist.
- Fix some scenarios in the navigation builder, when you were unable to nest nodes under another node, or be able to un-nest.
- Fix an error when trying to set a new nodes parent.
- Fix a nested node having its level reset when saving.
- Fix another legacy site settings check.
- Fix custom node’s URLs being blank.
- Fix an error with Feed Me beta.
- Fix icon alignment for node table rows.
- Fix being unable to save non-element type nodes.
- Fix lack of checking for node element in some places.
- Fix an error when trying to create a navigation on a non-multi-site.

### Removed
- Removed `NodeType::hasClasses()` and `NodeType::hasAttributes()` which are now controlled by native fields.

## 1.4.31 - 2022-11-21

### Fixed
- Fix an issue where empty custom attributes would create invalid HTML.

## 1.4.30 - 2022-10-28

### Fixed
- Fix URL Suffix setting not being reset when changing from an element to non-element node type.

## 1.4.29 - 2022-10-25

### Added
- Add support for GraphQL querying on Navigation field within other elements.

## 1.4.28 - 2022-07-15

### Fixed
- Fix an error when resaving nodes for a site.

## 1.4.27 - 2022-07-02

### Fixed
- Fix partial URLs incorrectly marked as active `/newsletter` and `/news`.
- Fix duplicated nodes when not propagating nodes, when a new site is enabled in the nav settings, and existing nodes already exist.

## 1.4.26 - 2022-04-23

### Fixed
- Fix fetching element sources when rendering nodes (causing of many things, user temporary upload folders to be created) and improve performance.
- Fix SQL query error when trying to restore trashed nodes for a nav.

## 1.4.25 - 2022-04-06

### Added
- Add more error handling to navigation migrations.
- Add `resave/navigation-nodes` CLI command to resave nodes in bulk.

### Changed
- Improve performance of `node->url`.

### Fixed
- Fix an error with Navee migration and parent nodes.
- Fix `linkAttributes()` not merging in attributes defined in the control panel for the node, with template attributes
- Fix an error when migrating navigations from A&M Nav or Navee regarding enabled sites.

## 1.4.24 - 2022-01-22

### Fixed
- Fix when turning on node propagation, node elements aren't re-saved in each site (for multi-sites).
- Fix an error when turning off node propagation, which would effect all navigation nodes, instead of the navigation being edited.

## 1.4.23 - 2021-12-31

### Fixed
- Fix custom node types not having their class set correctly in the control panel.
- Fix validation errors not appearing when saving a navigation.

## 1.4.22 - 2021-10-30

### Changed
- Now requires Craft 3.6.0+.

### Fixed
- Fix Navee migration, where nodes weren't maintaining their structure. (thanks @iainsaxon).
- Fix GraphQL generator issues in some cases (Gatsby Helper).
- Fix an error with Gatsby Helper plugin.
- Fix when deleting navigations their nodes not being marked as deleted, on a multi-site, without node propagation disabled.

## 1.4.21 - 2021-08-25

### Fixed
- Improve `displayName` twig function.
- Fix an error when saving a linked element, when the node was deleted.

## 1.4.20 - 2021-07-19

### Fixed
- Fix HUD overflow issue for some plugins (Icon Picker).
- Fix an error when propagating elements on multi-sites, where navigation nodes didn’t support the site an element is propagating into.

## 1.4.19 - 2021-07-10

### Fixed
- Fix an error when saving settings for the first time. (thanks @boboldehampsink).

## 1.4.18 - 2021-06-20

### Fixed
- Fix when turning off node propagation, duplicate nodes would occur.
- Fix when turning off node propagation, the node hierarchy and order would be incorrect.
- Fix nodes not propagating correctly when a navigation was turned on. Nodes should only be duplicated when turned **off**.

## 1.4.17 - 2021-06-05

### Changed
- Improve query performance for large sites (with a large project config). Typically a 50-70% improvement in rendering speed.

### Fixed
- Fix `navHandle` and `navName` for GraphQL producing errors.

## 1.4.16 - 2021-05-08

### Added
- Add edit structure authorize to save node controller action.
- Add validation rules for navigations to ensure at least one site is enabled, for multi-site installs.

### Fixed
- Fix an error when adding a new site, and propagating nodes.
- Fix an error when saving a site node.
- Fix querying navigation nodes with GraphQL with only “View all navigations” schema permissions set.
- Fix `getActiveNode()` no matching a node if the current URL contained a query string.
- Fix potential error when non-element type nodes have element information leftover.

## 1.4.15 - 2021-03-13

### Fixed
- Fix an error when trying to view the default navigation, if the user didn’t have permission to access the primary site.
- Fix an error that would occur when switching an element node to a non-element node (Entry to Passive).
- Fix type label not updating when switching to a different node type.

## 1.4.14 - 2021-03-04

### Fixed
- Fix `nodeUri` returning the incorrect value for multi-sites with GraphQL.
- Fix when no site selected, the primary site not being used when editing a navigation.
- Fix when selecting element nodes on multi-sites, the element selector modal now defaults to the currently editing site.

## 1.4.13 - 2021-01-26

### Fixed
- Fix passive nodes being marked as active.
- Ensure active state checks only check against nodes with URLs.
- Fix potential error with GraphQL and querying `customAttributes` and `data`.

## 1.4.12 - 2021-01-15

### Added
- Add support for [Gatsby Helper](https://github.com/craftcms/gatsby-helper).

### Fixed
- Fix “Clear Nodes” clearing the primary site’s nodes, instead of the currently-editing site’s nodes.
- Fix incorrect redirect when clearing nodes.
- Fix when disabling propagation, node levels weren’t being retained and resetting to the root level.

## 1.4.11 - 2021-01-14

### Fixed
- Fix for non-absolute, non-root-relative nodes not getting their active state set correctly.

## 1.4.10 - 2020-12-22

### Fixed
- Fix `getSupportedSites()` for a node always returning all sites.

## 1.4.9 - 2020-12-15

### Added
- Add `node.isSite()` and `node.isPassive()`.

### Fixed
- Fix a potential error during migration, where a “All elements must have at least one site associated with them” warning might appear.
- Fix an error when trying to edit a navigation with no enabled sites.

## 1.4.8 - 2020-12-11

### Fixed
- Fix `EVENT_REGISTER_GQL_SCHEMA_COMPONENTS` error when running Navigation on Craft 3.4.x sites.
- Fix showing sites where a user might not have permission to access.
- Fix when setting a navigation to not propagate nodes, existing nodes should be created for new sites.

## 1.4.7 - 2020-12-07

### Fixed
- Fix node type not persisting to a custom URL when editing a node (again).

## 1.4.6 - 2020-12-07

### Changed
- Navigation node queries via GraphQL are now no longer automatically included in the public schema.

### Fixed
- Fix node type not persisting to a custom URL when editing a node.
- Fix nodes propagating to all user-enabled sites, instead of the site a navigation is enabled for.

## 1.4.5 - 2020-12-02

### Fixed
- Fix potential issue with Feed Me throwing errors when not installed or found.
- Fix node type dropdown in node edit modal not showing the correct enabled node types.

## 1.4.4 - 2020-11-29

### Changed
- Node field layout designer no longer allows tabs of fields.

### Fixed
- Fix error when accessing navigation nodes for a navigation that was not enabled.
- Fix list of editable navigations not being correct, when editing a navigation. This could cause loading the incorrect (un-editable) nav in some instances.
- Fix node custom fields not showing overrides (label, instructions) as defined in the field layout designer.

## 1.4.3 - 2020-11-16

### Added
- Add `hasUrl()` node query param.

### Fixed
- Fix element permissions for navigations not working correctly for non-english users.
- Allow navigation instructions to include line-breaks.

## 1.4.2 - 2020-11-03

### Added
- Add support for all registered elements, including third-party ones that support `hasUris`. Element support can be managed in the navigation settings.
- Add URL for element nodes when hovering over the node type.
- Add URL for element nodes in node edit modal.

### Changed
- Refactor render template to use Twig `attr` function for cleaner templates.

### Fixed
- Fix unnecessary empty attributes being outputted when using `craft.navigation.render()`.

## 1.4.1 - 2020-10-20

### Fixed
- Fix unnecessary additional queries for nodes.

## 1.4.0 - 2020-10-18

### Added
- Significantly improved performance when adding multiple nodes at once.
- Add passive node type. Perfect for headings, dividers or other UI-related nodes that don't have a URL.
- Add “Clear Nodes” button when editing navigations.
- Add “Settings” button when editing navigations.
- Add Permissions to navigations, allowing specific sections/groups/volumes/etc to be enabled to add elements from.
- Add Enable/Disable for each node type for navigations. Allows easier customising of available nodes to add from.
- Add Feed Me support. Navigation nodes can now be imported using Feed Me.
- Add site settings to navigations, to control which sites can have the navigation enabled for.
- Add `hasAttributes` function to node types.

### Changed
- Removed `disabledElements` config setting. This is now managed at the plugin level.

### Fixed
- Fix active node checking when special characters are in URLs.
- Navee migration is now complete, handling migrating nested nodes.
- Fix modal node editor not respecting node type settings for field options available to edit.
- Fix adding multiple nodes at once often being added out of order.

## 1.3.31 - 2020-09-29

### Added
- Add `propagateSiteElements` config setting to help with multi-site menus. Navigation will use the equivalent element for each site automatically for multi-site menus. But you might want to pick specific elements across your sites, and have them the same across all your navigations.

## 1.3.30 - 2020-09-27

### Fixed
- Fix homepage entry active state check when outputting multiple different sites navs on a single site.
- Fix error when trying to get the active state for a node with an empty URL.
- Fix custom attributes in GraphQL not returning an object.

## 1.3.29 - 2020-09-16

### Fixed
- Fix detection of active parameter on multi-site setups.
- Fix nodes being unlinked to their element in some special circumstances.

## 1.3.28 - 2020-08-31

### Changed
- For site nodes, the trailing slash is now trimmed for the site URL.

### Fixed
- Fix node being marked as active for partial matches where the URLs contain the same words.
- Fix default site when editing a nav to be the first editable for a user.

## 1.3.27 - 2020-08-20

### Fixed
- Fix edit menu button showing with `allowAdminChanges = false`.
- Fix overflow in model node edit window, effecting some custom fields.

## 1.3.26 - 2020-08-14

### Fixed
- Fix active-state check for nodes, which weren't catering for multi-sites with a sub-directory in their base url.

## 1.3.25 - 2020-08-11

### Fixed
- Update `node->uri` to `node->nodeUri`, prevents URI issues when saving elements.
- Update migration to log potential errors.

## 1.3.24 - 2020-08-10

### Added
- Add settings button when editing a navigation.
- Add `uri` property to node.

### Fixed
- Fix incorrect translation for settings in navigation index.
- Fix `elementSiteId` error caused by Craft 3.5 changes.

## 1.3.23 - 2020-08-05

### Fixed
- Fix `elementSiteId` not saving for nodes in Craft 3.5+.
- Fix deprecation notice for `enabledForSite`.

## 1.3.22 - 2020-07-22

### Fixed
- Fix custom node types with `hasTitle = false`.
- Fix custom node types with long names in the CP.
- Ensure the the primary site is selected when editing a nav, rather than the first editable nav.

## 1.3.21 - 2020-06-24

### Fixed
- Fix element still being referenced for a node when switching it to a custom URL..

## 1.3.20 - 2020-06-22

### Added
- Add `getModalHtml` for custom node types.

### Fixed
- Fix JS errors when there are multiple custom node types.
- Ensure custom node types have their node set, as early as possible.
- Ensure custom node types save the url property.

## 1.3.19 - 2020-06-06

### Fixed
- Fix JS error when editing navigations.

## 1.3.18 - 2020-06-05

### Fixed
- Fix checking to see if Commerce is installed to enable products.

## 1.3.17 - 2020-06-02

### Fixed
- Fix incorrect site being selected when editing a nav.

## 1.3.16 - 2020-05-29

### Fixed
- Fix site dropdown selection not persisting from element indexes

## 1.3.15 - 2020-05-20

### Fixed
- Fix `activeNode` taking into account the suffix for a URL. Active nodes will now return regardless of the defined suffix.
- Fixed deprecation error on `buildNavTree `. (thanks @jaydensmith).

## 1.3.14 - 2020-05-11

### Fixed
- Fix site URL errors on Craft 3.5 beta.

## 1.3.13 - 2020-04-28

### Fixed
- Fix custom URL getting overwritten when selecting elements in custom fields.

## 1.3.12 - 2020-04-18

### Added
- Allow `getActiveNode()` to include option to match against children being active.

## 1.3.11 - 2020-04-16

### Fixed
- Fix logging error `Call to undefined method setFileLogging()`.

## 1.3.10 - 2020-04-15

### Changed
- File logging now checks if the overall Craft app uses file logging.
- Log files now only include `GET` and `POST` additional variables.

## 1.3.9 - 2020-04-14

### Fixed
- Use `getBaseUrl()` for parsing Site node type URLs.
- Fix sort order not persisting when saving navs.
- Fix custom attributes rendering incorrectly when using `node.link`.

## 1.3.8 - 2020-04-02

### Fixed
- Ensure plugin project config is removed when uninstalling.
- Fix incorrect permissions being enforced for new navs.

## 1.3.7 - 2020-03-30

### Changed
- Refactored `getLink()` and pass classes and custom attribute values through `renderObjectTemplate()`. (thanks @jaydensmith).

### Fixed
- Hide nav settings URL if the user doesn’t have permission.
- Fix malformed UTF-8 characters when adding a node.

## 1.3.6 - 2020-02-24

### Changed
- Ensure saving node’s URL is kept raw, and not the generated URL.
- Allow Twig to be used in node’s URLs, so you can use for example `{{ siteUrl('blog') }}` for site-specific URLs.

### Fixed
- Add element site menu to node editor HUD. (thanks @steverowling).
- Fix double escaping of nav titles in vue admin tables. (thanks @steverowling).

## 1.3.5 - 2020-02-12

### Fixed
- Fix potential fatal error when upgrading from previous Craft/plugin versions.

## 1.3.4 - 2020-02-11

### Added
- Add more functionality to node types, now fully-featured!
- Add Site node type, for selecting whole sites, and using their Base URL.

### Fixed
- Fix error for site node types when propagating.
- Bring gql implementation up to speed.
- Fix JS error when adding a manual node.

## 1.3.3 - 2020-02-05

### Fixed
- Fix disabled state incorrectly showing when saving a node.
- Fix Navee migration.

## 1.3.2 - 2020-02-03

### Fixed
- Fix migration issues when other migrations save elements.

## 1.3.1 - 2020-02-01

### Changed
- Revert behaviour of URL generation. No longer enforce the use of Craft’s `url()` function when generating URLs for nodes.

## 1.3.0 - 2020-01-29

### Added
- Craft 3.4 compatibility.

## 1.2.4 - 2020-01-09

### Fixed
- Fix empty URL being overridden.
- Change url to use `siteUrl` instead of `url`.

## 1.2.3 - 2020-01-09

### Fixed
- Fix error thrown when saving a node's element in some cases.

## 1.2.2 - 2020-01-09

### Fixed
- Fix missing `displayName` twig function.
- Fix project config issue with `maxNodes`.

## 1.2.1 - 2020-01-09

### Fixed
- Fix GraphQL issue when querying children.

## 1.2.0 - 2020-01-08

### Added
- Add custom field support for navigation nodes. Add any additional fields to each node! (thanks @jaydensmith).
- Allow swapping of an element in the HUD for a node, once the node has been created.
- Add feature to switch node type for existing nodes. Makes it easy to switch from Entry to Custom URL.
- Add GraphQL support. See [docs](https://verbb.io/craft-plugins/navigation/docs/developers/graphql).
- Add custom node types. The ability to define your own custom type of nodes. See [docs](docs/developers/extensibility#node-types).
- Add custom attributes for nodes. Define your own attributes (think `data-scroll`, etc) attached to the anchor tag for each node.
- Add URL suffix for nodes - in case you want to add `#example` or `?some-query=value` to element URLs.
- Add max nodes option for navs to limit the number of nodes in a nav.
- Add separate user permissions for create/edit/delete navs.

### Changed
- Run non-full URLs through Craft's `url()` function. This will help defining relative URLs, so they don't always need to begin with a `/`.

## 1.1.14.1 - 2019-11-27

### Fixed
- Fix pesky debug output!

## 1.1.14 - 2019-11-27

### Added
- Add Navee migration + add panels to settings.
- Add `EVENT_NODE_ACTIVE`.
- Add `disabledElements` to disable certain element from being added to navs.
- Add getAllNavs(). Thanks @lewisjenkins.

### Fixed
- Update permissions to act correctly.
- Fix potential error when deleting nodes.
- Improve save-element checks for elements that have a URL.
- Fix being unable to create new nav with the same handle as a deleted one.

## 1.1.13 - 2019-07-24

### Added
- Add better multi-site handling to A&M nav migration.

### Changed
- Hide the “Parent” select field when the nav’s max levels are 1.
- Update node propagation to use `getSupportedSites()`.

### Fixed
- Fix error when saving a nav in some instances.
- Fix lack of permission enforcement for navs.
- Fix type mismatch error on PostgreSQL. (thanks @boboldehampsink).

## 1.1.12 - 2019-05-15

### Added
- Add `craft.navigation.getNavById()`.
- Add `craft.navigation.getNavByHandle()`.
- Add feedback to A&M nav migration.

### Changed
- Min requirement to Craft 3.1.x.

### Fixed
- Fix A&M migration not using the sites’ language to match nodes on.

## 1.1.11 - 2019-03-19

### Fixed
- Fix not being able to edit nodes with `allowAdminChanges` enabled.
- Fix error when propagating a manual node in a multi-site setup.

## 1.1.10 - 2019-03-17

### Fixed
- Fix schema version check in migration.
- Ensure navs are read-only when `allowAdminChanges` is true.

## 1.1.9.1 - 2019-03-15

### Fixed
- Fix migration issue, caused in some instances.

## 1.1.9 - 2019-03-15

### Added
- Add override notice for settings fields.
- Support for project config.

### Fixed
- Fix linked element URL query to afterPrepare().
- Fix error when deleting nodes.
- Fix Postgres error for querying linked element URLs.

## 1.1.8 - 2019-03-10

### Added
- Add `craft.navigation.tree()`.

### Changed
- Remove `elementSiteId` and refactor linked element’s siteId handling.
- Removes the need to create individual elements for each node when propagating is true.
- Better way to store the linked element’s siteId, via the node’s slug.

### Fixed
- Fix errors when adding multiple site-enabled nodes to a nav.
- Better validation when trying to create a nav with a duplicate handle.

## 1.1.7.3 - 2019-03-07

### Fixed
- Fix migration a little more.

## 1.1.7.2 - 2019-03-07

### Fixed
- Fix navigation field to use handle.
- Add migration for IDs or Nav models saved for content.

## 1.1.7.1 - 2019-03-07

### Fixed
- Fix string being passed to `getNavById()`, no need to be that strict.

## 1.1.7 - 2019-03-07

### Changed
- Improved the field to return the navigation model.

## 1.1.6 - 2019-03-03

### Fixed
- Remove A&M Nav migration from install, where it can produce an error in some circumstances.

## 1.1.5 - 2019-02-27

### Added
- Add `node.target` to return either `_blank` or an empty string if the node should open in a new window.

## 1.1.4 - 2019-02-24

### Added
- Add permissions for navs.
- Support aliases in custom URL.

### Fixed
- Fix node titles’s not propagating correctly for nodes.

## 1.1.3 - 2019-02-11

### Fixed
- Fix error thrown on new installs (missing db column).

## 1.1.2 - 2019-02-10

### Fixed
- Fix node level not being applied on new nodes.
- Fix not being able to see new nodes after all have been removed in the CP.
- Fix sortOrder not being set for new navs.
- Fix `getActiveNode()` reporting back parent as active.
- Allow `getActiveNode` to use query criteria.

## 1.1.1 - 2019-02-09

### Fixed
- Fix migration issue for new installs.

## 1.1.0 - 2019-02-09

### Added
- Add navigation field.
- Added classes to `node.link`.
- Add new window and class indicators to nodes in CP.
- Add indicator of custom title for nodes in the CP.
- Add instructions to nav.
- Add A&M Nav migration.
- Added translatable icon to title.

### Fixed
- Fix error when deleting elements in a multi-site.
- Fix node’s being active when they shouldn’t be (matching URLs too early).
- Refactor multi-site propagation of nodes.
- Fix node-type display issues when dragging node in CP.
- Fix not fetching URL for elements that aren’t localised (assets).

## 1.0.18 - 2018-12-06

### Added
- Added `hasActiveChild` to node, for use when not using the `{% nav %}` twig tag.

### Fixed
- Fix migration issue from 1.0.16.1 to 1.0.17.2.

## 1.0.17.2 - 2018-11-25

### Fixed
- Fixed error in migration.

## 1.0.17.1 - 2018-11-24

### Fixed
- Fix migration from 1.0.17 in multi-site.

## 1.0.17 - 2018-11-23

### Fixed
- Fix some elements not having their elementSiteId set, causing multi-site navs to have no URLs.

## 1.0.16.1 - 2018-11-15

### Fixed
- Fix error thrown from console or queue requests when updating elements (for reals).

## 1.0.16 - 2018-11-15

### Fixed
- Fix error thrown from console or queue requests when updating elements.

## 1.0.15 - 2018-11-13

### Fixed
- Fix SQL errors thrown for new installs.

## 1.0.14 - 2018-11-12

### Fixed
- Fix error thrown on homepages.

## 1.0.13 - 2018-11-11

### Changed
- Massive performance improvements, lowering database queries by 98% and rendering speed to two-thirds the time.
- Added `elementSiteId` for all nodes for better site-specific linked element handling.

## 1.0.12 - 2018-10-03

### Fixed
- Fixed a 404 issue due to incorrect URL when editing a nav's nodes.
- Fixed a multi-site issue where the primary site's nodes were being shown, even if the user didn't have permission to edit those nodes.
- Improved handling of pre-selecting localStorage siteId's (when already selecting a site from an element index).

## 1.0.11 - 2018-09-27

### Added
- Add attributes item to object for `render()` tag.
- Add translation for `enabledForSite` (thanks @Saboteur777).

### Fixed
- Ensure nodes are propagated to newly-created sites (if set to propogate nodes in nav settings).
- Adds support for detecting and updating the site id based on changes made when editing entries. (thanks @lemiwinkz).

## 1.0.10 - 2018-09-17

### Fixed
- Trim trailing slash in getActive method when addTrailingSlashesToUrls.
- Add `enabledForSite` functionality to allow nodes to be enabled/disabled per site.
- Fix error that could occur when trying to add a new node on a multi site setup.
- Refactor `render()` variables to be cleaner and prevent `activeClass` error.
- Fix `node.link` not working with the newWindow option set.

## 1.0.9 - 2018-08-28

### Fixed
- Fix missing column for propagateNodes in install (whoops).

## 1.0.8 - 2018-08-27

### Fixed
- Fix migration potentially not firing for propagateNodes.

## 1.0.7 - 2018-08-27

### Fixed
- Fix error thrown when not setting 'Propagate nodes'.

## 1.0.6 - 2018-08-26

### Added
- Added `propagateNodes` nav setting.
- Added `getNavByHandle()`.
- Added `activeClass` to `render()` function.
- Added `getActiveNode()`.

### Changed
- Remove required URL for manual node.

### Fixed
- Fix lack of element registration.
- Fix navigation’s maxLevels not working after changing or adding elements to the nav.
- Improve active state on homepage.

## 1.0.5 - 2018-08-15

### Added
- Added `breadcrumbs()` functionality.
- Hungarian translations added (thanks to @Saboteur777).

### Fixed
- Fix manual links and active state.

## 1.0.4 - 2018-08-06

### Fixed
- Fix parent select not always keeping value after adding a new node.
- Remove leftover test values in manual node settings.
- Fixed an error which could prevent the plugin from installing on PostgreSQL.

## 1.0.3 - 2018-07-27

### Fixed
- Fix being unable to fetch elements that are only in a non-primary site
- Fix homepage being set to active on child page.
- Fix deprecated notice.

## 1.0.2 - 2018-07-18

### Changed
- Modified active class to set the active class based on the current URL used.

### Fixed
- Fix `render()` method not resetting into template mode (thanks @billythekid).
- Fix node parent not being active when child node is.

## 1.0.1 - 2018-07-17

### Fixed
- Fix missing alias name for prefixed tables (thanks @qbasic16).
- Fix nodes saving URL for elements in some cases.

## 1.0.0 - 2018-07-13

- Initial release.
