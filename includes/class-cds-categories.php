<?php
/**
 * Product-category type management and listing-type category restrictions.
 *
 * Product categories are the default. Administrators may mark categories for
 * services; product forms can then be restricted to categories matching the
 * listing type. The restriction is configurable in plugin settings.
 *
 * @package Camalg_Dokan_Services
 */

defined( 'ABSPATH' ) || exit;

final class CDS_Categories {

	/** Term meta key set only for service categories. */
	const TYPE_META_KEY = '_cds_category_type';

	/** Prevent recursion while correcting assigned terms. */
	private $correcting_terms = false;

	/**
	 * Register category fields, settings and listing category restrictions.
	 */
	public function __construct() {
		add_action( 'product_cat_add_form_fields', array( $this, 'render_add_field' ) );
		add_action( 'product_cat_edit_form_fields', array( $this, 'render_edit_field' ) );
		add_action( 'created_product_cat', array( $this, 'save_category_type' ) );
		add_action( 'edited_product_cat', array( $this, 'save_category_type' ) );

		add_action( 'admin_init', array( $this, 'register_settings_field' ), 20 );
		add_filter( 'sanitize_option_' . CDS_SETTINGS_KEY, array( $this, 'sanitize_category_setting' ), 99, 3 );

		// Dokan and WordPress term queries used by frontend and admin editors.
		add_filter( 'get_terms_args', array( $this, 'filter_product_categories' ), 10, 2 );
		add_filter( 'rest_product_cat_query', array( $this, 'filter_rest_product_categories' ), 10, 2 );

		// Enforce the category type on submitted assignments as well as in UI.
		add_action( 'set_object_terms', array( $this, 'restrict_assigned_categories' ), 10, 6 );
	}

