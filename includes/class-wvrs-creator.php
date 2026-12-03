<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates a show: one RepairShopr item per format, then a draft variable product
 * whose variations carry the RS item numbers as SKU and `_rs_product_id`, the way
 * Woo RS Product Sync links them.
 */
class WVRS_Creator {

	const PENDING_OPTION = 'wvrs_pending_rs_names';
	const RUN_LOCK       = 'wvrs_run_lock';
	const HISTORY_OPTION = 'wvrs_history';
	const ATTRIBUTE      = 'Format';

	public static function init() {
		// While a show is being set up, stop Woo RS Product Sync creating its own
		// product for an RS item before this plugin links it (an RS webhook can
		// arrive within seconds of the item being created).
		add_filter( 'woo_rs_product_sync_skip_create', array( __CLASS__, 'skip_sync_create' ), 10, 2 );
	}

	public static function skip_sync_create( $skip, $rs_product ) {
		if ( $skip || empty( $rs_product['name'] ) ) {
			return $skip;
		}
		$pending = self::get_pending();
		return isset( $pending[ self::name_key( $rs_product['name'] ) ] );
	}

	private static function name_key( $name ) {
		return strtolower( trim( (string) $name ) );
	}

	/** @return array name key => expiry timestamp (expired entries dropped). */
	private static function get_pending() {
		wp_cache_delete( self::PENDING_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$pending = get_option( self::PENDING_OPTION, array() );
		$pending = is_array( $pending ) ? $pending : array();
		$now     = time();
		return array_filter(
			$pending,
			static function ( $expires ) use ( $now ) {
				return (int) $expires > $now;
			}
		);
	}

	private static function set_pending( $names, $ttl ) {
		$pending = self::get_pending();
		foreach ( $names as $name ) {
			if ( $ttl > 0 ) {
				$pending[ self::name_key( $name ) ] = time() + $ttl;
			} else {
				unset( $pending[ self::name_key( $name ) ] );
			}
		}
		update_option( self::PENDING_OPTION, $pending, false );
	}

	/** Fill a description template; a [bracketed part] is dropped if any {field} in it is empty. */
	public static function render_template( $template, $fields ) {
		$fill = static function ( $text ) use ( $fields ) {
			return preg_replace_callback(
				'/\{(\w+)\}/',
				static function ( $m ) use ( $fields ) {
					return isset( $fields[ $m[1] ] ) ? (string) $fields[ $m[1] ] : '';
				},
				$text
			);
		};
		$text = preg_replace_callback(
			'/\[([^\[\]]*)\]/',
			static function ( $m ) use ( $fields, $fill ) {
				preg_match_all( '/\{(\w+)\}/', $m[1], $keys );
				foreach ( $keys[1] as $key ) {
					if ( ! isset( $fields[ $key ] ) || '' === trim( (string) $fields[ $key ] ) ) {
						return '';
					}
				}
				return $fill( $m[1] );
			},
			(string) $template
		);
		return trim( $fill( $text ) );
	}

	/** 'Y-m-d' → 'June 27, 2026' ('' when not a valid date). */
	public static function format_date( $ymd ) {
		$date = DateTime::createFromFormat( '!Y-m-d', (string) $ymd, wp_timezone() );
		return ( $date && $date->format( 'Y-m-d' ) === $ymd ) ? wp_date( 'F j, Y', $date->getTimestamp() ) : '';
	}

	/**
	 * Set up a show.
	 *
	 * @param array $in show, year, group_id, new_group, date (Y-m-d), venue,
	 *                  description, formats (label => price, for the formats to
	 *                  create), campaign (bool), goal_quantity, campaign_end (Y-m-d).
	 * @return array ok (bool), errors (string[]), notes (string[]), product_id, items[].
	 */
	public static function run( $in ) {
		$result   = array( 'ok' => false, 'errors' => array(), 'notes' => array(), 'product_id' => 0, 'items' => array() );
		$settings = WVRS_Settings::get();

		$show = sanitize_text_field( isset( $in['show'] ) ? $in['show'] : '' );
		$year = sanitize_text_field( isset( $in['year'] ) ? $in['year'] : '' );
		if ( '' === $show ) {
			$result['errors'][] = __( 'Enter the show name.', 'woo-video-rs-setup' );
		}
		if ( ! preg_match( '/^\d{4}$/', $year ) ) {
			$result['errors'][] = __( 'Enter the year as four digits.', 'woo-video-rs-setup' );
		}
		$name = $show . ' - ' . $year;

		$formats = array();
		foreach ( $settings['formats'] as $f ) {
			if ( isset( $in['formats'][ $f['label'] ] ) ) {
				$f['price'] = WVRS_Settings::decimal( $in['formats'][ $f['label'] ] );
				$formats[]  = $f;
			}
		}
		if ( ! $formats ) {
			$result['errors'][] = __( 'Pick at least one format.', 'woo-video-rs-setup' );
		}
		$date = sanitize_text_field( isset( $in['date'] ) ? $in['date'] : '' );
		if ( '' !== $date && '' === self::format_date( $date ) ) {
			$result['errors'][] = __( 'The performance date is not a valid date.', 'woo-video-rs-setup' );
		}
		if ( false === self::release_after( $in, $settings ) ) {
			$result['errors'][] = __( 'The digital release number must be a whole number (0 or more).', 'woo-video-rs-setup' );
		}
		$campaign_end = sanitize_text_field( isset( $in['campaign_end'] ) ? $in['campaign_end'] : '' );
		if ( ! empty( $in['campaign'] ) && '' !== $campaign_end && '' === self::format_date( $campaign_end ) ) {
			$result['errors'][] = __( 'The campaign end date is not a valid date.', 'woo-video-rs-setup' );
		}
		if ( $result['errors'] ) {
			return $result;
		}

		$existing = wc_get_product_id_by_sku( $name );
		if ( $existing ) {
			/* translators: 1: SKU, 2: product ID */
			$result['errors'][] = sprintf( __( 'A WooCommerce product with SKU "%1$s" already exists (#%2$d).', 'woo-video-rs-setup' ), $name, $existing );
			$result['product_id'] = (int) $existing;
			return $result;
		}

		$rs_names = array();
		foreach ( $formats as $f ) {
			$rs_names[ $f['label'] ] = $name . ' - ' . $f['rs_suffix'];
		}
		if ( count( array_unique( array_map( array( __CLASS__, 'name_key' ), $rs_names ) ) ) !== count( $rs_names ) ) {
			$result['errors'][] = __( 'Two formats would get the same RepairShopr item name. Give each a different item suffix in Video Show Settings.', 'woo-video-rs-setup' );
			return $result;
		}

		// One setup at a time on this site (also stops a double-clicked submit).
		$lock = self::acquire_lock();
		if ( ! $lock ) {
			$result['errors'][] = __( 'Another show is being set up right now. Try again in a minute.', 'woo-video-rs-setup' );
			return $result;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- up to 2 API calls (30s timeout) per format.
		}

		$group = self::resolve_group( $in, $settings );
		if ( is_wp_error( $group ) ) {
			self::release_lock( $lock );
			$result['errors'][] = $group->get_error_message();
			return $result;
		}
		$new_group = self::$created_group;

		// Kept for an hour if setup fails part way, so a retry can reuse the RS
		// items before the sync makes products of its own for them.
		self::set_pending( $rs_names, HOUR_IN_SECONDS );
		$done = false;

		try {
			$items = self::get_rs_items( $formats, $rs_names, $settings, $result );
			if ( $result['errors'] ) {
				return $result;
			}

			$description = isset( $in['description'] ) ? wp_kses_post( trim( (string) $in['description'] ) ) : '';
			if ( '' === $description ) {
				$description = self::render_template(
					$settings['description_template'],
					array(
						'show'  => $name,
						'group' => $group ? $group->name : '',
						'date'  => self::format_date( $date ),
						'venue' => sanitize_text_field( isset( $in['venue'] ) ? $in['venue'] : '' ),
					)
				);
			}

			$built = self::build_product( $name, $description, $group, $items, $settings, $in, $campaign_end );
			if ( is_wp_error( $built ) ) {
				$result['errors'][] = $built->get_error_message();
				$result['notes'][]  = __( 'Nothing was left in WooCommerce. The RepairShopr items below will be reused if you submit the form again within an hour.', 'woo-video-rs-setup' );
				return $result;
			}

			$result['product_id'] = $built['product_id'];
			foreach ( $result['items'] as $i => $item ) {
				$result['items'][ $i ]['variation_id'] = $built['variations'][ $item['label'] ];
			}
			$result['ok'] = true;
			$done         = true;
			self::add_history( $name, $built['product_id'] );
		} finally {
			if ( $done ) {
				// A short grace period covers a webhook that started before the
				// variations were saved and checks the hold-off just after.
				self::set_pending( $rs_names, 2 * MINUTE_IN_SECONDS );
			} elseif ( $new_group ) {
				// A group category made for this show is removed again if unused.
				$term = get_term( $new_group, 'product_cat' );
				if ( $term && ! is_wp_error( $term ) && 0 === (int) $term->count ) {
					wp_delete_term( $new_group, 'product_cat' );
				}
			}
			self::release_lock( $lock );
		}
		return $result;
	}

	/**
	 * Find or create the RS item for each format, recording each in $result['items'].
	 * Stops at the first error (added to $result['errors']).
	 *
	 * @return array Items: id, reused, price, quantity, format.
	 */
	private static function get_rs_items( $formats, $rs_names, $settings, &$result ) {
		$items = array();
		foreach ( $formats as $f ) {
			$item = self::get_or_create_rs_item( $rs_names[ $f['label'] ], $f, $settings );
			if ( is_wp_error( $item ) ) {
				/* translators: 1: format, 2: error message */
				$result['errors'][] = sprintf( __( '%1$s: %2$s', 'woo-video-rs-setup' ), $f['label'], $item->get_error_message() );
				if ( $items ) {
					$result['notes'][] = __( 'The RepairShopr items listed below were made before the error. Submit the form again within an hour and they will be reused instead of duplicated.', 'woo-video-rs-setup' );
				}
				break;
			}
			$items[]           = array_merge( $item, array( 'format' => $f ) );
			$result['items'][] = array( 'label' => $f['label'], 'rs_id' => $item['id'], 'rs_name' => $rs_names[ $f['label'] ], 'reused' => $item['reused'], 'variation_id' => 0 );
		}
		return $items;
	}

	/**
	 * Release-gate input: '' leaves it unchanged, 0 releases digital access
	 * immediately, N releases it after N counted sales (all formats that count).
	 *
	 * @return int|null|false False when not a whole number (never fail open to "release now").
	 */
	private static function release_after( $in, $settings, $blank_keeps = false ) {
		$value = array_key_exists( 'release_after', $in ) ? trim( (string) $in['release_after'] ) : '';
		if ( '' === $value ) {
			// New show: the settings default. Existing show: leave its gate alone.
			return $blank_keeps ? null : (int) $settings['release_after'];
		}
		return ctype_digit( $value ) ? (int) $value : false;
	}

	/**
	 * Sort format labels by the order of the formats in the settings (case
	 * ignored). Labels not in the settings follow, in their original order.
	 *
	 * @param string[] $labels   Labels.
	 * @param array    $settings Settings.
	 * @return string[]
	 */
	public static function order_labels( $labels, $settings ) {
		$rank = array();
		foreach ( array_values( $settings['formats'] ) as $i => $f ) {
			$rank[ strtolower( $f['label'] ) ] = $i;
		}
		$keyed = array();
		foreach ( array_values( $labels ) as $i => $label ) {
			$r       = isset( $rank[ strtolower( $label ) ] ) ? $rank[ strtolower( $label ) ] : count( $rank );
			$keyed[] = array( $r, $i, $label );
		}
		sort( $keyed ); // by rank, then original position: stable
		return wp_list_pluck( $keyed, 2 );
	}

	/** Set a product's digital release gate (Woo GDrive Permission). */
	private static function apply_release_gate( $product, $release_after ) {
		if ( ! defined( 'WGDP_VERSION' ) || null === $release_after ) {
			return;
		}
		if ( $release_after > 0 ) {
			$product->update_meta_data( '_wgdp_release_mode', 'min_sales_qty' );
			$product->update_meta_data( '_wgdp_threshold_qty', $release_after );
		} else {
			$product->update_meta_data( '_wgdp_release_mode', 'immediate' );
		}
	}

	/**
	 * Create and save one linked variation.
	 *
	 * @return int Variation ID.
	 * @throws Exception When WooCommerce rejects it (e.g. duplicate SKU).
	 */
	private static function make_variation( $product_id, $item, $menu_order, $settings, $status = 'publish' ) {
		$f = $item['format'];
		$v = new WC_Product_Variation();
		$v->set_parent_id( $product_id );
		$v->set_attributes( array( sanitize_title( self::ATTRIBUTE ) => $f['label'] ) );
		$v->set_status( $status );
		$v->set_menu_order( $menu_order );
		$v->set_sku( (string) $item['id'] );
		$v->set_regular_price( isset( $item['price'] ) ? $item['price'] : $f['price'] );
		$v->set_manage_stock( true );
		$v->set_stock_quantity( isset( $item['quantity'] ) ? $item['quantity'] : (int) $f['stock'] );
		$v->set_backorders( 'notify' );
		$v->update_meta_data( '_rs_product_id', (string) $item['id'] );
		if ( defined( 'WCPR_VERSION' ) ) {
			$v->update_meta_data( '_wcpr_counts_toward_goal', $f['counts'] ? 'yes' : 'no' );
		}
		if ( defined( 'WGDP_VERSION' ) ) {
			$v->update_meta_data( '_wgdp_includes_digital', $f['digital'] ? 'yes' : 'no' );
			$v->update_meta_data( '_wgdp_requires_shipping', ! empty( $f['ships'] ) ? 'yes' : 'no' );
			// A digital format that doesn't count toward the gate (e.g. a free
			// Digital Test) is released right away; the rest follow the product.
			$v->update_meta_data( '_wgdp_release_mode', ( $f['digital'] && ! $f['counts'] ) ? 'immediate' : 'inherit_from_product' );
			$v->update_meta_data( '_wgdp_counts_toward_product_threshold', $f['counts'] ? 'yes' : 'no' );
			if ( $f['digital'] && '' !== $settings['drive_account_id'] ) {
				$v->update_meta_data( '_wgdp_account_id', $settings['drive_account_id'] );
			}
		}
		$vid = $v->save();
		if ( ! $vid ) {
			throw new Exception( __( 'WooCommerce could not save a variation.', 'woo-video-rs-setup' ) );
		}
		return $vid;
	}

	/**
	 * Add formats to an existing show (a variable product with a Format option):
	 * RS items as for a new show, then a linked variation for each. Optionally
	 * sets the digital release gate.
	 *
	 * @param array $in product_id, formats (label => price), release_after ('' = leave as is).
	 */
	public static function add_formats( $in ) {
		$result   = array( 'ok' => false, 'errors' => array(), 'notes' => array(), 'product_id' => 0, 'items' => array(), 'added' => true );
		$settings = WVRS_Settings::get();
		$pid      = absint( isset( $in['product_id'] ) ? $in['product_id'] : 0 );
		$product  = $pid ? wc_get_product( $pid ) : false;
		$key      = sanitize_title( self::ATTRIBUTE );
		if ( ! $product || ! $product->is_type( 'variable' ) ) {
			$result['errors'][] = __( 'Pick a show (a variable product).', 'woo-video-rs-setup' );
			return $result;
		}
		$result['product_id'] = $pid;
		$attrs = $product->get_attributes();
		if ( ! isset( $attrs[ $key ] ) || $attrs[ $key ]->is_taxonomy() ) {
			$result['errors'][] = __( 'This product has no Format option to add to.', 'woo-video-rs-setup' );
			return $result;
		}
		$have    = array_map( 'strtolower', $attrs[ $key ]->get_options() );
		$formats = array();
		foreach ( $settings['formats'] as $f ) {
			if ( isset( $in['formats'][ $f['label'] ] ) && ! in_array( strtolower( $f['label'] ), $have, true ) ) {
				$f['price'] = WVRS_Settings::decimal( $in['formats'][ $f['label'] ] );
				$formats[]  = $f;
			}
		}
		$release_after = self::release_after( $in, $settings, true );
		if ( false === $release_after ) {
			$result['errors'][] = __( 'The digital release number must be a whole number (0 or more), or blank to keep the current setting.', 'woo-video-rs-setup' );
			return $result;
		}
		if ( null !== $release_after && $release_after > 0 && 'yes' === get_post_meta( $pid, '_wcpr_enabled', true ) ) {
			$result['errors'][] = __( 'This show runs a preorder campaign, whose goal already holds it back. Switch the campaign off before setting a sales gate.', 'woo-video-rs-setup' );
			return $result;
		}
		if ( ! $formats && null === $release_after ) {
			$result['errors'][] = __( 'Nothing to do: the chosen formats are already on this show.', 'woo-video-rs-setup' );
			return $result;
		}

		$name     = $product->get_name();
		$rs_names = array();
		foreach ( $formats as $f ) {
			$rs_names[ $f['label'] ] = $name . ' - ' . $f['rs_suffix'];
		}
		if ( count( array_unique( array_map( array( __CLASS__, 'name_key' ), $rs_names ) ) ) !== count( $rs_names ) ) {
			$result['errors'][] = __( 'Two formats would get the same RepairShopr item name. Give each a different item suffix in Video Show Settings.', 'woo-video-rs-setup' );
			return $result;
		}
		$lock = self::acquire_lock();
		if ( ! $lock ) {
			$result['errors'][] = __( 'Another show is being set up right now. Try again in a minute.', 'woo-video-rs-setup' );
			return $result;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- up to 2 API calls (30s timeout) per format.
		}
		self::set_pending( $rs_names, HOUR_IN_SECONDS );
		$done    = false;
		$created = array();
		try {
			$items = self::get_rs_items( $formats, $rs_names, $settings, $result );
			if ( $result['errors'] ) {
				return $result;
			}
			try {
				// Anything but a draft counts as live (checked now: the RS calls take time).
				$published = ! in_array( get_post_status( $pid ), array( 'draft', 'pending', 'auto-draft' ), true );
				$order     = 0;
				foreach ( $product->get_children() as $child ) {
					$order = max( $order, (int) get_post_field( 'menu_order', $child ) + 1 );
				}
				foreach ( $items as $i => $item ) {
					// On a show that is already for sale, new options start disabled so
					// nobody can buy them before their Drive files are added.
					$vid       = self::make_variation( $pid, $item, $order + $i, $settings, $published ? 'private' : 'publish' );
					$created[] = $vid;
					$result['items'][ $i ]['variation_id'] = $vid;
				}
				$product = wc_get_product( $pid );
				$attrs   = $product->get_attributes();
				// A copy: WooCommerce does not notice an attribute object edited in place.
				if ( ! isset( $attrs[ $key ] ) ) {
					throw new Exception( __( 'The Format option was removed from the show meanwhile.', 'woo-video-rs-setup' ) );
				}
				// Merge into the options as they are now, in case they were edited meanwhile.
				$attr = clone $attrs[ $key ];
				// In the settings' format order (Digital Test, Digital, DVD, Blu-ray…);
				// options not in the settings keep their place after those.
				$attr->set_options( self::order_labels( array_values( array_unique( array_merge( $attr->get_options(), wp_list_pluck( wp_list_pluck( $items, 'format' ), 'label' ) ) ) ), $settings ) );
				$attrs[ $key ] = $attr;
				$product->set_attributes( $attrs );
				if ( ! $published && ! $product->get_default_attributes() && in_array( $settings['default_format'], $attrs[ $key ]->get_options(), true ) ) {
					$product->set_default_attributes( array( $key => $settings['default_format'] ) );
				}
				self::apply_release_gate( $product, $release_after );
				$product->save();
			} catch ( Throwable $e ) {
				foreach ( array_reverse( $created ) as $id ) {
					wp_delete_post( $id, true );
				}
				/* translators: %s: error message */
				$result['errors'][] = sprintf( __( 'WooCommerce: %s', 'woo-video-rs-setup' ), $e->getMessage() );
				$result['notes'][]  = __( 'Nothing was changed in WooCommerce. The RepairShopr items below will be reused if you submit the form again within an hour.', 'woo-video-rs-setup' );
				return $result;
			}
			try {
				if ( null !== $release_after && defined( 'WGDP_VERSION' ) ) {
					// Free formats that don't count (e.g. Digital Test) stay released
					// right away, including ones set up before this plugin did that.
					foreach ( $product->get_children() as $child ) {
						if ( 'yes' === get_post_meta( $child, '_wgdp_includes_digital', true )
							&& 'no' === get_post_meta( $child, '_wgdp_counts_toward_product_threshold', true )
							&& in_array( get_post_meta( $child, '_wgdp_release_mode', true ), array( '', 'inherit_from_product' ), true ) ) {
							update_post_meta( $child, '_wgdp_release_mode', 'immediate' );
						}
					}
				}
				WC_Product_Variable::sync( $pid );
				wc_delete_product_transients( $pid );
			} catch ( Throwable $e ) {
				// The show itself is saved; only this follow-up failed.
				/* translators: %s: error message */
				$result['notes'][] = sprintf( __( 'Saved, but a follow-up step failed (%s). Check the show\'s options.', 'woo-video-rs-setup' ), $e->getMessage() );
			}
			try {
				// Last, on its own: variations in the same order as the options
				// (menu order 1, 2, …). Only variations whose order changes are saved.
				$product   = wc_get_product( $pid );
				$positions = array();
				foreach ( $product->get_attributes()[ $key ]->get_options() as $i => $label ) {
					$positions[ strtolower( $label ) ] = $i + 1;
				}
				foreach ( $product->get_children() as $child ) {
					$variation = wc_get_product( $child );
					$label     = $variation ? strtolower( (string) $variation->get_attribute( $key ) ) : '';
					if ( isset( $positions[ $label ] ) && $positions[ $label ] !== $variation->get_menu_order() ) {
						$variation->set_menu_order( $positions[ $label ] );
						$variation->save();
					}
				}
			} catch ( Throwable $e ) {
				/* translators: %s: error message */
				$result['notes'][] = sprintf( __( 'Saved, but the options could not be put in order (%s).', 'woo-video-rs-setup' ), $e->getMessage() );
			}
			// Recount sales under the new gate in the background (WGDP's own cron
			// job): it scans orders and may release and grant access.
			if ( null !== $release_after && defined( 'WGDP_VERSION' ) ) {
				wp_schedule_single_event( time() + 5, 'wgdp_recalculate_sales_counters', array( $pid, 0 ) );
			}
			$result['ok']       = true;
			$result['disabled'] = $published && ! empty( $created );
			$result['gate']     = $release_after;
			$result['released'] = '1' === get_post_meta( $pid, '_wgdp_is_released', true );
			$done               = true;
		} finally {
			if ( $done ) {
				self::set_pending( $rs_names, 2 * MINUTE_IN_SECONDS );
			}
			self::release_lock( $lock );
		}
		return $result;
	}

	/** Term ID of a group category resolve_group() created in this run (0 if none). */
	private static $created_group = 0;

	/** @return string|false Lock token. A lock older than 10 minutes is taken over atomically. */
	private static function acquire_lock() {
		global $wpdb;
		$token = time() . ':' . wp_generate_password( 12, false );
		// INSERT IGNORE, not add_option(): add_option() upserts, so two requests
		// at the same instant could both think they got the lock.
		$insert = "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )";
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( $insert, self::RUN_LOCK, $token ) ) ) {
			wp_cache_delete( 'notoptions', 'options' );
			return $token;
		}
		$old = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::RUN_LOCK ) );
		if ( null === $old ) {
			return 1 === (int) $wpdb->query( $wpdb->prepare( $insert, self::RUN_LOCK, $token ) ) ? $token : false;
		}
		if ( (int) $old > time() - 10 * MINUTE_IN_SECONDS ) {
			return false;
		}
		$taken = $wpdb->update( $wpdb->options, array( 'option_value' => $token ), array( 'option_name' => self::RUN_LOCK, 'option_value' => $old ) );
		wp_cache_delete( self::RUN_LOCK, 'options' );
		return 1 === $taken ? $token : false;
	}

	/** Release the lock only if this run still holds it. */
	private static function release_lock( $token ) {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::RUN_LOCK, 'option_value' => $token ) );
		wp_cache_delete( self::RUN_LOCK, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** @return WP_Term|null|WP_Error */
	private static function resolve_group( $in, $settings ) {
		self::$created_group = 0;
		$new = sanitize_text_field( isset( $in['new_group'] ) ? $in['new_group'] : '' );
		if ( '' !== $new ) {
			$parent = (int) $settings['group_parent_id'];
			$found  = term_exists( $new, 'product_cat', $parent );
			if ( ! $found ) {
				$found = wp_insert_term( $new, 'product_cat', array( 'parent' => $parent ) );
				if ( is_wp_error( $found ) ) {
					return $found;
				}
				self::$created_group = (int) $found['term_id'];
			}
			return get_term( (int) $found['term_id'], 'product_cat' );
		}
		$id = absint( isset( $in['group_id'] ) ? $in['group_id'] : 0 );
		if ( ! $id ) {
			return null;
		}
		$term = get_term( $id, 'product_cat' );
		return ( $term && ! is_wp_error( $term ) ) ? $term : new WP_Error( 'wvrs_group', __( 'The chosen group category no longer exists.', 'woo-video-rs-setup' ) );
	}

	/** @return array|WP_Error id, reused. */
	private static function get_or_create_rs_item( $rs_name, $format, $settings ) {
		$found = WVRS_RS_Client::find_by_name( $rs_name );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		if ( count( $found ) > 1 ) {
			/* translators: %s: item name */
			return new WP_Error( 'wvrs_duplicate', sprintf( __( 'RepairShopr has more than one item named "%s". Disable or rename the extra one first.', 'woo-video-rs-setup' ), $rs_name ) );
		}
		if ( $found ) {
			$rs_id  = (int) $found[0]['id'];
			$linked = self::find_linked_product( $rs_id );
			if ( $linked ) {
				/* translators: 1: item name, 2: item number, 3: product ID */
				return new WP_Error( 'wvrs_linked', sprintf( __( 'RepairShopr already has "%1$s" (#%2$d), and WooCommerce product #%3$d already uses it. Delete that product first, or set this show up by hand.', 'woo-video-rs-setup' ), $rs_name, $rs_id, $linked ) );
			}
			// RepairShopr is the source of truth for an existing item's price and stock.
			return array(
				'id'       => $rs_id,
				'reused'   => true,
				'price'    => isset( $found[0]['price_retail'] ) && is_numeric( $found[0]['price_retail'] ) ? WVRS_Settings::decimal( $found[0]['price_retail'] ) : null,
				'quantity' => isset( $found[0]['quantity'] ) && is_numeric( $found[0]['quantity'] ) ? (int) $found[0]['quantity'] : null,
			);
		}

		$created = WVRS_RS_Client::create_product(
			array(
				'name'             => $rs_name,
				'description'      => $rs_name,
				'price_retail'     => (float) $format['price'],
				'price_cost'       => (float) $format['cost'],
				'price_wholesale'  => 0,
				'maintain_stock'   => true,
				'quantity'         => (int) $format['stock'],
				'taxable'          => true,
				'disabled'         => false,
				'product_category' => $settings['rs_category'],
				'condition'        => '',
			)
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		return array( 'id' => (int) $created['id'], 'reused' => false );
	}

	/** A product (not in the trash) linked to, or using the SKU of, an RS item. */
	private static function find_linked_product( $rs_id ) {
		global $wpdb;
		$id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE ( ( pm.meta_key = '_rs_product_id' AND pm.meta_value = %s ) OR ( pm.meta_key = '_sku' AND pm.meta_value = %s ) )
				   AND p.post_type IN ( 'product', 'product_variation' )
				   AND p.post_status NOT IN ( 'trash', 'auto-draft' )
				 LIMIT 1",
				(string) $rs_id,
				(string) $rs_id
			)
		);
		return $id;
	}

	/** @return array|WP_Error product_id, variations (label => id). On error nothing is left behind. */
	private static function build_product( $name, $description, $group, $items, $settings, $in, $campaign_end ) {
		$created = array();
		try {
			$wcpr = defined( 'WCPR_VERSION' );

			$product = new WC_Product_Variable();
			$product->set_name( $name );
			$product->set_status( 'draft' );
			$product->set_sku( $name );
			$product->set_description( $description );
			$product->set_tax_status( 'taxable' );
			$cats = array_map( 'intval', (array) $settings['wc_category_ids'] );
			if ( $group ) {
				$cats[] = (int) $group->term_id;
			}
			$product->set_category_ids( array_values( array_unique( array_filter( $cats ) ) ) );
			if ( $settings['shipping_class_id'] ) {
				$product->set_shipping_class_id( (int) $settings['shipping_class_id'] );
			}
			// Package size and weight on the product; the options inherit them.
			foreach ( array( 'weight', 'length', 'width', 'height' ) as $dim ) {
				if ( '' !== (string) $settings[ $dim ] ) {
					$product->{'set_' . $dim}( $settings[ $dim ] );
				}
			}

			$labels = wp_list_pluck( wp_list_pluck( $items, 'format' ), 'label' );
			$attr   = new WC_Product_Attribute();
			$attr->set_id( 0 );
			$attr->set_name( self::ATTRIBUTE );
			$attr->set_options( $labels );
			$attr->set_position( 0 );
			$attr->set_visible( true );
			$attr->set_variation( true );
			$product->set_attributes( array( $attr ) );
			$key = sanitize_title( self::ATTRIBUTE );
			if ( in_array( $settings['default_format'], $labels, true ) ) {
				$product->set_default_attributes( array( $key => $settings['default_format'] ) );
			}

			if ( $wcpr && ! empty( $in['campaign'] ) ) {
				$c = $settings['campaign'];
				$goal = isset( $in['goal_quantity'] ) && '' !== $in['goal_quantity'] ? max( 0, (int) $in['goal_quantity'] ) : (int) $c['goal_quantity'];
				$product->update_meta_data( '_wcpr_enabled', 'yes' );
				$product->update_meta_data( '_wcpr_campaign_name', $name );
				$product->update_meta_data( '_wcpr_goal_type', 'quantity' );
				$product->update_meta_data( '_wcpr_goal_quantity', $goal );
				$product->update_meta_data( '_wcpr_goal_unit_label', $c['unit_label'] );
				$product->update_meta_data( '_wcpr_charge_mode', 'save_charge_later' );
				$product->update_meta_data( '_wcpr_deposit_type', 'none' );
				$product->update_meta_data( '_wcpr_charge_trigger', $c['charge_trigger'] );
				$product->update_meta_data( '_wcpr_deadline_behavior', $c['deadline_behavior'] );
				$product->update_meta_data( '_wcpr_retry_enabled', $c['retry'] ? 'yes' : 'no' );
				$product->update_meta_data( '_wcpr_progress_alerts', $c['progress_alerts'] );
				if ( '' !== $campaign_end ) {
					$end = DateTime::createFromFormat( '!Y-m-d H:i:s', $campaign_end . ' 23:59:59', wp_timezone() );
					$product->update_meta_data( '_wcpr_campaign_end', $end->getTimestamp() );
				}
			}

			// A preorder campaign's goal already holds the show back; a sales gate on
			// top would hold digital access back again after customers have paid.
			if ( ! ( $wcpr && ! empty( $in['campaign'] ) ) ) {
				self::apply_release_gate( $product, self::release_after( $in, $settings ) );
			}

			$product_id = $product->save();
			if ( ! $product_id ) {
				throw new Exception( __( 'WooCommerce could not save the product.', 'woo-video-rs-setup' ) );
			}
			$created[] = $product_id;

			$variations = array();
			foreach ( $items as $i => $item ) {
				$vid                                = self::make_variation( $product_id, $item, $i + 1, $settings );
				$created[]                          = $vid;
				$variations[ $item['format']['label'] ] = $vid;
			}
			WC_Product_Variable::sync( $product_id );
			wc_delete_product_transients( $product_id );

			return array( 'product_id' => $product_id, 'variations' => $variations );
		} catch ( Exception $e ) {
			foreach ( array_reverse( $created ) as $id ) {
				wp_delete_post( $id, true );
			}
			/* translators: %s: error message */
			return new WP_Error( 'wvrs_wc', sprintf( __( 'WooCommerce: %s', 'woo-video-rs-setup' ), $e->getMessage() ) );
		}
	}

	private static function add_history( $name, $product_id ) {
		$history = get_option( self::HISTORY_OPTION, array() );
		$history = is_array( $history ) ? $history : array();
		array_unshift( $history, array( 'name' => $name, 'product_id' => (int) $product_id, 'time' => time(), 'user' => get_current_user_id() ) );
		update_option( self::HISTORY_OPTION, array_slice( $history, 0, 20 ), false );
	}
}
