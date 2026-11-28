# wp-media-collections

Enhancement to WordPress's native Media Library to organize, curate, and filter images into virtual, non-destructive **Image Collections** (WordPress 6.x+, PHP 8.1+).

## Features

### Phase 1 — Core Collections Workflow (Implemented)
* **Non-Destructive Virtual Collections:** Group images without moving files in `/wp-content/uploads/` or modifying attachment URLs. Deleting a collection removes only the collection and its membership links—never the underlying media files or `wp_posts` records.
* **Normal Upload Workflow & Direct Collection Assignment:** Upload images via WordPress's standard Media Library uploader (`upload.php`, `media-new.php`, or the `wp.media` Modal) and optionally assign uploads directly to an existing collection or create a new collection inline during upload.
* **Collection Management & Hierarchy:**
  * Collapsible **Collections** sidebar in the Media Library (`All Media`, `Uncategorized`, nested tree up to 3 levels, live search, `+ New Collection`, and non-destructive delete confirmation).
  * `wpmc_collection` hierarchical taxonomy + custom `{prefix}wpmc_collection_items` order/audit table (`dbDelta()`).
  * Supports `public` (team/editors) and `private` (creator & admins) visibility.
  * Future-ready metadata fields (`collection_type`: `static` | `smart`, `smart_rules` JSON) for Phase 2 automatic collections.
* **Add & Remove Photos:**
  * Floating **Bulk Action Bar** in Media Library Grid View for assigning/removing multiple selected images to/from collections.
  * **Collections** checklist inside `wp.media` Attachment Details for single-image assignment.
* **Media Library & Gallery Modal Filtering:**
  * Filter by collection (or `Uncategorized`) across Media Library Grid View, List View (`upload.php?mode=list`), and the `wp.media` Modal—including when selecting images for a standard WordPress **Gallery** (`core/gallery`) block.
* **REST API (`wp-json/wpmc/v1`):**
  * `GET /collections`, `POST /collections`, `PATCH /collections/{id}`, `DELETE /collections/{id}`
  * `POST /collections/{id}/items`, `DELETE /collections/{id}/items`, `PUT /collections/{id}/order`
  * Extends `/wp/v2/media`, `ajax_query_attachments_args`, and `pre_get_posts` with `wpmc_collection`, `wpmc_operator` (`IN`/`AND`), and `orderby=wpmc_collection_order`.

### Phase 2 — Automatic (Smart) Collections (Implemented)
* **Automatic Date-Rule Collections:** Create rule-based collections (`collection_type = smart`) that dynamically filter images by:
  * **Upload Date** (`wp_posts.post_date` via `WP_Query` `date_query`)
  * **Date Taken (EXIF)** (indexes `image_meta.created_timestamp` into `_wpmc_date_taken` on upload via `wp_generate_attachment_metadata` with automatic backfill for existing images)
* **Supported Conditions:** *In the last N days*, *Between dates*, *On or after*, and *On or before*.
* **Full Surface Parity:** Automatic collections (`⚡`) work across Media Library Grid View, List View, and the `wp.media` Gallery Modal.

### Phase 2+ — Roadmap
* **Batch Operations & Synced Block:** Bulk metadata editor, ZIP archive download, drag-and-drop custom ordering UI, and a dynamic `wpmc/collection-gallery` Gutenberg block.

## Architecture

```
wp-media-collections/
├── wp-media-collections.php        # Plugin bootstrap & activation/deactivation hooks
├── includes/
│   ├── class-schema.php            # dbDelta() custom table & migrations
│   ├── class-taxonomy.php          # wpmc_collection taxonomy, term meta & sync hooks
│   ├── class-permissions.php       # Capability checks & public/private visibility
│   ├── class-query-filters.php     # WP_Query, ajax_query_attachments_args & REST media filters
│   ├── class-rest-controller.php   # /wpmc/v1 REST endpoints
│   └── class-admin.php             # Asset enqueuing & List View dropdown filter
├── src/                            # React/TypeScript (@wordpress/scripts) UI & wp.media bridge
│   ├── api/collections.js          # REST client & shared state store
│   ├── sidebar/                    # CollectionsSidebar & BulkActionBar components
│   ├── media-bridge/               # wp.media AttachmentsBrowser & Attachment.Details hooks
│   ├── index.js & style.scss       # Entry point & styles
├── build/                          # Compiled JS/CSS assets (@wordpress/scripts)
├── tests/phpunit/                  # PHP unit tests & WP stubs
└── README.md
```

## Development & Testing

* **Local Prototyping:** Symlinked into Local's `vibe-photo` site at `app/public/wp-content/plugins/wp-media-collections`.
* **Build Assets:** `npm install && npm run build`
* **Package Distribution ZIP:** `npm run plugin-zip` (see [dist/BUILD.md](dist/BUILD.md) for full build and install instructions)
* **Run Unit & Functional Tests:**
  * **PHP Unit:** `php tests/phpunit/run-tests.php` (24 assertions covering permissions, query filters, multi-collection ordering, and non-destructive deletion)
  * **JS Unit:** `npm run test:unit` (Jest unit tests via `@wordpress/scripts`)
  * **E2E (Playwright):** `WP_ADMIN_USER=<user> WP_ADMIN_PASS=<pass> npm run test:e2e` (runs against `http://vibe-photo.local` covering upload, collection CRUD, add/remove, non-destructive delete, and WP Gallery modal filtering)