	/**
	 * Render the category type checkbox on the add screen.
	 *
	 * @return void
	 */
	public function render_add_field() {
		?>
		<div class="form-field term-cds-category-type-wrap">
			<label for="cds-category-service">
				<input type="checkbox" id="cds-category-service" name="cds_category_type" value="service" />
				<?php esc_html_e( 'Service category', 'camalg-services' ); ?>
			</label>
			<p><?php esc_html_e( 'By default this category is for products. Select this to make it available to service listings.', 'camalg-services' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render the category type checkbox on the edit screen.
	 *
	 * @param WP_Term $term Product category term.
	 * @return void
	 */
	public function render_edit_field( $term ) {
		$is_service = 'service' === get_term_meta( $term->term_id, self::TYPE_META_KEY, true );
		?>
		<tr class="form-field term-cds-category-type-wrap">
			<th scope="row"><label for="cds-category-service"><?php esc_html_e( 'Category type', 'camalg-services' ); ?></label></th>
			<td>
				<label for="cds-category-service">
					<input type="checkbox" id="cds-category-service" name="cds_category_type" value="service" <?php checked( $is_service ); ?> />
					<?php esc_html_e( 'Service category', 'camalg-services' ); ?>
				</label>
				<p class="description"><?php esc_html_e( 'Unchecked categories are product categories. When category filtering is enabled, service listings can only use checked categories.', 'camalg-services' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Save the category type. Missing checkbox means the default product type.
	 *
	 * @param int $term_id Product category term ID.
	 * @return void
	 */
	public function save_category_type( $term_id ) {
		if ( ! current_user_can( 'manage_product_terms' ) ) {
			return;
		}

		if ( isset( $_POST['cds_category_type'] ) && 'service' === sanitize_key( wp_unslash( $_POST['cds_category_type'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_term_meta( $term_id, self::TYPE_META_KEY, 'service' );
		} else {
			delete_term_meta( $term_id, self::TYPE_META_KEY );
		}
	}

	/** Register the category filtering toggle on the plugin settings page. */
	public function register_settings_field() {
		add_settings_field(
			'cds_filter_categories_by_listing_type',
			__( 'Filter categories by listing type', 'camalg-services' ),
			array( $this, 'render_category_setting' ),
			'camalg-services',
			'cds_general'
		);
	}

	/** Render the category filtering setting. */
	public function render_category_setting() {
		$enabled = (int) cds_get_setting( 'filter_categories_by_listing_type', 1 );
		printf(
			'<label><input type="checkbox" name="%1$s[filter_categories_by_listing_type]" value="1" %2$s /> %3$s</label>',
			esc_attr( CDS_SETTINGS_KEY ),
			checked( $enabled, 1, false ),
			esc_html__( 'Show only categories matching the product or service listing type in product editors, and prevent mismatched assignments.', 'camalg-services' )
		);
	}

	/**
	 * Preserve the setting when the main settings sanitizer runs.
	 *
	 * @param array  $value         Sanitized settings.
	 * @param string $option        Option name.
	 * @param array  $original_value Original submitted value.
	 * @return array
	 */
	public function sanitize_category_setting( $value, $option, $original_value ) {
		$submitted = isset( $_POST[ CDS_SETTINGS_KEY ] ) && is_array( $_POST[ CDS_SETTINGS_KEY ] ) ? wp_unslash( $_POST[ CDS_SETTINGS_KEY ] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$value     = is_array( $value ) ? $value : array();
		$value['filter_categories_by_listing_type'] = ! empty( $submitted['filter_categories_by_listing_type'] ) ? 1 : 0;

		return $value;
	}

	/**
	 * Restrict product-category term queries for the current listing context.
	 *
	 * @param array $args       Term query arguments.
	 * @param array $taxonomies Taxonomy names.
	 * @return array
	 */
	public function filter_product_categories( $args, $taxonomies ) {
		if ( ! in_array( 'product_cat', (array) $taxonomies, true ) ) {
			return $args;
		}

		$type = $this->get_current_listing_type();
		if ( ! $type ) {
			return $args;
		}

		return $this->apply_category_type_query( $args, $type );
	}

	/**
	 * Restrict product categories requested through the block editor REST API.
	 *
	 * @param array           $args    Term query arguments.
	 * @param WP_REST_Request $request REST request.
	 * @return array
	 */
	public function filter_rest_product_categories( $args, $request ) {
		if ( ! $this->category_filtering_enabled() ) {
			return $args;
		}

		$post_id = absint( $request->get_param( 'post' ) );
		$type    = $post_id ? $this->get_product_listing_type( $post_id ) : $this->get_current_listing_type();
		if ( ! $type ) {
			return $args;
		}

		return $this->apply_category_type_query( $args, $type );
	}

	/**
	 * Add the taxonomy term-meta query for a product or service listing.
	 *
	 * @param array  $args Term query arguments.
	 * @param string $type Listing type.
	 * @return array
	 */
	private function apply_category_type_query( $args, $type ) {
		if ( ! $this->category_filtering_enabled() ) {
			return $args;
		}

		$args['meta_query'] = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : array();
		if ( 'service' === $type ) {
			$args['meta_query'][] = array(
				'key'     => self::TYPE_META_KEY,
				'value'   => 'service',
				'compare' => '=',
			);
		} else {
			$args['meta_query'][] = array(
				'relation' => 'OR',
				array(
					'key'     => self::TYPE_META_KEY,
				'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => self::TYPE_META_KEY,
				'value'   => 'service',
				'compare' => '!=',
				),
			);
		}

		return $args;
	}

	/**
	 * Remove mismatched categories from a listing assignment when enabled.
	 *
	 * @param int    $object_id  Product ID.
	 * @param array  $terms      Submitted terms.
	 * @param array  $tt_ids     Term taxonomy IDs.
	 * @param string $taxonomy   Taxonomy name.
	 * @param bool   $append     Whether terms were appended.
	 * @param array  $old_tt_ids Previously assigned term taxonomy IDs.
	 * @return void
	 */
	public function restrict_assigned_categories( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		if ( $this->correcting_terms || 'product_cat' !== $taxonomy || ! $this->category_filtering_enabled() ) {
			return;
		}

		$type = $this->get_product_listing_type( $object_id );
		if ( ! $type ) {
			return;
		}

		$assigned = wp_get_object_terms( $object_id, 'product_cat', array( 'fields' => 'ids' ) );
		if ( is_wp_error( $assigned ) || empty( $assigned ) ) {
			return;
		}

		$matching = array();
		foreach ( $assigned as $term_id ) {
			$is_service_category = 'service' === get_term_meta( $term_id, self::TYPE_META_KEY, true );
			if ( ( 'service' === $type && $is_service_category ) || ( 'product' === $type && ! $is_service_category ) ) {
				$matching[] = (int) $term_id;
			}
		}

		if ( count( $matching ) === count( $assigned ) ) {
			return;
		}

		$this->correcting_terms = true;
		wp_set_object_terms( $object_id, $matching, 'product_cat', false );
		$this->correcting_terms = false;
	}

	/**
	 * Resolve the type for a product in the wp-admin editor or REST editor.
	 * Stored listing type takes precedence; new listings fall back to vendor type.
	 *
	 * @param int $post_id Product ID.
	 * @return string|null
	 */
	private function get_product_listing_type( $post_id ) {
		$listing_type = get_post_meta( $post_id, CDS_LISTING_TYPE_KEY, true );
		if ( in_array( $listing_type, array( 'service', 'store' ), true ) ) {
			return 'service' === $listing_type ? 'service' : 'product';
		}

		$author_id = (int) get_post_field( 'post_author', $post_id );
		return $author_id && 'service' === cds_get_vendor_type( $author_id ) ? 'service' : 'product';
	}

	/**
	 * Resolve a listing type for the current product-edit request.
	 *
	 * @return string|null
	 */
	private function get_current_listing_type() {
		if ( ! $this->category_filtering_enabled() ) {
			return null;
		}

		if ( ! is_admin() ) {
			if ( ! is_user_logged_in() || ! function_exists( 'dokan_is_seller_dashboard' ) || ! dokan_is_seller_dashboard() ) {
				return null;
			}

			$type = cds_get_vendor_type( get_current_user_id() );
			global $wp;
			if ( ! isset( $wp->query_vars['products'] ) && ! isset( $wp->query_vars['new-product'] ) ) {
				return null;
			}

			return 'service' === $type ? 'service' : 'product';
		}

		$post_id = 0;
		foreach ( array( 'post', 'post_ID', 'post_id' ) as $key ) {
			if ( isset( $_REQUEST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$post_id = absint( $_REQUEST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( $post_id ) {
					break;
				}
			}
		}

		global $post;
		if ( ! $post_id && isset( $post->ID ) ) {
			$post_id = (int) $post->ID;
		}

		if ( $post_id && 'product' === get_post_type( $post_id ) ) {
			return $this->get_product_listing_type( $post_id );
		}

		// On post-new.php, an explicitly selected vendor author can identify a service.
		$author_id = isset( $_REQUEST['post_author'] ) ? absint( $_REQUEST['post_author'] ) : get_current_user_id(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return $author_id && 'service' === cds_get_vendor_type( $author_id ) ? 'service' : 'product';
	}

	/** Whether category filtering is enabled. */
	private function category_filtering_enabled() {
		return (bool) cds_get_setting( 'filter_categories_by_listing_type', 1 );
	}
}
