# Woo Video RS Setup

Sets up a video show in one step. From **Products → Add Video Show** you enter the show, year, group, date and venue, pick the formats, and the plugin:

1. Creates one RepairShopr item per format, named `Show - Year - Format` (an existing active item with exactly that name is reused instead, with its RepairShopr price and stock).
2. Creates a **draft** WooCommerce variable product `Show - Year` with a *Format* option and one variation per format. Each variation's SKU is its RepairShopr item number and it is linked (`_rs_product_id`) the way [Woo RS Product Sync](https://github.com/dataforge/woo-rs-product-sync) links products, so later price and stock changes in RepairShopr flow into it.

You then add the image (and any Drive files) on the product page and publish it.

**Digital release gate** (with Woo GDrive Permission): digital access is released after N total sales (default 10; 0 = right away). Sales of every format that counts toward the goal add up, DVD and Blu-ray included. Formats that don't count, like the free Digital Test, are released right away.

**Add formats to an existing show** (same page): pick a show that has a Format option and the formats to add. The plugin creates the missing RepairShopr items and linked options, skipping formats the show already has. It can also set the release gate.

## Settings

**Products → Video Show Settings**:
- **RepairShopr:** the API URL and this plugin's own API key. The key needs the Products List/Search, View and Create permissions, and is stored encrypted.
- **WooCommerce product:** categories, the parent category for groups, shipping class, package weight and size (default 1 lb, 9 × 11 × 3 in), and the description template.
- **Formats:** each format's name, RepairShopr item suffix, price, cost, starting stock, whether it includes digital access, whether it ships, and whether it counts toward a goal. By default DVD and Blu-ray ship and include the digital version; Digital and Digital Test are digital only.
- **Optional plugins:** the Drive account for digital formats (when Woo GDrive Permission is active) and preorder campaign defaults (when Woo Conditional Preorders is active).

## Works with

- **Woo RS Product Sync 0.5.20+**: while a show is being set up, the sync holds off creating its own products for the new items (`woo_rs_product_sync_skip_create`).
- **Woo Conditional Preorders** (optional): a campaign can be switched on for the show. Each format's "counts toward goal" setting is applied.
- **Woo GDrive Permission** (optional): formats that include digital get the Drive account; formats that ship are marked as needing shipping for fulfilment. A DVD or Blu-ray buyer gets the digital version once the show reaches its sales total. Add the Drive files to each option that includes digital. Variations are not set as virtual, so checkout still uses the product's shipping class (for example a free video shipping class).

Each is optional. Without them, the plugin still creates the RepairShopr items and the WooCommerce product.
