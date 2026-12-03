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
  - Woo GDrive Permission variation meta is written only when `WGDP_VERSION` is defined. The Drive account goes only on digital formats.
- **Product.** The product is a draft, and its SKU is `Show - Year`. The custom attribute "Format" (key `format`) is used for the variations. Each variation has:
  - SKU = RS item number, plus `_rs_product_id`;
  - managed stock, with backorders allowed and the customer notified.

## Releasing

1. Bump the version in `woo-video-rs-setup.php`, in both the header and `WVRS_VERSION`.
2. Lint every PHP file with `php -l`, and run `git diff --check`.
3. Commit as `Release vX.Y.Z`, push `main`, then tag `vX.Y.Z` and push the tag.
4. Build `woo-video-rs-setup.zip`. Its root folder must be `woo-video-rs-setup/`. Leave out `.git`, `.gitignore` and the docs-only files, keeping `README.md`.
5. Create a GitHub release for the tag and attach the zip. The updater installs the first `.zip` asset.
