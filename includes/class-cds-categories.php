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
		add_filter( 'manage_edit-product_cat_columns', array( $this, 'add_category_type_column' ) );
		add_filter( 'manage_product_cat_custom_column', array( $this, 'render_category_type_column' ), 10, 3 );
		add_filter( 'bulk_actions-edit-product_cat', array( $this, 'add_category_bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-product_cat', array( $this, 'handle_category_bulk_action' ), 10, 3 );

		add_action( 'admin_init', array( $this, 'register_settings_field' ), 20 );
		add_filter( 'sanitize_option_' . CDS_SETTINGS_KEY, array( $this, 'sanitize_category_setting' ), 99, 3 );
		add_filter( 'get_terms_args', array( $this, 'filter_product_categories' ), 10, 2 );
		add_filter( 'rest_product_cat_query', array( $this, 'filter_rest_product_categories' ), 10, 2 );
		add_action( 'set_object_terms', array( $this, 'restrict_assigned_categories' ), 10, 6 );

		// Add this default for existing installations as well as fresh installs.
		$settings = get_option( CDS_SETTINGS_KEY, array() );
		if ( is_array( $settings ) && ! array_key_exists( 'filter_categories_by_listing_type', $settings ) ) {
			$settings['filter_categories_by_listing_type'] = 1;
			update_option( CDS_SETTINGS_KEY, $settings );
		}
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
				<p class="description"><?php esc_html_e( 'Unchecked categories are product categories. When category filtering is enabled, listings can only use categories of the matching type.', 'camalg-services' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/** Save a category type using the core add/edit taxonomy form nonce. */
	public function save_category_type( $term_id ) {
		if ( ! current_user_can( 'manage_product_terms' ) ) {
			return;
		}

		$term_id = (int) $term_id;
		if ( isset( $_POST['_wpnonce_add-tag'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$nonce = sanitize_text_field( wp_unslash( $_POST['_wpnonce_add-tag'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! wp_verify_nonce( $nonce, 'add-tag' ) ) {
				return;
			}
		} elseif ( isset( $_POST['_wpnonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$nonce = sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! wp_verify_nonce( $nonce, 'update-tag_' . $term_id ) ) {
				return;
			}
		} else {
			return;
		}

		if ( isset( $_POST['cds_category_type'] ) && 'service' === sanitize_key( wp_unslash( $_POST['cds_category_type'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_term_meta( $term_id, self::TYPE_META_KEY, 'service' );
		} else {
			delete_term_meta( $term_id, self::TYPE_META_KEY );
		}
	}

	public function add_category_type_column( $columns ) {
		$columns['cds_category_type'] = __( 'Listing type', 'camalg-services' );
		return $columns;
	}

	public function render_category_type_column( $content, $column, $term_id ) {
		if ( 'cds_category_type' !== $column ) {
			return $content;
		}
		return 'service' === get_term_meta( $term_id, self::TYPE_META_KEY, true )
			? esc_html__( 'Service', 'camalg-services' )
			: esc_html__( 'Product', 'camalg-services' );
	}

	public function add_category_bulk_actions( $actions ) {
		$actions['cds_mark_service'] = __( 'Mark as service category', 'camalg-services' );
		$actions['cds_mark_product'] = __( 'Mark as product category', 'camalg-services' );
		return $actions;
	}

	public function handle_category_bulk_action( $redirect_to, $action, $term_ids ) {
		if ( ! in_array( $action, array( 'cds_mark_service', 'cds_mark_product' ), true ) || ! current_user_can( 'manage_product_terms' ) ) {
			return $redirect_to;
		}

		check_admin_referer( 'bulk-tags' );
		$updated = 0;
		foreach ( array_map( 'absint', (array) $term_ids ) as $term_id ) {
			if ( ! $term_id || ! current_user_can( 'edit_term', $term_id ) ) {
				continue;
			}
			if ( 'cds_mark_service' === $action ) {
				update_term_meta( $term_id, self::TYPE_META_KEY, 'service' );
			} else {
				delete_term_meta( $term_id, self::TYPE_META_KEY );
			}
			++$updated;
		}

		return add_query_arg( 'cds_category_types_updated', $updated, $redirect_to );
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
		$submitted = isset( $_POST[ CDS_SETTINGS_KEY ] ) && is_array( $_POST[ CDS_SETTINGS_KEY ] ) ? wp_unslash( $_POST[ CDS_SETTINGS_KEY ] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$value = is_array( $value ) ? $value : array();
		$value['filter_categories_by_listing_type'] = ! empty( $submitted['filter_categories_by_listing_type'] ) ? 1 : 0;
		return $value;
	}

	public function filter_product_categories( $args, $taxonomies ) {
		if ( ! in_array( 'product_cat', (array) $taxonomies, true ) ) {
			return $args;
		}
		$type = $this->get_current_listing_type();
		return $type ? $this->apply_category_type_query( $args, $type ) : $args;
	}

	public function filter_rest_product_categories( $args, $request ) {
		if ( ! $this->category_filtering_enabled() ) {
			return $args;
		}
		$post_id = absint( $request->get_param( 'post' ) );
		$type = $post_id ? $this->get_product_listing_type( $post_id ) : $this->get_current_listing_type();
		return $type ? $this->apply_category_type_query( $args, $type ) : $args;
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
				array( 'key' => self::TYPE_META_KEY, 'compare' => 'NOT EXISTS' ),
				array( 'key' => self::TYPE_META_KEY, 'value' => 'service', 'compare' => '!=' ),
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

	private function get_current_listing_type() {
		if ( ! $this->category_filtering_enabled() ) {
			return null;
		}
		if ( ! is_admin() && function_exists( 'cds_is_services_listing' ) && cds_is_services_listing( get_queried_object_id() ) ) {
			return 'service';
		}
		if ( ! is_admin() ) {
			if ( function_exists( 'dokan_is_seller_dashboard' ) && dokan_is_seller_dashboard() ) {
				global $wp;
				if ( isset( $wp->query_vars['products'] ) || isset( $wp->query_vars['new-product'] ) ) {
					return 'service' === cds_get_vendor_type( get_current_user_id() ) ? 'service' : 'product';
				}
				return null;
			}
			// Keep public product archives and their category dropdowns product-only.
			if ( ( function_exists( 'is_shop' ) && is_shop() ) || is_post_type_archive( 'product' ) || is_tax( 'product_cat' ) ) {
				return 'product';
			}
			return null;
		}

		global $pagenow, $post;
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
