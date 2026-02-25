# ESIDCM Components Manager

WordPress plugin for component governance and cross-CMS rendering.

## What It Does

- Detects theme components in `wp-content/themes/<active-theme>/components/`.
- Registers dynamic shortcodes per component.
- Exposes an admin UI under `ESIDCM Components`.
- Adds a Gutenberg block (`ESIDCM Component`) with dynamic fields.
- Supports template rendering (`.html`) and native Web Components (`renderer: web_component`).
- Supports update actions from admin (`npm update`) with local component sync.

## Requirements

- WordPress 6.5+
- PHP 8.1+
- Node.js and npm available in the web runtime (for update actions)

## Field Convention

Use Drupal-aligned fields:

- `field_link`
- `field_title`
- `field_image`
- `field_image_alt`
- `field_summary`
- `field_date`
- `field_target`

## Shortcodes

- Specific: `[esidcm_card field_title="..." field_summary="..."]`
- Generic: `[esidcm_component name="card" field_title="..." field_summary="..."]`

## Gutenberg Block

1. Activate plugin.
2. Open page/post editor.
3. Insert `ESIDCM Component`.
4. Select component.
5. Fill detected fields from `.component.yml`.

## Web Components

If `.component.yml` defines:

- `renderer: web_component`
- `custom_element: esidcm-card` (or `tag:`)

the plugin renders `<esidcm-card ...></esidcm-card>` and enqueues JS/CSS.

## Compatibility Matrix

- `esidcm-demo-theme` v0.1.x-v0.2.x compatible with plugin v0.5.x

## Support

See [SUPPORT.md](./SUPPORT.md).
