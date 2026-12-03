<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Products → Add Video Show (the form) and Products → Video Show Settings.
 */
class WVRS_Admin {

	const PAGE          = 'wvrs-add-show';
	const SETTINGS_PAGE = 'wvrs-settings';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_wvrs_create', array( __CLASS__, 'handle_create' ) );
		add_action( 'admin_post_wvrs_add_formats', array( __CLASS__, 'handle_add_formats' ) );
		add_action( 'admin_post_wvrs_save_settings', array( __CLASS__, 'handle_settings' ) );
		add_action( 'admin_post_wvrs_test_connection', array( __CLASS__, 'handle_test' ) );
	}

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=product', __( 'Add Video Show', 'woo-video-rs-setup' ), __( 'Add Video Show', 'woo-video-rs-setup' ), 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render_form' ) );
		add_submenu_page( 'edit.php?post_type=product', __( 'Video Show Settings', 'woo-video-rs-setup' ), __( 'Video Show Settings', 'woo-video-rs-setup' ), 'manage_options', self::SETTINGS_PAGE, array( __CLASS__, 'render_settings' ) );
	}

	private static function page_url( $page, $args = array() ) {
		return add_query_arg( array_merge( array( 'post_type' => 'product', 'page' => $page ), $args ), admin_url( 'edit.php' ) );
	}

	private static function result_key() {
		return 'wvrs_result_' . get_current_user_id();
	}

	/* ------------------------------------------------------------------ form */

	public static function handle_create() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'woo-video-rs-setup' ) );
		}
		check_admin_referer( 'wvrs_create' );
		$post = wp_unslash( $_POST );
		$in   = array(
			'show'          => isset( $post['show'] ) ? $post['show'] : '',
			'year'          => isset( $post['year'] ) ? $post['year'] : '',
			'group_id'      => isset( $post['group_id'] ) ? $post['group_id'] : 0,
			'new_group'     => isset( $post['new_group'] ) ? $post['new_group'] : '',
			'date'          => isset( $post['date'] ) ? $post['date'] : '',
			'venue'         => isset( $post['venue'] ) ? $post['venue'] : '',
			'description'   => isset( $post['description'] ) ? $post['description'] : '',
			'formats'       => array(),
			'campaign'      => ! empty( $post['campaign'] ),
			'goal_quantity' => isset( $post['goal_quantity'] ) ? $post['goal_quantity'] : '',
			'campaign_end'  => isset( $post['campaign_end'] ) ? $post['campaign_end'] : '',
		);
		if ( isset( $post['release_after'] ) ) {
			$in['release_after'] = $post['release_after'];
		}
		$include = isset( $post['include'] ) ? (array) $post['include'] : array();
		$prices  = isset( $post['price'] ) ? (array) $post['price'] : array();
		foreach ( $include as $label ) {
			$label                   = (string) $label;
			$in['formats'][ $label ] = isset( $prices[ $label ] ) ? $prices[ $label ] : '';
		}

		$result = WVRS_Creator::run( $in );
		if ( ! $result['ok'] ) {
			$result['input'] = $in; // Refill the form.
		}
		set_transient( self::result_key(), $result, HOUR_IN_SECONDS );
		wp_safe_redirect( self::page_url( self::PAGE, array( 'done' => 1 ) ) );
		exit;
	}

	public static function handle_add_formats() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'woo-video-rs-setup' ) );
		}
		check_admin_referer( 'wvrs_add_formats' );
		$post = wp_unslash( $_POST );
		$in   = array(
			'product_id'    => isset( $post['product_id'] ) ? $post['product_id'] : 0,
			'formats'       => array(),
			'release_after' => isset( $post['release_after'] ) ? $post['release_after'] : '',
		);
		$prices = isset( $post['price'] ) ? (array) $post['price'] : array();
		foreach ( isset( $post['include'] ) ? (array) $post['include'] : array() as $label ) {
			$in['formats'][ (string) $label ] = isset( $prices[ $label ] ) ? $prices[ $label ] : '';
		}
		set_transient( self::result_key(), WVRS_Creator::add_formats( $in ), HOUR_IN_SECONDS );
		wp_safe_redirect( self::page_url( self::PAGE, array( 'done' => 1 ) ) );
		exit;
	}

	/** Shows: variable products in the show categories with a custom Format option used for variations, newest first. */
	private static function existing_shows() {
		$settings = WVRS_Settings::get();
		$args     = array( 'type' => 'variable', 'limit' => 300, 'status' => array( 'publish', 'draft', 'private', 'pending' ), 'orderby' => 'date', 'order' => 'DESC', 'return' => 'ids' );
		$slugs    = array();
		foreach ( (array) $settings['wc_category_ids'] as $term_id ) {
			$term = get_term( (int) $term_id, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				$slugs[] = $term->slug;
			}
		}
		if ( $slugs ) {
			$args['category'] = $slugs;
		}
		$out = array();
		$ids = wc_get_products( $args );
		_prime_post_caches( $ids, false, true );
		foreach ( $ids as $id ) {
			$p     = wc_get_product( $id );
			$attrs = $p ? $p->get_attributes() : array();
			$key   = sanitize_title( WVRS_Creator::ATTRIBUTE );
			if ( isset( $attrs[ $key ] ) && ! $attrs[ $key ]->is_taxonomy() && $attrs[ $key ]->get_variation() ) {
				$out[ $id ] = array( 'name' => $p->get_name(), 'formats' => $attrs[ $key ]->get_options() );
			}
		}
		return $out;
	}

	public static function render_form() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$settings = WVRS_Settings::get();
		$result   = ! empty( $_GET['done'] ) ? get_transient( self::result_key() ) : false; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $result ) {
			delete_transient( self::result_key() );
		}
		$in   = ( $result && isset( $result['input'] ) ) ? $result['input'] : array();
		$val  = static function ( $key, $default = '' ) use ( $in ) {
			return isset( $in[ $key ] ) ? $in[ $key ] : $default;
		};
		$wcpr = defined( 'WCPR_VERSION' );
		echo '<div class="wrap"><h1>' . esc_html__( 'Add Video Show', 'woo-video-rs-setup' ) . '</h1>';

		if ( $result ) {
			self::render_result( $result );
		}
		if ( '' === WVRS_Settings::get_api_key() || '' === $settings['rs_api_url'] ) {
			echo '<div class="notice notice-warning"><p>' . wp_kses_post( sprintf(
				/* translators: %s: settings URL */
				__( 'Add your RepairShopr API URL and key under <a href="%s">Video Show Settings</a> first.', 'woo-video-rs-setup' ),
				esc_url( self::page_url( self::SETTINGS_PAGE ) )
			) ) . '</p></div>';
		}
		if ( defined( 'WOO_RS_PRODUCT_SYNC_VERSION' ) && version_compare( WOO_RS_PRODUCT_SYNC_VERSION, '0.5.20', '<' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Update Woo RS Product Sync to 0.5.20 or later first. Older versions may create duplicate draft products for the new RepairShopr items.', 'woo-video-rs-setup' ) . '</p></div>';
		}

		$groups = $settings['group_parent_id'] ? get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'parent' => (int) $settings['group_parent_id'] ) ) : get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		$groups = is_wp_error( $groups ) ? array() : $groups;
		$chosen = $val( 'formats', null );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wvrs-form">
			<input type="hidden" name="action" value="wvrs_create">
			<?php wp_nonce_field( 'wvrs_create' ); ?>
			<table class="form-table" role="presentation">
				<tr><th><label for="wvrs-show"><?php esc_html_e( 'Show', 'woo-video-rs-setup' ); ?></label></th>
					<td><input type="text" id="wvrs-show" name="show" class="regular-text" required value="<?php echo esc_attr( $val( 'show' ) ); ?>" placeholder="Anastasia The Musical (Youth Edition)"></td></tr>
				<tr><th><label for="wvrs-year"><?php esc_html_e( 'Year', 'woo-video-rs-setup' ); ?></label></th>
					<td><input type="text" id="wvrs-year" name="year" class="small-text" required pattern="\d{4}" value="<?php echo esc_attr( $val( 'year', wp_date( 'Y' ) ) ); ?>">
					<p class="description"><?php esc_html_e( 'Product name and SKU:', 'woo-video-rs-setup' ); ?> <strong id="wvrs-name-preview"></strong></p></td></tr>
				<tr><th><label for="wvrs-group"><?php esc_html_e( 'Group', 'woo-video-rs-setup' ); ?></label></th>
					<td><select id="wvrs-group" name="group_id"><option value="0"><?php esc_html_e( '— none —', 'woo-video-rs-setup' ); ?></option>
					<?php foreach ( $groups as $t ) : ?>
						<option value="<?php echo (int) $t->term_id; ?>" <?php selected( (int) $val( 'group_id', 0 ), (int) $t->term_id ); ?>><?php echo esc_html( $t->name ); ?></option>
					<?php endforeach; ?></select>
					<?php esc_html_e( 'or new:', 'woo-video-rs-setup' ); ?> <input type="text" id="wvrs-new-group" name="new_group" value="<?php echo esc_attr( $val( 'new_group' ) ); ?>">
					<p class="description"><?php esc_html_e( 'The performing group. A new one is added as a product category.', 'woo-video-rs-setup' ); ?></p></td></tr>
				<tr><th><label for="wvrs-date"><?php esc_html_e( 'Performance date', 'woo-video-rs-setup' ); ?></label></th>
					<td><input type="date" id="wvrs-date" name="date" value="<?php echo esc_attr( $val( 'date' ) ); ?>"></td></tr>
				<tr><th><label for="wvrs-venue"><?php esc_html_e( 'Venue', 'woo-video-rs-setup' ); ?></label></th>
					<td><input type="text" id="wvrs-venue" name="venue" class="regular-text" value="<?php echo esc_attr( $val( 'venue' ) ); ?>" placeholder="McGregor Hall in Henderson, NC"></td></tr>
				<tr><th><label for="wvrs-description"><?php esc_html_e( 'Description', 'woo-video-rs-setup' ); ?></label></th>
					<td><textarea id="wvrs-description" name="description" rows="5" class="large-text"><?php echo esc_textarea( $val( 'description' ) ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Filled in from the fields above until you edit it. You can change it later on the product page.', 'woo-video-rs-setup' ); ?></p></td></tr>
				<tr><th><?php esc_html_e( 'Formats', 'woo-video-rs-setup' ); ?></th>
					<td><table class="widefat striped" style="max-width:720px"><thead><tr><th></th><th><?php esc_html_e( 'Format', 'woo-video-rs-setup' ); ?></th><th><?php esc_html_e( 'RepairShopr item', 'woo-video-rs-setup' ); ?></th><th><?php esc_html_e( 'Price', 'woo-video-rs-setup' ); ?></th><th><?php esc_html_e( 'Stock', 'woo-video-rs-setup' ); ?></th></tr></thead><tbody>
					<?php foreach ( $settings['formats'] as $f ) :
						$on    = null === $chosen || array_key_exists( $f['label'], (array) $chosen );
						$price = ( is_array( $chosen ) && isset( $chosen[ $f['label'] ] ) ) ? $chosen[ $f['label'] ] : $f['price'];
						?>
						<tr><td><input type="checkbox" name="include[]" value="<?php echo esc_attr( $f['label'] ); ?>" <?php checked( $on ); ?>></td>
							<td><?php echo esc_html( $f['label'] ); ?><?php echo $f['digital'] ? ' <span class="description">(' . esc_html( ! empty( $f['ships'] ) ? __( '+ digital', 'woo-video-rs-setup' ) : __( 'digital only', 'woo-video-rs-setup' ) ) . ')</span>' : ''; ?></td>
							<td class="wvrs-rs-name" data-suffix="<?php echo esc_attr( $f['rs_suffix'] ); ?>"></td>
							<td>$<input type="text" name="price[<?php echo esc_attr( $f['label'] ); ?>]" value="<?php echo esc_attr( $price ); ?>" class="small-text"></td>
							<td><?php echo (int) $f['stock']; ?></td></tr>
					<?php endforeach; ?>
					</tbody></table>
					<p class="description"><?php esc_html_e( 'An existing RepairShopr item with exactly that name is reused (with its own price and stock) instead of creating a duplicate.', 'woo-video-rs-setup' ); ?></p></td></tr>
				<?php if ( defined( 'WGDP_VERSION' ) ) : ?>
				<tr><th><label for="wvrs-release"><?php esc_html_e( 'Digital release', 'woo-video-rs-setup' ); ?></label></th>
					<td><?php esc_html_e( 'Release digital access after', 'woo-video-rs-setup' ); ?> <input type="number" min="0" id="wvrs-release" name="release_after" class="small-text" value="<?php echo esc_attr( $val( 'release_after', $settings['release_after'] ) ); ?>"> <?php esc_html_e( 'total sales', 'woo-video-rs-setup' ); ?>
					<p class="description"><?php esc_html_e( 'Sales of every format that counts toward the goal (DVD and Blu-ray included) add up. 0 releases it right away; blank uses the default. Formats that don\'t count, like Digital Test, are always released right away. Not used when a preorder campaign is on (its goal holds the show instead).', 'woo-video-rs-setup' ); ?></p></td></tr>
				<?php endif; ?>
				<?php if ( $wcpr ) : ?>
				<tr><th><?php esc_html_e( 'Preorder campaign', 'woo-video-rs-setup' ); ?></th>
					<td><label><input type="checkbox" name="campaign" value="1" <?php checked( (bool) $val( 'campaign', false ) ); ?>> <?php esc_html_e( 'Run a preorder campaign for this show', 'woo-video-rs-setup' ); ?></label><br>
					<label><?php esc_html_e( 'Goal:', 'woo-video-rs-setup' ); ?> <input type="number" min="0" name="goal_quantity" class="small-text" value="<?php echo esc_attr( $val( 'goal_quantity', $settings['campaign']['goal_quantity'] ) ); ?>"> <?php echo esc_html( $settings['campaign']['unit_label'] ); ?></label>
					&nbsp; <label><?php esc_html_e( 'Ends:', 'woo-video-rs-setup' ); ?> <input type="date" name="campaign_end" value="<?php echo esc_attr( $val( 'campaign_end' ) ); ?>"></label>
					<p class="description"><?php esc_html_e( 'The campaign starts when you publish the product. Other campaign settings come from Video Show Settings and can be changed on the product page.', 'woo-video-rs-setup' ); ?></p></td></tr>
				<?php endif; ?>
			</table>
			<?php submit_button( __( 'Create in RepairShopr and WooCommerce', 'woo-video-rs-setup' ) ); ?>
		</form>
		<?php self::render_add_formats( $settings ); ?>
		<?php self::render_history(); ?>
		<script>
		( function () {
			var tpl = <?php echo wp_json_encode( $settings['description_template'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
			var $ = function ( id ) { return document.getElementById( id ); };
			var desc = $( 'wvrs-description' ), edited = desc.value !== '';
			desc.addEventListener( 'input', function () { edited = desc.value !== ''; } );
			function fmtDate( v ) {
				if ( ! /^\d{4}-\d{2}-\d{2}$/.test( v ) ) { return ''; }
				var p = v.split( '-' );
				return new Date( Date.UTC( +p[0], +p[1] - 1, +p[2] ) ).toLocaleDateString( 'en-US', { timeZone: 'UTC', month: 'long', day: 'numeric', year: 'numeric' } );
			}
			function render( fields ) {
				var fill = function ( t ) { return t.replace( /\{(\w+)\}/g, function ( m, k ) { return fields[ k ] || ''; } ); };
				return fill( tpl.replace( /\[([^\[\]]*)\]/g, function ( m, inner ) {
					var keys = inner.match( /\{(\w+)\}/g ) || [];
					for ( var i = 0; i < keys.length; i++ ) { if ( ! ( fields[ keys[ i ].slice( 1, -1 ) ] || '' ).trim() ) { return ''; } }
					return inner;
				} ) ).trim();
			}
			function update() {
				var name = $( 'wvrs-show' ).value.trim() + ' - ' + $( 'wvrs-year' ).value.trim();
				$( 'wvrs-name-preview' ).textContent = name;
				document.querySelectorAll( '.wvrs-rs-name' ).forEach( function ( td ) { td.textContent = name + ' - ' + td.dataset.suffix; } );
				if ( ! edited ) {
					var g = $( 'wvrs-new-group' ).value.trim() || ( $( 'wvrs-group' ).value !== '0' ? $( 'wvrs-group' ).selectedOptions[0].text : '' );
					desc.value = render( { show: name, group: g, date: fmtDate( $( 'wvrs-date' ).value ), venue: $( 'wvrs-venue' ).value.trim() } );
				}
			}
			var addForm = $( 'wvrs-add-form' );
			if ( addForm ) {
				addForm.addEventListener( 'submit', function () {
					var b = this.querySelector( '[type=submit]' ); if ( b ) { setTimeout( function () { b.disabled = true; }, 0 ); }
				} );
			}
			$( 'wvrs-form' ).addEventListener( 'submit', function () {
				var b = this.querySelector( '[type=submit]' ); if ( b ) { setTimeout( function () { b.disabled = true; b.value = <?php echo wp_json_encode( __( 'Working… (this can take a minute)', 'woo-video-rs-setup' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>; }, 0 ); }
			} );
			// Back button: the browser may restore the page with the button still disabled.
			window.addEventListener( 'pageshow', function () {
				document.querySelectorAll( '#wvrs-form [type=submit], #wvrs-add-form [type=submit]' ).forEach( function ( b ) { if ( b.disabled ) { b.disabled = false; b.value = b.defaultValue; } } );
			} );
			[ 'wvrs-show', 'wvrs-year', 'wvrs-group', 'wvrs-new-group', 'wvrs-date', 'wvrs-venue' ].forEach( function ( id ) {
				$( id ).addEventListener( 'input', update ); $( id ).addEventListener( 'change', update );
			} );
			update();
		} )();
		</script>
		</div>
		<?php
	}

	private static function render_add_formats( $settings ) {
		$shows = self::existing_shows();
		if ( ! $shows ) {
			return;
		}
		?>
		<hr><h2><?php esc_html_e( 'Add formats to an existing show', 'woo-video-rs-setup' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Creates the missing RepairShopr items and options (formats the show already has are skipped), and can set the digital release gate.', 'woo-video-rs-setup' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wvrs-add-form">
			<input type="hidden" name="action" value="wvrs_add_formats">
			<?php wp_nonce_field( 'wvrs_add_formats' ); ?>
			<table class="form-table" role="presentation">
				<tr><th><label for="wvrs-add-show"><?php esc_html_e( 'Show', 'woo-video-rs-setup' ); ?></label></th>
					<td><select id="wvrs-add-show" name="product_id" required><option value=""><?php esc_html_e( '— choose —', 'woo-video-rs-setup' ); ?></option>
					<?php foreach ( $shows as $id => $show ) : ?>
						<option value="<?php echo (int) $id; ?>"><?php echo esc_html( $show['name'] . ' (' . implode( ', ', $show['formats'] ) . ')' ); ?></option>
					<?php endforeach; ?></select></td></tr>
				<tr><th><?php esc_html_e( 'Formats to add', 'woo-video-rs-setup' ); ?></th><td>
					<?php foreach ( $settings['formats'] as $f ) : ?>
						<label style="display:inline-block;min-width:14em"><input type="checkbox" name="include[]" value="<?php echo esc_attr( $f['label'] ); ?>" <?php checked( $f['digital'] && empty( $f['ships'] ) ); ?>> <?php echo esc_html( $f['label'] ); ?></label>
						$<input type="text" class="small-text" name="price[<?php echo esc_attr( $f['label'] ); ?>]" value="<?php echo esc_attr( $f['price'] ); ?>"><br>
					<?php endforeach; ?></td></tr>
				<?php if ( defined( 'WGDP_VERSION' ) ) : ?>
				<tr><th><label for="wvrs-add-release"><?php esc_html_e( 'Digital release', 'woo-video-rs-setup' ); ?></label></th>
					<td><?php esc_html_e( 'Release digital access after', 'woo-video-rs-setup' ); ?> <input type="number" min="0" id="wvrs-add-release" name="release_after" class="small-text" value="" placeholder="<?php echo esc_attr( $settings['release_after'] ); ?>"> <?php esc_html_e( 'total sales', 'woo-video-rs-setup' ); ?>
					<p class="description"><?php esc_html_e( 'Blank keeps the show\'s current setting. 0 releases it right away.', 'woo-video-rs-setup' ); ?></p></td></tr>
				<?php endif; ?>
			</table>
			<?php submit_button( __( 'Add to show', 'woo-video-rs-setup' ), 'secondary' ); ?>
		</form>
		<?php
	}

	private static function render_result( $result ) {
		$class = $result['ok'] ? 'notice-success' : 'notice-error';
		echo '<div class="notice ' . esc_attr( $class ) . '">';
		if ( $result['ok'] && ! empty( $result['added'] ) ) {
			echo '<p><strong>' . wp_kses_post( sprintf(
				/* translators: %s: edit link */
				__( 'Show updated: %s', 'woo-video-rs-setup' ),
				'<a href="' . esc_url( get_edit_post_link( $result['product_id'], 'raw' ) ) . '">' . esc_html( get_the_title( $result['product_id'] ) ) . '</a>'
			) ) . '</strong></p>';
			if ( ! empty( $result['items'] ) ) {
				echo '<p>' . esc_html__( 'Next: add the Drive files to the new digital options on the product page.', 'woo-video-rs-setup' ) . '</p>';
			}
			if ( ! empty( $result['disabled'] ) ) {
				echo '<p><strong>' . esc_html__( 'The show is already for sale, so the new options were added disabled. Tick "Enabled" on each one once its Drive files are in.', 'woo-video-rs-setup' ) . '</strong></p>';
			}
			if ( isset( $result['gate'] ) && $result['gate'] > 0 && ! empty( $result['released'] ) ) {
				echo '<p>' . esc_html__( 'This show\'s digital version was already released, so the new number does not lock it again.', 'woo-video-rs-setup' ) . '</p>';
			} elseif ( isset( $result['gate'] ) && null !== $result['gate'] ) {
				echo '<p>' . esc_html( $result['gate'] > 0 ? sprintf( /* translators: %d: sales */ __( 'Digital access is now released after %d total sales.', 'woo-video-rs-setup' ), $result['gate'] ) : __( 'Digital access is now released right away.', 'woo-video-rs-setup' ) ) . '</p>';
			}
		} elseif ( $result['ok'] ) {
			echo '<p><strong>' . wp_kses_post( sprintf(
				/* translators: %s: edit link */
				__( 'Show created as a draft: %s', 'woo-video-rs-setup' ),
				'<a href="' . esc_url( get_edit_post_link( $result['product_id'], 'raw' ) ) . '">' . esc_html( get_the_title( $result['product_id'] ) ) . '</a>'
			) ) . '</strong></p>';
			echo '<p>' . esc_html__( 'Next: add the image and any Drive files on the product page, then publish it.', 'woo-video-rs-setup' ) . '</p>';
		}
		foreach ( $result['errors'] as $e ) {
			echo '<p>' . esc_html( $e ) . '</p>';
		}
		foreach ( $result['notes'] as $n ) {
			echo '<p>' . esc_html( $n ) . '</p>';
		}
		if ( ! $result['ok'] && ! empty( $result['product_id'] ) && empty( $result['added'] ) ) {
			echo '<p><a href="' . esc_url( get_edit_post_link( $result['product_id'], 'raw' ) ) . '">' . esc_html__( 'Open the existing product', 'woo-video-rs-setup' ) . '</a></p>';
		}
		if ( $result['items'] ) {
			echo '<ul style="list-style:disc;margin-left:2em">';
			foreach ( $result['items'] as $item ) {
				$rs_url = WVRS_RS_Client::product_url( $item['rs_id'] );
				echo '<li>' . esc_html( $item['label'] ) . ': ' . esc_html__( 'RepairShopr', 'woo-video-rs-setup' ) . ' <a href="' . esc_url( $rs_url ) . '" target="_blank" rel="noopener">#' . (int) $item['rs_id'] . '</a>'
					. ( $item['reused'] ? ' (' . esc_html__( 'already existed, reused', 'woo-video-rs-setup' ) . ')' : ' (' . esc_html__( 'new', 'woo-video-rs-setup' ) . ')' )
					. ( $item['variation_id'] ? ', ' . esc_html__( 'WooCommerce variation', 'woo-video-rs-setup' ) . ' #' . (int) $item['variation_id'] : '' ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	private static function render_history() {
		$history = get_option( WVRS_Creator::HISTORY_OPTION, array() );
		if ( ! is_array( $history ) || ! $history ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Recently set up', 'woo-video-rs-setup' ) . '</h2><ul>';
		foreach ( array_slice( $history, 0, 10 ) as $h ) {
			$link = get_post( $h['product_id'] ) ? '<a href="' . esc_url( get_edit_post_link( $h['product_id'], 'raw' ) ) . '">' . esc_html( $h['name'] ) . '</a>' : esc_html( $h['name'] ) . ' (' . esc_html__( 'deleted', 'woo-video-rs-setup' ) . ')';
			echo '<li>' . wp_kses_post( $link ) . ' — ' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $h['time'] ) ) . '</li>';
		}
		echo '</ul>';
	}

	/* -------------------------------------------------------------- settings */

	public static function handle_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'woo-video-rs-setup' ) );
		}
		check_admin_referer( 'wvrs_settings' );
		$post = wp_unslash( $_POST );
		$in    = isset( $post['wvrs'] ) ? (array) $post['wvrs'] : array();
		$clean = WVRS_Settings::sanitize( $in );
		update_option( WVRS_Settings::OPTION, $clean, false );
		$msg = 'saved';
		// Rows dropped as duplicates (same option name or RepairShopr item name).
		$kept    = wp_list_pluck( $clean['formats'], 'label' );
		$dropped = array();
		foreach ( isset( $in['formats'] ) ? (array) $in['formats'] : array() as $row ) {
			$label = isset( $row['label'] ) ? trim( sanitize_text_field( (string) $row['label'] ) ) : '';
			if ( '' !== $label && ! in_array( trim( str_replace( array( '[', ']', '|' ), '', $label ) ), $kept, true ) ) {
				$dropped[] = $label;
			} elseif ( '' !== $label ) {
				$kept = array_values( array_diff( $kept, array( trim( str_replace( array( '[', ']', '|' ), '', $label ) ) ) ) );
			}
		}
		if ( $dropped ) {
			set_transient( 'wvrs_dropped_' . get_current_user_id(), $dropped, 5 * MINUTE_IN_SECONDS );
		}
		if ( ! empty( $post['wvrs_clear_key'] ) ) {
			WVRS_Settings::set_api_key( '' );
		} elseif ( isset( $post['wvrs_api_key'] ) && '' !== trim( $post['wvrs_api_key'] ) ) {
			$set = WVRS_Settings::set_api_key( $post['wvrs_api_key'] );
			if ( is_wp_error( $set ) ) {
				$msg = 'key_error';
			}
		}
		wp_safe_redirect( self::page_url( self::SETTINGS_PAGE, array( 'msg' => $msg ) ) );
		exit;
	}

	public static function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'woo-video-rs-setup' ) );
		}
		check_admin_referer( 'wvrs_test_connection' );
		$test = WVRS_RS_Client::test_connection();
		set_transient( 'wvrs_test_' . get_current_user_id(), is_wp_error( $test ) ? $test->get_error_message() : 'ok', 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( self::page_url( self::SETTINGS_PAGE, array( 'msg' => 'tested' ) ) );
		exit;
	}

	public static function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s    = WVRS_Settings::get();
		$msg  = isset( $_GET['msg'] ) ? sanitize_key( $_GET['msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$upd  = isset( $_GET['update_check'] ) ? sanitize_key( $_GET['update_check'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$cats = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		$cats = is_wp_error( $cats ) ? array() : $cats;
		$ship = get_terms( array( 'taxonomy' => 'product_shipping_class', 'hide_empty' => false ) );
		$ship = is_wp_error( $ship ) ? array() : $ship;
		$accounts = ( defined( 'WGDP_VERSION' ) && class_exists( 'WGDP_Google_Auth' ) ) ? WGDP_Google_Auth::instance()->get_accounts() : array();
		$has_key  = '' !== WVRS_Settings::get_api_key();

		echo '<div class="wrap"><h1>' . esc_html__( 'Video Show Settings', 'woo-video-rs-setup' ) . '</h1>';
		if ( 'update_available' === $upd ) {
			echo '<div class="notice notice-info"><p>' . wp_kses_post( sprintf(
				/* translators: %s: plugins page URL */
				__( 'A new version is available. Update it from the <a href="%s">Plugins page</a>.', 'woo-video-rs-setup' ),
				esc_url( admin_url( 'plugins.php' ) )
			) ) . '</p></div>';
		} elseif ( 'up_to_date' === $upd ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'This plugin is up to date.', 'woo-video-rs-setup' ) . '</p></div>';
		} elseif ( 'check_failed' === $upd ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Could not check GitHub for updates right now. Try again in a few minutes.', 'woo-video-rs-setup' ) . '</p></div>';
		}
		$dropped = get_transient( 'wvrs_dropped_' . get_current_user_id() );
		if ( $dropped ) {
			delete_transient( 'wvrs_dropped_' . get_current_user_id() );
			/* translators: %s: format names */
			echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( __( 'Not saved, because another format already uses the same option name or RepairShopr item name: %s. Give each format its own item suffix.', 'woo-video-rs-setup' ), implode( ', ', (array) $dropped ) ) ) . '</p></div>';
		}
		if ( 'saved' === $msg ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Settings saved.', 'woo-video-rs-setup' ) . '</p></div>';
		} elseif ( 'key_error' === $msg ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Settings saved, but the API key could not be encrypted (no AUTH_KEY in wp-config.php), so it was not stored.', 'woo-video-rs-setup' ) . '</p></div>';
		} elseif ( 'tested' === $msg ) {
			$t = get_transient( 'wvrs_test_' . get_current_user_id() );
			delete_transient( 'wvrs_test_' . get_current_user_id() );
			if ( 'ok' === $t ) {
				echo '<div class="notice notice-success"><p>' . esc_html__( 'Connected to RepairShopr. (This checks reading products; creating them needs the key to have the Products - Create permission too.)', 'woo-video-rs-setup' ) . '</p></div>';
			} elseif ( $t ) {
				echo '<div class="notice notice-error"><p>' . esc_html( $t ) . '</p></div>';
			}
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wvrs_save_settings">
			<?php wp_nonce_field( 'wvrs_settings' ); ?>
			<h2><?php esc_html_e( 'RepairShopr', 'woo-video-rs-setup' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr><th><label for="wvrs-url"><?php esc_html_e( 'API URL', 'woo-video-rs-setup' ); ?></label></th>
					<td><input type="url" id="wvrs-url" name="wvrs[rs_api_url]" class="regular-text" value="<?php echo esc_attr( $s['rs_api_url'] ); ?>" placeholder="https://yourcompany.repairshopr.com/api/v1"></td></tr>
				<tr><th><label for="wvrs-key"><?php esc_html_e( 'API key', 'woo-video-rs-setup' ); ?></label></th>
					<td><input type="password" id="wvrs-key" name="wvrs_api_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo $has_key ? esc_attr__( '(saved — leave blank to keep)', 'woo-video-rs-setup' ) : ''; ?>">
					<?php if ( $has_key ) : ?><label><input type="checkbox" name="wvrs_clear_key" value="1"> <?php esc_html_e( 'Remove saved key', 'woo-video-rs-setup' ); ?></label><?php endif; ?>
					<p class="description"><?php esc_html_e( 'Its own key, separate from the sync plugin\'s. It needs the Products - List/Search, View and Create permissions. Stored encrypted.', 'woo-video-rs-setup' ); ?></p></td></tr>
				<tr><th><label for="wvrs-rscat"><?php esc_html_e( 'Item category', 'woo-video-rs-setup' ); ?></label></th>
					<td><input type="text" id="wvrs-rscat" name="wvrs[rs_category]" value="<?php echo esc_attr( $s['rs_category'] ); ?>">
					<p class="description"><?php esc_html_e( 'RepairShopr category for new items, by name.', 'woo-video-rs-setup' ); ?></p></td></tr>
			</table>

			<h2><?php esc_html_e( 'WooCommerce product', 'woo-video-rs-setup' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr><th><?php esc_html_e( 'Categories', 'woo-video-rs-setup' ); ?></th><td>
					<?php foreach ( $cats as $c ) : ?>
						<label style="display:inline-block;min-width:16em"><input type="checkbox" name="wvrs[wc_category_ids][]" value="<?php echo (int) $c->term_id; ?>" <?php checked( in_array( (int) $c->term_id, array_map( 'intval', (array) $s['wc_category_ids'] ), true ) ); ?>> <?php echo esc_html( $c->name ); ?></label>
					<?php endforeach; ?>
					<p class="description"><?php esc_html_e( 'Every show goes in these, plus its group\'s category.', 'woo-video-rs-setup' ); ?></p></td></tr>
				<tr><th><label for="wvrs-gp"><?php esc_html_e( 'Group categories under', 'woo-video-rs-setup' ); ?></label></th><td>
					<select id="wvrs-gp" name="wvrs[group_parent_id]"><option value="0"><?php esc_html_e( '— top level —', 'woo-video-rs-setup' ); ?></option>
					<?php foreach ( $cats as $c ) : ?><option value="<?php echo (int) $c->term_id; ?>" <?php selected( (int) $s['group_parent_id'], (int) $c->term_id ); ?>><?php echo esc_html( $c->name ); ?></option><?php endforeach; ?></select></td></tr>
				<tr><th><label for="wvrs-ship"><?php esc_html_e( 'Shipping class', 'woo-video-rs-setup' ); ?></label></th><td>
					<select id="wvrs-ship" name="wvrs[shipping_class_id]"><option value="0"><?php esc_html_e( '— none —', 'woo-video-rs-setup' ); ?></option>
					<?php foreach ( $ship as $c ) : ?><option value="<?php echo (int) $c->term_id; ?>" <?php selected( (int) $s['shipping_class_id'], (int) $c->term_id ); ?>><?php echo esc_html( $c->name ); ?></option><?php endforeach; ?></select></td></tr>
				<tr><th><label for="wvrs-weight"><?php esc_html_e( 'Package', 'woo-video-rs-setup' ); ?></label></th><td>
					<?php /* translators: %s: weight unit */ printf( esc_html__( 'Weight (%s)', 'woo-video-rs-setup' ), esc_html( get_option( 'woocommerce_weight_unit' ) ) ); ?> <input type="text" id="wvrs-weight" class="small-text" name="wvrs[weight]" value="<?php echo esc_attr( $s['weight'] ); ?>">
					&nbsp; <?php /* translators: %s: dimension unit */ printf( esc_html__( 'L × W × H (%s)', 'woo-video-rs-setup' ), esc_html( get_option( 'woocommerce_dimension_unit' ) ) ); ?>
					<input type="text" class="small-text" name="wvrs[length]" value="<?php echo esc_attr( $s['length'] ); ?>" aria-label="<?php esc_attr_e( 'Length', 'woo-video-rs-setup' ); ?>"> ×
					<input type="text" class="small-text" name="wvrs[width]" value="<?php echo esc_attr( $s['width'] ); ?>" aria-label="<?php esc_attr_e( 'Width', 'woo-video-rs-setup' ); ?>"> ×
					<input type="text" class="small-text" name="wvrs[height]" value="<?php echo esc_attr( $s['height'] ); ?>" aria-label="<?php esc_attr_e( 'Height', 'woo-video-rs-setup' ); ?>">
					<p class="description"><?php esc_html_e( 'Set on new shows for shipping; every format inherits it. Leave blank for none.', 'woo-video-rs-setup' ); ?></p></td></tr>
				<?php if ( defined( 'WGDP_VERSION' ) ) : ?>
				<tr><th><label for="wvrs-rel"><?php esc_html_e( 'Release digital after', 'woo-video-rs-setup' ); ?></label></th><td>
					<input type="number" min="0" id="wvrs-rel" class="small-text" name="wvrs[release_after]" value="<?php echo (int) $s['release_after']; ?>"> <?php esc_html_e( 'total sales (0 = right away). The default for new shows.', 'woo-video-rs-setup' ); ?></td></tr>
				<?php endif; ?>
				<tr><th><label for="wvrs-tpl"><?php esc_html_e( 'Description', 'woo-video-rs-setup' ); ?></label></th><td>
					<textarea id="wvrs-tpl" name="wvrs[description_template]" rows="3" class="large-text"><?php echo esc_textarea( $s['description_template'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Fields: {show} {group} {date} {venue}. A part in [brackets] is left out when a field in it is blank.', 'woo-video-rs-setup' ); ?></p></td></tr>
				<?php if ( defined( 'WGDP_VERSION' ) ) : ?>
				<tr><th><label for="wvrs-drive"><?php esc_html_e( 'Drive account for digital formats', 'woo-video-rs-setup' ); ?></label></th><td>
					<select id="wvrs-drive" name="wvrs[drive_account_id]"><option value=""><?php esc_html_e( '— none —', 'woo-video-rs-setup' ); ?></option>
					<?php foreach ( $accounts as $id => $a ) : ?><option value="<?php echo esc_attr( $id ); ?>" <?php selected( $s['drive_account_id'], (string) $id ); ?>><?php echo esc_html( trim( $a['label'] . ' ' . ( $a['email'] ? '(' . $a['email'] . ')' : '' ) ) ?: $id ); ?></option><?php endforeach; ?></select></td></tr>
				<?php endif; ?>
			</table>

			<h2><?php esc_html_e( 'Formats', 'woo-video-rs-setup' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Each becomes a RepairShopr item named "Show - Year - Item suffix" and a variation. Clear a row\'s format to remove it.', 'woo-video-rs-setup' ); ?></p>
			<table class="widefat striped" style="max-width:1000px"><thead><tr>
				<th><?php esc_html_e( 'Format (option name)', 'woo-video-rs-setup' ); ?></th><th><?php esc_html_e( 'RepairShopr item suffix', 'woo-video-rs-setup' ); ?></th><th><?php esc_html_e( 'Price', 'woo-video-rs-setup' ); ?></th><th><?php esc_html_e( 'Cost', 'woo-video-rs-setup' ); ?></th><th><?php esc_html_e( 'Starting stock', 'woo-video-rs-setup' ); ?></th><th><?php esc_html_e( 'Includes digital', 'woo-video-rs-setup' ); ?></th><th><?php esc_html_e( 'Ships', 'woo-video-rs-setup' ); ?></th><th><?php esc_html_e( 'Counts toward goal', 'woo-video-rs-setup' ); ?></th><th><?php esc_html_e( 'Default choice', 'woo-video-rs-setup' ); ?></th></tr></thead><tbody>
			<?php
			$rows = array_pad( $s['formats'], WVRS_Settings::MAX_FORMATS, array( 'label' => '', 'rs_suffix' => '', 'price' => '', 'cost' => '', 'stock' => 0, 'digital' => false, 'ships' => true, 'counts' => true ) );
			foreach ( $rows as $i => $f ) :
				$n = 'wvrs[formats][' . $i . ']';
				?>
				<tr><td><input type="text" name="<?php echo esc_attr( $n ); ?>[label]" value="<?php echo esc_attr( $f['label'] ); ?>"></td>
					<td><input type="text" name="<?php echo esc_attr( $n ); ?>[rs_suffix]" value="<?php echo esc_attr( $f['rs_suffix'] ); ?>"></td>
					<td><input type="text" class="small-text" name="<?php echo esc_attr( $n ); ?>[price]" value="<?php echo esc_attr( $f['price'] ); ?>"></td>
					<td><input type="text" class="small-text" name="<?php echo esc_attr( $n ); ?>[cost]" value="<?php echo esc_attr( $f['cost'] ); ?>"></td>
					<td><input type="number" min="0" class="small-text" name="<?php echo esc_attr( $n ); ?>[stock]" value="<?php echo (int) $f['stock']; ?>"></td>
					<td><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[digital]" value="1" <?php checked( ! empty( $f['digital'] ) ); ?>></td>
					<td><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[ships]" value="1" <?php checked( ! empty( $f['ships'] ) ); ?>></td>
					<td><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[counts]" value="1" <?php checked( ! empty( $f['counts'] ) ); ?>></td>
					<td><?php if ( '' !== $f['label'] ) : ?><input type="radio" name="wvrs[default_format]" value="<?php echo esc_attr( $f['label'] ); ?>" <?php checked( $s['default_format'], $f['label'] ); ?>><?php endif; ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>
			<p><label><input type="radio" name="wvrs[default_format]" value="" <?php checked( '', $s['default_format'] ); ?>> <?php esc_html_e( 'No default choice: the customer picks a format.', 'woo-video-rs-setup' ); ?></label></p>

			<?php if ( defined( 'WCPR_VERSION' ) ) : $c = $s['campaign']; ?>
			<h2><?php esc_html_e( 'Preorder campaign defaults', 'woo-video-rs-setup' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr><th><?php esc_html_e( 'Goal', 'woo-video-rs-setup' ); ?></th><td><input type="number" min="0" class="small-text" name="wvrs[campaign][goal_quantity]" value="<?php echo (int) $c['goal_quantity']; ?>"> <input type="text" name="wvrs[campaign][unit_label]" value="<?php echo esc_attr( $c['unit_label'] ); ?>"></td></tr>
				<tr><th><?php esc_html_e( 'When the goal is met', 'woo-video-rs-setup' ); ?></th><td><select name="wvrs[campaign][charge_trigger]"><option value="auto" <?php selected( $c['charge_trigger'], 'auto' ); ?>><?php esc_html_e( 'Charge everyone automatically', 'woo-video-rs-setup' ); ?></option><option value="manual" <?php selected( $c['charge_trigger'], 'manual' ); ?>><?php esc_html_e( 'Wait for me to charge', 'woo-video-rs-setup' ); ?></option></select></td></tr>
				<tr><th><?php esc_html_e( 'If the deadline passes', 'woo-video-rs-setup' ); ?></th><td><select name="wvrs[campaign][deadline_behavior]"><option value="pending" <?php selected( $c['deadline_behavior'], 'pending' ); ?>><?php esc_html_e( 'Hold orders for my review', 'woo-video-rs-setup' ); ?></option><option value="cancel" <?php selected( $c['deadline_behavior'], 'cancel' ); ?>><?php esc_html_e( 'Cancel orders', 'woo-video-rs-setup' ); ?></option></select></td></tr>
				<tr><th><?php esc_html_e( 'Retry failed charges', 'woo-video-rs-setup' ); ?></th><td><input type="checkbox" name="wvrs[campaign][retry]" value="1" <?php checked( ! empty( $c['retry'] ) ); ?>></td></tr>
				<tr><th><?php esc_html_e( 'Almost-there emails at', 'woo-video-rs-setup' ); ?></th><td><input type="text" name="wvrs[campaign][progress_alerts]" value="<?php echo esc_attr( $c['progress_alerts'] ); ?>"> %</td></tr>
			</table>
			<?php endif; ?>
			<?php submit_button(); ?>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:1em">
			<input type="hidden" name="action" value="wvrs_test_connection"><?php wp_nonce_field( 'wvrs_test_connection' ); ?>
			<?php submit_button( __( 'Test RepairShopr connection', 'woo-video-rs-setup' ), 'secondary', 'submit', false ); ?>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
			<input type="hidden" name="action" value="wvrs_check_updates"><?php wp_nonce_field( 'wvrs_check_updates' ); ?>
			<?php submit_button( __( 'Check for plugin updates', 'woo-video-rs-setup' ), 'secondary', 'submit', false ); ?>
		</form>
		</div>
		<?php
	}
}
