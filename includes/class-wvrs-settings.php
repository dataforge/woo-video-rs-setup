<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin settings: one array option, plus the encrypted API key on its own.
 */
class WVRS_Settings {

	const OPTION     = 'wvrs_settings';
	const KEY_OPTION = 'wvrs_rs_api_key';
	const MAX_FORMATS = 8;

	public static function defaults() {
		return array(
			'rs_api_url'           => self::sync_plugin_api_url(),
			'rs_category'          => 'Videos',
			'wc_category_ids'      => array(),
			'group_parent_id'      => 0,
			'shipping_class_id'    => 0,
			// Package for shipping (store units), as on Anastasia - 2026: 1 lb, 9 x 11 x 3 in.
			'weight'               => '1',
			'length'               => '9',
			'width'                => '11',
			'height'               => '3',
			'drive_account_id'     => '',
			'description_template' => '{show} as performed by {group}[ on {date}][ at {venue}]',
			'formats'              => array(
				array( 'label' => 'Digital Test', 'rs_suffix' => 'Digital Test', 'price' => '0', 'cost' => '0', 'stock' => 999, 'digital' => true, 'ships' => false, 'counts' => false ),
				array( 'label' => 'Digital', 'rs_suffix' => 'Digital', 'price' => '20', 'cost' => '0', 'stock' => 999, 'digital' => true, 'ships' => false, 'counts' => true ),
				array( 'label' => 'DVD', 'rs_suffix' => 'DVD', 'price' => '26.95', 'cost' => '2.10', 'stock' => 0, 'digital' => true, 'ships' => true, 'counts' => true ),
				array( 'label' => 'Blu-ray', 'rs_suffix' => 'Blu-Ray', 'price' => '31.95', 'cost' => '2.90', 'stock' => 0, 'digital' => true, 'ships' => true, 'counts' => true ),
			),
			'default_format'       => '', // none: the customer picks a format
			'release_after'        => 10,
			'campaign'             => array(
				'goal_quantity'     => 10,
				'unit_label'        => 'video orders',
				'charge_trigger'    => 'auto',
				'deadline_behavior' => 'pending',
				'retry'             => true,
				'progress_alerts'   => '80, 90',
			),
		);
	}

	/** All settings, with defaults for anything not saved yet. */
	public static function get() {
		$saved    = get_option( self::OPTION, array() );
		$saved    = is_array( $saved ) ? $saved : array();
		$defaults = self::defaults();
		$settings = array_merge( $defaults, $saved );
		$settings['campaign'] = array_merge( $defaults['campaign'], isset( $saved['campaign'] ) && is_array( $saved['campaign'] ) ? $saved['campaign'] : array() );
		if ( ! is_array( $settings['formats'] ) ) {
			$settings['formats'] = $defaults['formats'];
		}
		foreach ( $settings['formats'] as $i => $f ) {
			// Saved before 'ships' existed: digital formats didn't ship, others did.
			if ( ! isset( $f['ships'] ) ) {
				$settings['formats'][ $i ]['ships'] = empty( $f['digital'] );
			}
		}
		return $settings;
	}

	public static function get_api_key() {
		$stored = get_option( self::KEY_OPTION, '' );
		return '' === $stored ? '' : WVRS_Encryption::decrypt( $stored );
	}

	/** @return true|WP_Error */
	public static function set_api_key( $key ) {
		$key = trim( (string) $key );
		if ( '' === $key ) {
			delete_option( self::KEY_OPTION );
			return true;
		}
		$encrypted = WVRS_Encryption::encrypt( $key );
		if ( is_wp_error( $encrypted ) ) {
			return $encrypted;
		}
		update_option( self::KEY_OPTION, $encrypted, false );
		return true;
	}

	/** Woo RS Product Sync's API URL, if that plugin is set up, as a starting value. */
	private static function sync_plugin_api_url() {
		return self::normalize_api_url( (string) get_option( 'woo_rs_product_sync_rs_api_url', '' ) );
	}

