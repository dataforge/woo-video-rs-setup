# Woo Video RS Setup — Development Guide

## Key files

- `woo-video-rs-setup.php`: plugin header, version constant and includes.
- `includes/class-wvrs-creator.php`: the setup itself, which finds or creates the RS items, then builds the WooCommerce product.
- `includes/class-wvrs-rs-client.php`: the RepairShopr API calls (`GET /products?name=`, `POST /products`).
- `includes/class-wvrs-settings.php`: the settings option (`wvrs_settings`), defaults, sanitizing and the encrypted API key (`wvrs_rs_api_key`).
- `includes/class-wvrs-admin.php`: the Add Video Show form and the settings page.
- `includes/class-wvrs-encryption.php`: API key encryption (AES-256-GCM with `WVRS_SECRET` or `AUTH_KEY`).
- `includes/class-wvrs-updater.php`: the GitHub release updater.

## Important behaviours

- **Order of work.** The RS items are found or created first. Only then is the WooCommerce product built. If building fails, every post it created is deleted, along with a group category made for the show if nothing uses it, so WooCommerce is never left half set up.
- **Reusing RS items.** An active RS item with exactly the same name (case and surrounding spaces ignored) is reused. Its RS price and stock are used for the variation. A retry after a failure therefore does not duplicate items. It is refused in these cases:
  - more than one item has that name;
  - the item is already linked to a WooCommerce product, or used as one's SKU.
- **Holding off the sync.** Before any RS call, the item names are stored in `wvrs_pending_rs_names` for an hour. The `woo_rs_product_sync_skip_create` filter tells Woo RS Product Sync not to create a product for those names. This matters because an RS webhook can arrive before the variation is linked. On success they expire after two minutes, covering a webhook that was already running. After a failure they are kept for the hour, so a retry can reuse the items before the sync creates its own drafts.
- **One setup at a time.** `wvrs_run_lock` holds a token taken with `INSERT IGNORE`, so one setup runs at a time per site even with a double submit. A lock older than 10 minutes is taken over atomically, and a run only releases its own lock. The PHP time limit is raised to 600 seconds for the run.
- **Format names.** Format labels and RS item suffixes must each be unique. Labels may not contain `[`, `]` or `|`, which would break the form fields or split a WooCommerce option.
- **API URL and redirects.** The API URL is forced to https for repairshopr.com hosts. Redirects are never followed: following one would resend the key and turn a POST into a GET.
- **Optional plugins.**
  - Woo Conditional Preorders campaign meta is written only when `WCPR_VERSION` is defined and the campaign box is ticked. The campaign stays in its draft state until the product is saved or published, when that plugin starts it.
  - `_wcpr_counts_toward_goal` is written whenever that plugin is active.
  - Woo GDrive Permission variation meta is written only when `WGDP_VERSION` is defined. Each format has separate `digital` (includes digital access, gets the Drive account) and `ships` (`_wgdp_requires_shipping`) flags; formats saved before `ships` existed get `ships = !digital`.
- **Release gate.** `release_after` (settings default 10; per form): N > 0 sets the product's `_wgdp_release_mode` to `min_sales_qty` with `_wgdp_threshold_qty` N; 0 sets `immediate`. Blank means the settings default for a new show, and "leave unchanged" in the add-formats form. Anything that isn't a whole number is refused. A digital format that doesn't count toward the goal gets its own `immediate` release mode; the others inherit the product's. When a preorder campaign is switched on for a new show, no gate is set (the campaign goal holds the show).
- **Changing the gate of an existing show** (add-formats form) also sets `immediate` on existing digital variations that don't count and still inherit the product's mode (shows set up before v0.2.0). It then schedules WGDP's sales recount (WGDP's `wgdp_recalculate_sales_counters` cron job; it scans orders, so it runs in the background), which releases access and grants waiting buyers if the show already has enough sales. A sales gate is refused on a show whose preorder campaign is on.
- **Add formats** (`WVRS_Creator::add_formats()`): same RS item handling, lock and hold-off as a new show. It adds a variation per missing format (matched case-insensitively by label), merges the options into a clone of the Format attribute as it is at save time (WooCommerce ignores in-place edits) in the settings' format order (`order_labels()`; options not in the settings follow), renumbers every variation's menu order 1, 2, … to match, and sets the default format if none was set. On a show that isn't a draft or pending (status read just before the variations are made) the new variations start disabled (private) until their Drive files are added, and no default format is set. The product save is the only step rolled back on failure; a failure in the follow-up (free formats set to immediate, variable product sync) is reported as a note. If WooCommerce fails, the new variations are deleted and the product is not saved. The form lists only variable products in the show categories whose custom Format attribute is used for variations.
- **Product.** The product is a draft, and its SKU is `Show - Year`. Weight and dimensions come from the settings (blank = not set) and are set on the product; the variations inherit them. No default format is preselected unless one is chosen in the settings. The custom attribute "Format" (key `format`) is used for the variations. Each variation has:
  - SKU = RS item number, plus `_rs_product_id`;
  - managed stock, with backorders allowed and the customer notified.

## Releasing

1. Bump the version in `woo-video-rs-setup.php`, in both the header and `WVRS_VERSION`.
2. Lint every PHP file with `php -l`, and run `git diff --check`.
3. Commit as `Release vX.Y.Z`, push `main`, then tag `vX.Y.Z` and push the tag.
4. Build `woo-video-rs-setup.zip`. Its root folder must be `woo-video-rs-setup/`. Leave out `.git`, `.gitignore` and the docs-only files, keeping `README.md`.
5. Create a GitHub release for the tag and attach the zip. The updater installs the first `.zip` asset.
