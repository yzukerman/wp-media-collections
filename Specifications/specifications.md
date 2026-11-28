# **WordPress Media Library: Image Collections — Product & Technical Requirements Document**

# **1\. Executive Summary & Objectives**

WordPress's native Media Library stores uploads in a flat chronological archive with minimal organizational tools. This specification defines a WordPress plugin (compatible with WordPress 6.x+, PHP 8.1+) that introduces **Image Collections**—virtual, non-destructive sub-groups of media items that editors can curate, modify in bulk, reuse together in content, and use for sorting and filtering across the entire WordPress admin experience.

## **Core Goals**

* **Virtual Curation Engine:** Enable users to create and manage image collections (including nested sub-groups) without moving physical files or breaking existing image URLs.  
* **Batch Operations:** Allow users to act on collections as a unit (bulk metadata edits, bulk downloads, and direct insertion into posts/pages as synced or static galleries).  
* **Universal Administrative Integration:** Provide fast, intuitive filtering and sorting by collection across Media Library Grid View, List View, the `wp.media` Modal, and the Block Editor (Gutenberg).

---

# **2\. Industry & DAM Benchmark: How Other Systems Handle Collections**

Before defining the WordPress implementation, we benchmarked leading Digital Asset Management (DAM) platforms to adopt proven UX and architectural patterns:

