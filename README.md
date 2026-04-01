# CPT for WPMM

A WordPress plugin that provides a no-code admin interface for registering Custom Post Types, taxonomies, and meta fields — then exposes them to a React Native app via a single dynamic manifest endpoint.

---

## Features

- **CPT Creator** — create and manage Custom Post Types, taxonomies, and custom fields entirely from the WordPress admin, no code required.
- **Manifest endpoint** — `GET /wp-json/wpmm/v1/config` returns a structured JSON document describing your site's CPTs, taxonomies, field schemas, and capabilities. Your mobile app reads this once to auto-configure itself.
- **Managed vs. discovered post types** — CPTs you define in the CPT Creator are returned with full field metadata. Other REST-enabled CPTs (registered by themes or third-party plugins) are surfaced separately as read-only, so the app always knows what it can and can't manage.
- **Bricks Builder integration** — WPMM-managed fields are registered in the Bricks Dynamic Data picker under the *CPT for WPMM* group, making them discoverable without knowing raw meta key names.
- **Site capability detection** — the manifest reports Application Password availability, WooCommerce, ACF, media upload permissions, and Bricks version so the app can adapt its UI at runtime.

---

## Requirements

| Requirement | Minimum |
|---|---|
| WordPress | 5.6 |
| PHP | 7.4 |

---

## Installation

1. Upload the `cpt-for-wpmm` folder to `wp-content/plugins/`.
2. Activate the plugin from **WordPress Admin → Plugins**.
3. Navigate to **CPT for WPMM → Custom Post Manager** to start creating post types.

---

## Usage

### Creating a Custom Post Type

1. Go to **CPT for WPMM → Custom Post Manager**.
2. Fill in the post type label, singular label, and slug.
3. Add custom fields — supported types: `text`, `textarea`, `url`, `number`, `boolean`, `image`, `gallery`, `date`, `select`.
4. Save. WordPress rewrite rules are flushed automatically on the next request (not on every request — this is intentional for performance).

### Connecting Your App

Point your React Native app at the manifest endpoint:

```
GET /wp-json/wpmm/v1/config
```

Authenticate with a [WordPress Application Password](https://wordpress.org/documentation/article/application-passwords/) sent in the `Authorization: Basic` header. The endpoint requires at minimum the `edit_posts` capability.

### Manifest Response Structure

```json
{
  "plugin_version": "1.0.0",
  "min_app_version": "1.0.0",
  "site_name": "My Site",
  "capabilities": {
    "rest_enabled": true,
    "application_passwords": true,
    "media_uploads": true,
    "acf_active": false,
    "woocommerce_active": false,
    "woocommerce_version": null,
    "bricks_active": true,
    "bricks_version": "1.9"
  },
  "image_sizes": ["thumbnail", "medium", "large"],
  "post_types": [
    {
      "slug": "project",
      "label": "Projects",
      "label_singular": "Project",
      "rest_base": "project",
      "supports_editor": true,
      "supports_thumbnail": true,
      "supports_title": true,
      "taxonomies": ["project-category"],
      "block_types_allowed": true,
      "field_groups": [
        { "key": "project_url", "type": "url", "label": "Project URL", "required": false },
        { "key": "status", "type": "select", "label": "Status", "required": true,
          "options": [
            { "value": "active", "label": "Active" },
            { "value": "archived", "label": "Archived" }
          ]
        }
      ]
    }
  ],
  "discovered_post_types": [
    {
      "slug": "page",
      "label": "Pages",
      "field_groups": []
    }
  ],
  "taxonomies": [
    {
      "slug": "project-category",
      "label": "Project Categories",
      "label_singular": "Project Category",
      "rest_base": "project-category",
      "hierarchical": true,
      "user_can_create_terms": true,
      "post_types": ["project"]
    }
  ]
}
```

---

## Admin Pages

| Page | Description |
|---|---|
| **CPT for WPMM → Custom Post Manager** | Create and manage CPTs, taxonomies, and custom fields. |
| **CPT for WPMM → Mobile Manager** | View the manifest endpoint URL, copy it to clipboard, and inspect site capabilities and all REST-exposed post types at a glance. |

---

## Bricks Builder

When Bricks Builder is active, WPMM-managed fields are automatically registered in the Dynamic Data picker. In any Bricks template, open the Dynamic Data panel and look for the **CPT for WPMM** group — all your custom fields are listed by label. Image and gallery fields are registered with the `image` context so Bricks renders them correctly with `srcset`.

---

## Security

- The manifest endpoint requires the `edit_posts` capability. Unauthenticated requests and subscribers receive a `403`.
- Authentication is via Application Password (sent in the `Authorization` header). Cookie/nonce authentication is intentionally not required, as nonces are tied to browser sessions and would break non-browser clients.
- Bricks Builder meta keys (`_bricks_page_content_2`, `_bricks_page_header`, `_bricks_page_footer`) are protected from REST API writes — the app cannot accidentally corrupt page layouts.
- All output in admin views is escaped. All meta keys are registered with `show_in_rest: true` only for fields you explicitly define.

---

## Option Reference

| Option | Description |
|---|---|
| `wpmm_registered_cpts` | Stores all CPT, taxonomy, and field definitions created via the CPT Creator. Keyed by post type slug. |

---

## Changelog

### 1.0.0
- Initial release.
- CPT Creator with support for 9 field types.
- Dynamic manifest endpoint (`/wp-json/wpmm/v1/config`).
- Managed vs. discovered post type split.
- Bricks Builder Dynamic Data integration.
- Site capability reporting (Application Passwords, WooCommerce, ACF, media uploads).
