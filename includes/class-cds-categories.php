<?php
/**
 * Product-category type management and service-vendor category restrictions.
 *
 * Product categories are products by default. Administrators may mark selected
 * categories as service categories; service vendors only see those categories
 * in the Dokan product form, and non-service categories are stripped if posted.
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
	 * Register category fields and vendor form restrictions.
	 */
	public function __construct() {
		add_action( 'product_cat_add_form_fields', array( $this, 'render_add_field' ) );
		add_action( 'product_cat_edit_form_fields', array( $this, 'render_edit_field' ) );
		add_action( 'created_product_cat', array( $this, 'save_category_type' ) );
		add_action( 'edited_product_cat', array( $this, 'save_category_type' ) );

		// The Dokan dashboard category picker uses WordPress term queries.
		add_filter( 'get_terms_args', array( $this, 'filter_service_vendor_categories' ), 10, 2 );

		// Also enforce the restriction on submission, not just in the UI.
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
			<p><?php esc_html_e( 'By default this category is for products. Select this to make it available to service providers.', 'camalg-services' ); ?></p>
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
				<p class="description"><?php esc_html_e( 'Unchecked categories are product categories. Service providers can select checked categories when creating or editing listings.', 'camalg-services' ); ?></p>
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

	/**
	 * Limit product_cat term queries in the service-vendor dashboard form.
	 *
	 * @param array $args       Term query arguments.
	 * @param array $taxonomies Taxonomy names.
	 * @return array
	 */
	public function filter_service_vendor_categories( $args, $taxonomies ) {
		if ( ! $this->is_service_vendor_product_form() || ! in_array( 'product_cat', (array) $taxonomies, true ) ) {
			return $args;
		}

		$args['meta_query'] = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : array();
		$args['meta_query'][] = array(
			'key'     => self::TYPE_META_KEY,
			'value'   => 'service',
			'compare' => '=',
		);

		return $args;
	}

	/**
	 * Remove non-service categories assigned to a service vendor's listing.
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
		if ( $this->correcting_terms || 'product_cat' !== $taxonomy || 'service' !== cds_get_vendor_type( (int) get_post_field( 'post_author', $object_id ) ) ) {
			return;
		}

		$assigned = wp_get_object_terms( $object_id, 'product_cat', array( 'fields' => 'ids' ) );
		if ( is_wp_error( $assigned ) || empty( $assigned ) ) {
			return;
		}

		$service_categories = array();
		foreach ( $assigned as $term_id ) {
			if ( 'service' === get_term_meta( $term_id, self::TYPE_META_KEY, true ) ) {
				$service_categories[] = (int) $term_id;
			}
		}

		if ( count( $service_categories ) === count( $assigned ) ) {
			return;
		}

		$this->correcting_terms = true;
		wp_set_object_terms( $object_id, $service_categories, 'product_cat', false );
		$this->correcting_terms = false;
	}

	/**
	 * Whether the current request is a service vendor's Dokan product form.
	 *
	 * @return bool
	 */
	private function is_service_vendor_product_form() {
		if ( is_admin() || ! is_user_logged_in() || ! function_exists( 'dokan_is_seller_dashboard' ) || ! dokan_is_seller_dashboard() ) {
			return false;
		}

		if ( 'service' !== cds_get_vendor_type( get_current_user_id() ) ) {
			return false;
		}

		global $wp;
		return isset( $wp->query_vars['products'] ) || isset( $wp->query_vars['new-product'] );
	}
}
