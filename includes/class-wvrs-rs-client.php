<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The few RepairShopr API calls this plugin needs. A show makes at most two calls
 * per format, so there is no local rate limiter: a 429 is reported to the admin.
 */
class WVRS_RS_Client {

	/** @return array|WP_Error Decoded JSON body. */
	public static function request( $method, $endpoint, $query = array(), $body = null ) {
		$key = WVRS_Settings::get_api_key();
		if ( '' === $key ) {
			return new WP_Error( 'wvrs_no_key', __( 'No RepairShopr API key is saved. Add one under Products → Video Show Settings.', 'woo-video-rs-setup' ) );
		}
		$settings = WVRS_Settings::get();
		$base     = WVRS_Settings::normalize_api_url( $settings['rs_api_url'] );
		if ( '' === $base ) {
			return new WP_Error( 'wvrs_no_url', __( 'No RepairShopr API URL is saved. Add one under Products → Video Show Settings.', 'woo-video-rs-setup' ) );
		}

		$url = $base . '/' . ltrim( $endpoint, '/' );
		if ( $query ) {
			$url = add_query_arg( array_map( 'rawurlencode', $query ), $url );
		}
		$args = array(
			'method'      => $method,
			'timeout'     => 30,
			// Never follow a redirect: it would resend the key, and turn a POST into a GET.
			'redirection' => 0,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $key,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			/* translators: %s: error message */
			return new WP_Error( 'wvrs_http', sprintf( __( 'Could not reach RepairShopr: %s', 'woo-video-rs-setup' ), $response->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );

		if ( 429 === $code || false !== stripos( $raw, 'high number of requests' ) ) {
			return new WP_Error( 'wvrs_rate_limited', __( 'RepairShopr says too many requests were made. Wait a minute and try again.', 'woo-video-rs-setup' ) );
		}
		if ( $code >= 300 && $code < 400 ) {
			/* translators: %d: HTTP status */
			return new WP_Error( 'wvrs_redirect', sprintf( __( 'RepairShopr redirected the request (HTTP %d). Check the API URL in the settings, e.g. https://yourcompany.repairshopr.com/api/v1', 'woo-video-rs-setup' ), $code ) );
		}
		if ( 401 === $code || 403 === $code ) {
			/* translators: %d: HTTP status */
			return new WP_Error( 'wvrs_auth', sprintf( __( 'RepairShopr refused the API key (HTTP %d). Check the key is correct and is allowed to view and create products.', 'woo-video-rs-setup' ), $code ) );
		}
		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			$detail = '';
			if ( is_array( $data ) && isset( $data['message'] ) ) {
				$detail = is_array( $data['message'] ) ? implode( '; ', array_map( 'strval', $data['message'] ) ) : (string) $data['message'];
			}
			/* translators: 1: HTTP status, 2: RepairShopr's message */
			return new WP_Error( 'wvrs_api', trim( sprintf( __( 'RepairShopr returned HTTP %1$d. %2$s', 'woo-video-rs-setup' ), $code, $detail ) ) );
		}
		return $data;
	}

	/**
	 * Active RS products whose name is exactly $name (spaces trimmed, case ignored).
	 *
	 * @return array|WP_Error List of RS product arrays.
	 */
	public static function find_by_name( $name ) {
		$data = self::request( 'GET', 'products', array( 'name' => $name ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$found = array();
		foreach ( isset( $data['products'] ) && is_array( $data['products'] ) ? $data['products'] : array() as $p ) {
			if ( empty( $p['id'] ) || ! empty( $p['disabled'] ) ) {
				continue;
			}
			if ( 0 === strcasecmp( trim( (string) ( isset( $p['name'] ) ? $p['name'] : '' ) ), trim( $name ) ) ) {
				$found[] = $p;
			}
		}
		return $found;
	}

	/** @return array|WP_Error The created RS product (with 'id'). */
	public static function create_product( $fields ) {
		$data = self::request( 'POST', 'products', array(), $fields );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['product']['id'] ) ) {
			return new WP_Error( 'wvrs_api', __( 'RepairShopr did not return the new item number.', 'woo-video-rs-setup' ) );
		}
		return $data['product'];
	}

	/** @return true|WP_Error */
	public static function test_connection() {
		$data = self::request( 'GET', 'products', array( 'page' => 1 ) );
		return is_wp_error( $data ) ? $data : true;
	}

	/** Link to an item in RepairShopr's web app (derived from the API URL). */
	public static function product_url( $rs_id ) {
		$settings = WVRS_Settings::get();
		$base     = preg_replace( '#/api/v\d+$#', '', WVRS_Settings::normalize_api_url( $settings['rs_api_url'] ) );
		return $base ? $base . '/products/' . rawurlencode( (string) $rs_id ) : '';
	}
}