	/**
	 * Trim, drop a trailing slash and use https for RepairShopr hosts, so the API
	 * key is never sent in clear text (RS redirects http to https, after the
	 * request with the key has already gone out).
	 */
	public static function normalize_api_url( $url ) {
		$url = untrailingslashit( trim( (string) $url ) );
		if ( '' === $url ) {
			return '';
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( $host && preg_match( '/(^|\.)repairshopr\.com$/i', $host ) ) {
			$url = preg_replace( '#^http://#i', 'https://', $url );
		}
		return esc_url_raw( $url, array( 'https', 'http' ) );
	}

	/** Sanitize the settings form. */
	public static function sanitize( $in ) {
		$d       = self::defaults();
		$current = self::get();
		$out = array(
			'rs_api_url'           => self::normalize_api_url( isset( $in['rs_api_url'] ) ? $in['rs_api_url'] : '' ),
			'rs_category'          => sanitize_text_field( isset( $in['rs_category'] ) ? $in['rs_category'] : '' ),
			'wc_category_ids'      => array_values( array_filter( array_map( 'absint', isset( $in['wc_category_ids'] ) ? (array) $in['wc_category_ids'] : array() ) ) ),
			'group_parent_id'      => absint( isset( $in['group_parent_id'] ) ? $in['group_parent_id'] : 0 ),
			'shipping_class_id'    => absint( isset( $in['shipping_class_id'] ) ? $in['shipping_class_id'] : 0 ),
			'weight'               => self::size( isset( $in['weight'] ) ? $in['weight'] : '' ),
			'length'               => self::size( isset( $in['length'] ) ? $in['length'] : '' ),
			'width'                => self::size( isset( $in['width'] ) ? $in['width'] : '' ),
			'height'               => self::size( isset( $in['height'] ) ? $in['height'] : '' ),
			// Not on the form while Woo GDrive Permission is inactive: keep the saved value.
			'drive_account_id'     => array_key_exists( 'drive_account_id', $in ) ? sanitize_text_field( $in['drive_account_id'] ) : $current['drive_account_id'],
			'description_template' => sanitize_textarea_field( isset( $in['description_template'] ) ? $in['description_template'] : $d['description_template'] ),
			'formats'              => array(),
			'default_format'       => '',
			// Blank or invalid keeps the current default (never fall back to "release now").
			'release_after'        => ( array_key_exists( 'release_after', $in ) && ctype_digit( trim( (string) $in['release_after'] ) ) ) ? (int) $in['release_after'] : $current['release_after'],
			'campaign'             => array(),
		);

		$rows = isset( $in['formats'] ) && is_array( $in['formats'] ) ? array_slice( $in['formats'], 0, self::MAX_FORMATS ) : array();
		$seen = array();
		$seen_suffix = array();
		foreach ( $rows as $row ) {
			// [ ] break the form's price[label] fields; | splits a WooCommerce option.
			$label  = trim( str_replace( array( '[', ']', '|' ), '', sanitize_text_field( isset( $row['label'] ) ? $row['label'] : '' ) ) );
			$suffix = trim( str_replace( '|', '', sanitize_text_field( isset( $row['rs_suffix'] ) ? $row['rs_suffix'] : '' ) ) );
			$suffix = '' === $suffix ? $label : $suffix;
			// Labels and RepairShopr names must both be unique.
			if ( '' === $label || isset( $seen[ strtolower( $label ) ] ) || isset( $seen_suffix[ strtolower( $suffix ) ] ) ) {
				continue;
			}
			$seen[ strtolower( $label ) ]         = true;
			$seen_suffix[ strtolower( $suffix ) ] = true;
			$out['formats'][] = array(
				'label'     => $label,
				'rs_suffix' => $suffix,
				'price'     => self::decimal( isset( $row['price'] ) ? $row['price'] : '' ),
				'cost'      => self::decimal( isset( $row['cost'] ) ? $row['cost'] : '' ),
				'stock'     => max( 0, (int) ( isset( $row['stock'] ) ? $row['stock'] : 0 ) ),
				'digital'   => ! empty( $row['digital'] ),
				'ships'     => ! empty( $row['ships'] ),
				'counts'    => ! empty( $row['counts'] ),
			);
		}
		$default = sanitize_text_field( isset( $in['default_format'] ) ? $in['default_format'] : '' );
		foreach ( $out['formats'] as $f ) {
			if ( $f['label'] === $default ) {
				$out['default_format'] = $default;
			}
		}

		// Not on the form while Woo Conditional Preorders is inactive: keep the saved values.
		if ( ! isset( $in['campaign'] ) || ! is_array( $in['campaign'] ) ) {
			$out['campaign'] = $current['campaign'];
			return $out;
		}
		$c = $in['campaign'];
		$out['campaign'] = array(
			'goal_quantity'     => max( 0, (int) ( isset( $c['goal_quantity'] ) ? $c['goal_quantity'] : 0 ) ),
			'unit_label'        => sanitize_text_field( isset( $c['unit_label'] ) ? $c['unit_label'] : '' ),
			'charge_trigger'    => in_array( isset( $c['charge_trigger'] ) ? $c['charge_trigger'] : '', array( 'manual', 'auto' ), true ) ? $c['charge_trigger'] : 'manual',
			'deadline_behavior' => in_array( isset( $c['deadline_behavior'] ) ? $c['deadline_behavior'] : '', array( 'cancel', 'pending' ), true ) ? $c['deadline_behavior'] : 'cancel',
			'retry'             => ! empty( $c['retry'] ),
			'progress_alerts'   => sanitize_text_field( isset( $c['progress_alerts'] ) ? $c['progress_alerts'] : '' ),
		);
		return $out;
	}

	/** A positive weight/dimension as a string, '' when blank, zero or invalid (not set). */
	public static function size( $value ) {
		$value = wc_format_decimal( sanitize_text_field( (string) $value ) );
		return ( '' === $value || ! is_numeric( $value ) || (float) $value <= 0 ) ? '' : $value;
	}

	/** A non-negative price/cost as a string, '0' when blank or invalid. */
	public static function decimal( $value ) {
		$value = wc_format_decimal( sanitize_text_field( (string) $value ) );
		return ( '' === $value || ! is_numeric( $value ) || (float) $value < 0 ) ? '0' : $value;
	}
}
