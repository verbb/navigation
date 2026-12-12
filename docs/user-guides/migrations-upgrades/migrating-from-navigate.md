# Migrating from Navigate

If your Craft site runs [Navigate](https://plugins.craftcms.com/navigate) (`studioespresso/craft-navigate`), Navigation can copy menus and node structure without modifying Navigate data.

## Prerequisites

1. Install **both** Navigate and Navigation on the same Craft site.
2. Back up your database and project config.
3. Run the migration on staging first.

## Control Panel

1. Go to **Navigation → Settings**.
2. Under **Migrations**, choose **Navigate**.
3. Select the menus to migrate (or choose **All**).
4. Optionally enable **Skip existing handles** to leave matching handles out of the import instead of creating additional menus with suffixed handles.
5. Click **Migrate Menus** and review the per-menu output log. Click **Done** when finished.

## Console

```bash
# All Navigate menus
php craft navigation/migrate/navigate

# Specific handle(s)
php craft navigation/migrate/navigate --handle=mainMenu,footerMenu

# Skip menus whose handles already exist in Navigation
php craft navigation/migrate/navigate --skip-existing
```

## What Is Migrated

| Navigate | Navigation |
| --- | --- |
| Navigations and handles | Menu name, handle, site settings |
| Entry, category, asset nodes | Matching element-backed node types |
| Custom URL nodes | `Custom` node type |
| Nested structure | Parent/child tree preserved |
| Node CSS classes, new window | `classes`, `newWindow`, `customAttributes` |
| Max levels | Menu `maxLevels` |

If an element-backed node no longer has a resolvable linked element, it is converted to a **Custom URL** node and a warning is logged.

## Manual Follow-Up

| Navigate feature | Notes |
| --- | --- |
| **Multi-site trees** | Only the primary site’s tree is migrated, or another site’s when the primary site has no nodes. Review other sites manually |
| **Class preset dropdown** | Not migrated — use node custom fields or template logic |
| **Template output** | Replace Navigate Twig helpers with Navigation `render()` or custom templates |
| **Environment variables and aliases in custom URLs** | Copied as they are. Navigation doesn’t expand values such as `$PRIMARY_SITE_URL/contact` or `@web/contact`, so these links won’t work until you replace them with a relative path such as `/contact` or a [site token](/feature-tour/node-types#enter-a-url) such as `{site.baseUrl}contact`. The migration log lists each one. |

## Handle Collisions

When a Navigation menu with the same handle already exists, the migrator creates a new menu with a numeric suffix (for example `mainMenu1`).