| System | Collection Model | Key Capabilities | Takeaway for WordPress |
| :---- | :---- | :---- | :---- |
| [**Adobe Experience Manager (AEM) Assets**](https://experienceleague.adobe.com/en/docs/experience-manager-cloud-service/content/assets/manage/manage-collections) | **Static Collections** (manual references, nestable), **Smart Collections** (saved search queries that auto-update), and **Lightbox** (personal staging area). | Decouples storage from usage ("folders are where assets live; collections are curated packages"). Deleting a collection never deletes source files. Supports Public vs. Private visibility and review tasks. | Adopt **virtual many-to-many references** (one image in multiple collections), non-destructive deletion, and a future-ready design for Smart/Dynamic Collections. |
| [**Cloudinary Assets**](https://cloudinary.com/guides/vs/bynder-vs-cloudinary) | Dual model: structured **Folders** \+ cross-cutting **Collections** backed by structured metadata. | API-first asset grouping, bulk metadata operations, sharing portals, and on-the-fly transformations/delivery. | Expose a clean **WordPress REST API** for collections so both the React/Block Editor UI and external automations can manage collections programmatically. |
| [**Bynder**](https://cloudinary.com/guides/vs/bynder-vs-brandfolder) **& Brandfolder** | Governed **Collections** and **Portals** focused on brand consistency and rapid campaign distribution. | Role-based permissions, bulk metadata tagging, asset analytics, and easy campaign-level sharing without exposing the full library. | Support **collection-level visibility/permissions** (Public/Team vs. Private) and fast one-click bulk operations on grouped assets. |

## **Key Architectural Takeaways**

1. **Virtual, Not Physical:** Collections must store database references to WordPress `attachment` IDs, never move files in `/wp-content/uploads/`.  
2. **Many-to-Many Membership:** Unlike OS folders, a single image (e.g., a product hero shot) must be able to belong to multiple collections simultaneously (e.g., "Summer 2026 Campaign" and "Homepage Sliders").  
3. **Actionable Groups:** Collections are not just passive labels; they are workspaces for bulk metadata editing, manual sequence ordering, and direct publishing.

---

# **3\. Functional Requirements (For Coding Agent)**

## **FR-1: Collection Lifecycle & Hierarchy (CRUD)**

* **Create:** Users with `upload_files` capability can create a collection with:  
  * `name` (required, string, max 120 chars)  
  * `slug` (auto-generated, unique)  
  * `description` (optional, text)  
  * `parent_id` (optional, integer; supports nested sub-collections up to 3 levels deep)  
  * `visibility` (`public` for all editors/authors, or `private` visible only to creator and admins)  
  * `cover_attachment_id` (optional; defaults to the first image in the collection)  
  * `color` (optional hex badge color for visual scanning)  
* **Edit & Delete:** Users can rename, re-parent, update metadata, or delete a collection. Deleting a collection MUST ONLY delete the collection and its membership links—it MUST NEVER delete underlying `attachment` posts or media files.

## **FR-2: Asset Assignment & Custom Ordering**

* **Many-to-Many Assignment:** Any image (`image/*` MIME types by default, extensible via filter hook `wpmc_allowed_mime_types`) can belong to 0, 1, or N collections.  
* **Assignment Methods:**  
  * Drag-and-drop single or multi-selected images onto a collection in the sidebar.  
  * Bulk Action dropdown ("Add to Collection…", "Remove from Collection…").  
  * Multi-select token/chip picker in the Attachment Details sidebar/modal.  
  * Upload directly into an active collection (automatically assigns newly uploaded files to the currently selected collection).  
* **Per-Collection Manual Ordering:** Within any specific collection view, users can drag-and-drop images to define a custom display order (`sort_order`) unique to that collection without affecting the image's order in other collections.

## **FR-3: Using & Modifying Collections Together**

* **Bulk Metadata Editor:** From any collection view (or multi-selection), open a "Bulk Edit Collection" modal to update `Alt Text`, `Caption`, `Description`, or `Title` across all selected/collection images using modes:  
  * *Overwrite all*  
  * *Fill empty fields only* (safe default for accessibility/alt text)  
  * *Append / Prepend text*  
* **Bulk Utility Actions:**  
  * Remove selected items from the current collection.  
  * Copy/add all items in Collection A to Collection B.  
  * Download collection as a `.zip` archive (streamed server-side via `ZipArchive` with capability/size limits).  
* **Content Reuse (Block Editor Integration):**  
  * Provide a **"Collection Gallery" Gutenberg Block** (`wpmc/collection-gallery`) that renders images from a chosen collection in its defined `sort_order`.  
  * Support two modes: **Synced (Dynamic)**—automatically updates on the front end when images are added/removed/reordered in the collection—and **Convert to Static Gallery** (detaches into a standard `core/gallery` block).

## **FR-4: Filtering & Sorting**

* **Filtering Capabilities:**  
  * Filter by a single collection or multiple collections with toggleable `ANY (OR)` / `ALL (AND)` matching logic.  
  * Built-in virtual views: **All Media** and **Uncategorized (Not in any collection)**.  
  * Combine collection filters seamlessly with native WordPress filters (Date, Search keyword, MIME type, Uploaded to this post).  
* **Sorting Capabilities:**  
  * **Media Item Sorting:** Sort filtered images by:  
    * *Collection Order (Custom)* — available when viewing a single collection  
    * *Date Uploaded (Newest / Oldest)*  
    * *Title (A–Z / Z–A)*  
    * *File Size (Largest / Smallest)*  
    * *Collection Name* — groups/orders media by primary collection name in List View  
  * **Collection List Sorting:** Sort collections in the sidebar by Name (A–Z), Item Count, Date Created, or Custom Order.  
* **Full Surface Parity:** Filtering and sorting MUST work consistently in:  
  1. Media Library Grid View (`upload.php?mode=grid`)  
  2. Media Library List View (`upload.php?mode=list`)  
  3. `wp.media` Modal (Featured Image, Classic Editor, third-party page builders)  
  4. Gutenberg / Block Editor Media Picker

## **FR-5: Future-Ready Extensibility (Phase 2 Hooks)**

* Design the schema and query resolver with a `type` field (`static` \| `smart`) so Phase 2 can introduce **Smart Collections** (saved JSON query rules, e.g., "Images missing alt text" or "Uploaded in last 30 days \> 2MB") without breaking migrations.

---

# **4\. Technical Architecture & Coding Agent Blueprint**

## **4.1 Data Model (Hybrid Taxonomy \+ Relational Order Table)**

Do **not** store collection membership in `wp_postmeta` (meta queries degrade severely at scale due to unindexed `LIKE` or serialized arrays). Use a **Hybrid Architecture** combining WordPress's native taxonomy system with a lightweight relational table for per-collection ordering and metadata:

1. **Custom Hierarchical Taxonomy (`wpmc_collection`)** registered on the `attachment` post type:  
   * Leverages WordPress's indexed `wp_term_relationships` table for fast `WP_Query` `tax_query` filtering, native hierarchy (`parent`), and built-in REST/Admin integration.  
   * Store collection attributes (`visibility`, `cover_attachment_id`, `color`, `collection_type`, `owner_id`) in `wp_termmeta`.  
2. **Custom Order & Audit Table (`{prefix}wpmc_collection_items`)**:  
   * Created via `dbDelta()` on plugin activation.  
   * Schema:  
     * `collection_id BIGINT UNSIGNED NOT NULL` (references `term_id`)  
     * `attachment_id BIGINT UNSIGNED NOT NULL` (references `wp_posts.ID`)  
     * `sort_order INT UNSIGNED NOT NULL DEFAULT 0`  
     * `added_by BIGINT UNSIGNED NOT NULL`  
     * `added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`  
     * `PRIMARY KEY (collection_id, attachment_id)`  
     * `KEY idx_collection_order (collection_id, sort_order)`  
     * `KEY idx_attachment (attachment_id)`  
   * Sync hooks (`set_object_terms`, `deleted_term_relationships`, `delete_attachment`) keep the taxonomy and custom table strictly consistent.

## **4.2 REST API Specification (`wp-json/wpmc/v1`)**

All endpoints require authentication, valid `X-WP-Nonce`, and capability checks (`upload_files` for read/use; owner or `edit_others_posts` for modifying/deleting).

| Method & Endpoint | Purpose | Key Parameters / Body |
| :---- | :---- | :---- |
| `GET /collections` | List collections (tree or flat) with item counts | `parent`, `search`, `orderby`, `visibility` |
| `POST /collections` | Create a new collection | `name`, `description`, `parent_id`, `visibility`, `color` |
| `PATCH /collections/{id}` | Update collection metadata or parent | `name`, `description`, `parent_id`, `cover_attachment_id`, `visibility` |
| `DELETE /collections/{id}` | Delete collection (non-destructive to media) | `reassign_children` (bool) |
| `POST /collections/{id}/items` | Bulk assign attachments to a collection | `{ "attachment_ids": [12, 45, 78] }` |
| `DELETE /collections/{id}/items` | Bulk remove attachments from a collection | `{ "attachment_ids": [12, 45] }` |
| `PUT /collections/{id}/order` | Persist drag-and-drop sort order | `{ "ordered_ids": [45, 12, 78] }` |
| `POST /collections/{id}/bulk-edit` | Batch update metadata on collection items | `{ "attachment_ids": [...], "fields": { "alt": "...", "caption": "..." }, "mode": "fill_empty" }` |
| `GET /collections/{id}/download` | Stream ZIP archive of collection images | Returns `application/zip` download |

### **Core Media Query Extensions**

* Extend `GET /wp/v2/media` and WordPress's `ajax_query_attachments_args` & `pre_get_posts` hooks to recognize:  
  * `wpmc_collection`: comma-separated term IDs or `'unassigned'`  
  * `wpmc_operator`: `'IN'` (OR) or `'AND'`  
  * `orderby`: `'wpmc_collection_order'` (joins `{prefix}wpmc_collection_items` on `collection_id` and orders by `sort_order ASC`)

## **4.3 WordPress Plugin File Structure**

```
wp-media-collections/
├── wp-media-collections.php        # Plugin bootstrap, activation/deactivation hooks
├── includes/
│   ├── class-schema.php            # dbDelta() custom table & versioned migrations
│   ├── class-taxonomy.php          # Registers wpmc_collection taxonomy & term meta
│   ├── class-query-filters.php     # pre_get_posts, ajax_query_attachments_args, SQL JOIN for custom order
│   ├── class-rest-controller.php   # WP_REST_Controller for /wpmc/v1/* endpoints
│   ├── class-bulk-processor.php    # Bulk metadata updates & ZipArchive streaming
│   └── class-permissions.php       # Capability checks & private/public visibility enforcement
├── src/                            # Modern React/TypeScript (@wordpress/scripts)
│   ├── sidebar/                    # Collapsible Collections Sidebar (React portal mounted in Media Library & Modal)
│   ├── bulk-edit-modal/            # Bulk Metadata Editor & Lightbox Tray UI
│   ├── media-bridge/               # Backbone.js (wp.media) integration for Grid View & Media Modal
│   └── blocks/collection-gallery/  # Dynamic Gutenberg Collection Gallery block
├── tests/
│   ├── phpunit/                    # Query filtering, REST API, permissions, non-destructive delete tests
│   └── e2e/                        # Playwright tests for Grid, List, Modal, and Block Editor flows
└── package.json & composer.json
```

## **4.4 Security, Performance & Coding Standards**

* **Security:** Sanitize all inputs (`sanitize_text_field`, `absint`), escape all outputs, use `$wpdb->prepare()` for any custom SQL joins, validate ZIP download limits (max file count/size) to prevent memory exhaustion, and strictly enforce private collection isolation in `WP_Query` and REST responses.  
* **Performance:** Cache collection counts via WordPress Object Cache (`wp_cache_get/set`) invalidated on membership changes; paginate collection items (default 40 per page) using standard WordPress infinite scroll / pagination.  
* **Standards:** Adhere to WordPress Coding Standards (WPCS) for PHP and `@wordpress/scripts` \+ `@wordpress/components` for UI.

## **4.5 Acceptance Criteria & Verification Plan**

1. **Non-Destructive Guarantee:** Deleting a collection removes 0 rows from `wp_posts` and leaves all files in `/wp-content/uploads/` untouched.  
2. **Multi-Collection Integrity:** Assigning image \#101 to Collection A (position 1\) and Collection B (position 5\) preserves both positions independently.  
3. **Filter & Sort Accuracy:** Selecting Collection A in Grid View, List View, and the Featured Image Modal returns the exact same ordered set of attachments; selecting "Uncategorized" returns only attachments with zero collection terms.  
4. **Bulk Edit Safety:** Running bulk edit in "Fill empty fields only" mode updates images missing alt text without overwriting existing alt text.  
5. **Gutenberg Sync:** Adding a new image to a collection automatically displays it in a published post using the Synced Collection Gallery block.

---

# **5\. UI/UX Modification Ideas for WordPress**

WordPress's Media Library currently spans two eras: the legacy PHP List Table / Backbone.js Grid & Modal (`wp.media`), and the modern React-based Block Editor moving toward [`@wordpress/dataviews`](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-dataviews/). Below are concrete UI modification concepts designed to feel native to WordPress while delivering DAM-grade usability:

## **Concept 1: Collapsible DAM-Style Left Navigation Rail (Sidebar)**

* **Where:** Injected as a resizable, collapsible left sidebar (\~260px wide) inside `upload.php` (both Grid and List modes) AND inside the `wp.media` Modal frame.  
* **Layout:**  
  * Top quick-action button: **"+ New Collection"** and a live **"Filter collections…"** search input.  
  * Pinned smart views at the top: **All Media (total count)** and **Uncategorized (count)**.  
  * Collapsible nested tree of collections with color dots, item-count badges, lock icons for Private collections, and a `⋮` context menu (Rename, Edit Details, Bulk Edit Metadata, Download ZIP, Delete).  
  * **Drag-and-Drop:** Every collection row acts as a drop zone; dragging 1 or 15 selected thumbnails onto a collection highlights the row and displays a "+15" badge.

## **Concept 2: Enhanced Media Filter & Sort Toolbar**

* **Where:** Native WordPress media toolbar (`.media-toolbar-secondary` in Grid/Modal; `.tablenav.top` in List View).  
* **Modifications:**  
  * Add a searchable **Collection Multi-Select Dropdown** (allowing users to pick multiple collections and toggle `Match ANY` / `Match ALL`).  
  * Add a **Sort By Dropdown** (`Collection Order`, `Date Uploaded`, `Title A–Z`, `File Size`) with an ascending/descending toggle.  
  * When a user clicks into a single collection, show a subtle **Collection Header Banner** above the grid showing the collection title, description, visibility badge, and quick buttons: **"Edit Collection"**, **"Bulk Edit Metadata"**, **"Reorder Mode"**, and **"Download ZIP"**.

## **Concept 3: Floating Bulk Action Bar & "Lightbox" Staging Tray**

* **Inspiration:** Adobe AEM's Lightbox and modern photo managers.  
* **How it works:**  
  * When users select multiple images (via checkboxes or Shift-click), a sleek **floating bottom action bar** slides up with one-click actions: *Add to Collection*, *Remove from Collection*, *Bulk Edit Alt/Captions*, and *Create New Collection from Selection*.  
  * Optional **"Lightbox Tray"** toggle: lets users collect candidate images across multiple searches or pages into a temporary bottom strip, then click **"Save Tray as Collection"** or **"Insert as Gallery"**.

## **Concept 4: Attachment Details & Thumbnail Badges**

* **Grid Thumbnails:** Display compact, subtle pill badges or a small stacked-layers icon on hover indicating how many collections an image belongs to (with a tooltip listing the collection names).  
* **Attachment Details Panel:** Add a native-styled **"Collections"** token input (using `@wordpress/components`'s `FormTokenField`) right below Alt Text/Caption so users can type to add or click `×` to remove collections while inspecting a single image.

## **Concept 5: Block Editor (Gutenberg) & Phase 3 DataViews Readiness**

* **Media Picker Integration:** Expose the Collections sidebar and filter dropdown directly inside the Image, Gallery, and Cover block media modals.  
* **Collection Gallery Block:** In the Block Inserter, searching "Collection" reveals the **Collection Gallery** block with an inspector sidebar to pick a collection, toggle *Auto-Sync with Collection*, choose layout (Grid/Masonry/Carousel), and click *"Manage Collection"* to jump straight to editing it.  
* **Future-Proofing for WordPress Core Phase 3:** Build all React UI panels with `@wordpress/components` and structure list/grid data adapters to align with WordPress's upcoming [`@wordpress/dataviews`](https://github.com/WordPress/gutenberg/issues/55238) Media Library redesign so the plugin transitions cleanly as core evolves.

