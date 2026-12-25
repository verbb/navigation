# Migrating from Navkit

If your Craft site runs [Navkit](https://plugins.craftcms.com/navkit?craft5) (`jainilnagar/navkit`), Navigation can copy menus and node structure without modifying Navkit data.

## Prerequisites

1. Install **both** Navkit and Navigation on the same Craft site.
2. Back up your database and project config.
3. Run the migration on staging first.

## Control Panel

1. Go to **Navigation → Settings**.
2. Under **Migrations**, choose **Navkit**.
3. Select the menus to migrate (or choose **All**).
4. Optionally enable **Skip existing handles** to leave matching handles out of the import instead of creating additional menus with suffixed handles.
5. Click **Migrate Menus** and review the per-menu output log. Click **Done** when finished.

## Console

```bash
# All Navkit menus
php craft navigation/migrate/navkit

# Specific handle(s)
php craft navigation/migrate/navkit --handle=mainMenu,footerMenu

# Skip menus whose handles already exist in Navigation
php craft navigation/migrate/navkit --skip-existing
```

## What Is Migrated

| Navkit | Navigation |
| --- | --- |
| Menus and handles | Menu name, handle, site settings |
| Entry, category, asset, product links | Matching element-backed node types |
| URL links | `Custom` node type |
| Passive links | `Passive` node type |
| Nested structure | Parent/child tree preserved |
| Node CSS classes, `target="_blank"` | `classes`, `newWindow` |
| `rel` attribute | `customAttributes` |
| Per-menu node field layouts | The menu’s node field layout, with the same custom fields |
| Node custom fields | Node field values |
| Multi-site propagation | Per-site menu settings |
| Node titles and status on each site | Per-site node titles and enabled state, including nodes that only exist on one site |

If an element-backed node no longer has a resolvable linked element, it is converted to a **Custom URL** node and a warning is logged.

## Manual Follow-Up

| Navkit feature | Notes |
| --- | --- |
| **Per-menu node field layouts** | Custom fields and Craft’s own layout elements are copied. Elements that Navkit adds to its layouts aren’t, so check each menu’s **Node Fields** after migrating |
| **Menu field layouts** | Navkit has no menu-level fields — not applicable |
| **GraphQL / template clients** | Update to Navigation's `craft.navigation.render()` or `craft.navigation.nodes()` |
| **Environment variables and aliases in custom URLs** | Copied as they are. Navigation doesn’t expand values such as `$PRIMARY_SITE_URL/contact` or `@web/contact`, so these links won’t work until you replace them with a relative path such as `/contact` or a [site token](/feature-tour/node-types#enter-a-url) such as `{site.baseUrl}contact`. The migration log lists each one. |

## Handle Collisions

When a Navigation menu with the same handle already exists, the migrator creates a new menu with a numeric suffix (for example `mainMenu1`).

## Template Mapping

```twig
{# Navkit #}
{{ craft.navkit.render('mainMenu') }}

{# Navigation #}
{{ craft.navigation.render('mainMenu') }}
```
