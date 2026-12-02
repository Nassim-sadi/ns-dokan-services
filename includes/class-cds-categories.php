<?php
/**
 * Product-category type management and listing-type category restrictions.
 *
 * @package Camalg_Dokan_Services
 */

defined( 'ABSPATH' ) || exit;

final class CDS_Categories {

	const TYPE_META_KEY = '_cds_category_type';
	private $correcting_terms = false;

	public function __construct() {
		add_action( 'product_cat_add_form_fields', array( $this, 'render_add_field' ) );
		add_action( 'product_cat_edit_form_fields', array( $this, 'render_edit_field' ) );
		add_action( 'created_product_cat', array( $this, 'save_category_type' ) );
		add_action( 'edited_product_cat', array( $this, 'save_category_type' ) );

		add_action( 'admin_init', array( $this, 'register_settings_field' ), 20 );
		add_filter( 'sanitize_option_' . CDS_SETTINGS_KEY, array( $this, 'sanitize_category_setting' ), 99, 3 );

		add_filter( 'get_terms_args', array( $this, 'filter_product_categories' ), 10, 2 );
		add_filter( 'rest_product_cat_query', array( $this, 'filter_rest_product_categories' ), 10, 2 );
		add_action( 'set_object_terms', array( $this, 'restrict_assigned_categories' ), 10, 6 );
	}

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

	public function save_category_type( $term_id ) {
		if ( ! current_user_can( 'manage_product_terms' ) ) {
			return;
		}

		$nonce_valid = isset( $_POST['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'update-tag_' . (int) $term_id );
		if ( ! $nonce_valid && isset( $_POST['_wpnonce'] ) ) {
			return;
		}

		if ( isset( $_POST['cds_category_type'] ) && 'service' === sanitize_key( wp_unslash( $_POST['cds_category_type'] ) ) ) {
			update_term_meta( (int) $term_id, self::TYPE_META_KEY, 'service' );
		} else {
			delete_term_meta( (int) $term_id, self::TYPE_META_KEY );
		}
	}

	public function register_settings_field() {
		add_settings_field(
			'cds_filter_categories_by_listing_type',
			__( 'Filter categories by listing type', 'camalg-services' ),
			array( $this, 'render_category_setting' ),
			'camalg-services',
			'cds_general'
		);
	}

	public function render_category_setting() {
		$enabled = (int) cds_get_setting( 'filter_categories_by_listing_type', 1 );
		printf(
			'<label><input type="checkbox" name="%1$s[filter_categories_by_listing_type]" value="1" %2$s /> %3$s</label>',
			esc_attr( CDS_SETTINGS_KEY ),
			checked( $enabled, 1, false ),
			esc_html__( 'Show only categories matching the product or service listing type in product editors and archive/category dropdowns, and prevent mismatched assignments.', 'camalg-services' )
		);
	}

	public function sanitize_category_setting( $value, $option, $original_value ) {
		$submitted = isset( $_POST[ CDS_SETTINGS_KEY ] ) && is_array( $_POST[ CDS_SETTINGS_KEY ] ) ? wp_unslash( $_POST[ CDS_SETTINGS_KEY ] ) : array();
		$value = is_array( $value ) ? $value : array();
		$value['filter_categories_by_listing_type'] = ! empty( $submitted['filter_categories_by_listing_type'] ) ? 1 : 0;
		return $value;
	}

	/**
	 * Filter term queries for wp-admin product editors, Dokan forms, and public archives.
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

	public function filter_rest_product_categories( $args, $request ) {
		if ( ! $this->category_filtering_enabled() ) {
			return $args;
		}

		$post_id = absint( $request->get_param( 'post' ) );
		$type = $post_id ? $this->get_product_listing_type( $post_id ) : $this->get_current_listing_type();
		if ( ! $type ) {
			return $args;
		}

		return $this->apply_category_type_query( $args, $type );
	}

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

	public function restrict_assigned_categories( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		if ( $this->correcting_terms || 'product_cat' !== $taxonomy || ! $this->category_filtering_enabled() ) {
			return;
		}

		$type = $this->get_product_listing_type( (int) $object_id );
		if ( ! $type ) {
			return;
		}

		$assigned = wp_get_object_terms( (int) $object_id, 'product_cat', array( 'fields' => 'ids' ) );
		if ( is_wp_error( $assigned ) || empty( $assigned ) ) {
			return;
		}

		$matching = array();
		foreach ( $assigned as $term_id ) {
			$is_service_category = 'service' === get_term_meta( (int) $term_id, self::TYPE_META_KEY, true );
			if ( ( 'service' === $type && $is_service_category ) || ( 'product' === $type && ! $is_service_category ) ) {
				$matching[] = (int) $term_id;
			}
		}

		if ( count( $matching ) === count( $assigned ) ) {
			return;
		}

		$this->correcting_terms = true;
		wp_set_object_terms( (int) $object_id, $matching, 'product_cat', false );
		$this->correcting_terms = false;
	}

	private function get_product_listing_type( $post_id ) {
		$post_id = (int) $post_id;
		if ( ! $post_id || 'product' !== get_post_type( $post_id ) ) {
			return null;
		}

		$listing_type = get_post_meta( $post_id, CDS_LISTING_TYPE_KEY, true );
		if ( 'service' === $listing_type ) {
			return 'service';
		}
		if ( 'store' === $listing_type ) {
			return 'product';
		}

		$author_id = (int) get_post_field( 'post_author', $post_id );
		return $author_id && 'service' === cds_get_vendor_type( $author_id ) ? 'service' : 'product';
	}

	/** Resolve the context without filtering unrelated term screens. */
	private function get_current_listing_type() {
		if ( ! $this->category_filtering_enabled() ) {
			return null;
		}

		// Public services listing page: service categories only.
		if ( ! is_admin() && function_exists( 'cds_is_services_listing' ) && cds_is_services_listing( get_queried_object_id() ) ) {
			return 'service';
		}

		// Frontend Dokan product form: type is determined by the current vendor.
		if ( ! is_admin() ) {
			if ( ! is_user_logged_in() || ! function_exists( 'dokan_is_seller_dashboard' ) || ! dokan_is_seller_dashboard() ) {
				// Normal product shop/search/category archives use product categories.
				if ( function_exists( 'is_shop' ) && ( is_shop() || is_post_type_archive( 'product' ) || is_tax( 'product_cat' ) || is_search() ) ) {
					return 'product';
				}
				return null;
			}

			global $wp;
			if ( ! isset( $wp->query_vars['products'] ) && ! isset( $wp->query_vars['new-product'] ) ) {
				return null;
			}
			return 'service' === cds_get_vendor_type( get_current_user_id() ) ? 'service' : 'product';
		}

		// Only wp-admin product add/edit screens, never the category manager or other term screens.
		global $pagenow;
		if ( ! isset( $pagenow ) || ! in_array( $pagenow, array( 'post.php', 'post-new.php' ), true ) ) {
			return null;
		}

		$post_id = 0;
		foreach ( array( 'post', 'post_ID', 'post_id' ) as $key ) {
			if ( isset( $_REQUEST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$post_id = absint( wp_unslash( $_REQUEST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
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

		if ( 'post-new.php' === $pagenow ) {
			$author_id = isset( $_REQUEST['post_author'] ) ? absint( wp_unslash( $_REQUEST['post_author'] ) ) : get_current_user_id(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return $author_id && 'service' === cds_get_vendor_type( $author_id ) ? 'service' : 'product';
		}

		return null;
	}

	private function category_filtering_enabled() {
		return (bool) cds_get_setting( 'filter_categories_by_listing_type', 1 );
	}
}
