<?php
/**
 * A product's "AutomateNexus CRM" box: tags its buyers also get in the CRM
 * (sent with each order line as items[].tag_ids).
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Woo;

use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Settings;
use AutomateNexus\CRM\Tags;

defined( 'ABSPATH' ) || exit;

/**
 * The product box.
 */
final class Product_Box {

	const META  = '_ancrm_tag_ids';
	const FIELD = 'ancrm_product_tags';
	const NONCE = 'ancrm_product_tags_nonce';

	/**
	 * Hooks the box and its saving.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'add_meta_boxes_product', array( __CLASS__, 'add_box' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save' ) );
	}

	/**
	 * The box, beside the product.
	 *
	 * @return void
	 */
	public static function add_box() {
		add_meta_box( 'ancrm-product-tags', __( 'AutomateNexus CRM', 'automatenexus-crm' ), array( __CLASS__, 'render' ), 'product', 'side', 'default' );
	}

	/**
	 * The box's contents.
	 *
	 * @param \WP_Post $post The product's post.
	 * @return void
	 */
	public static function render( $post ) {
		if ( ! Connection::is_connected() ) {
			echo '<p class="ancrm-muted">' . esc_html__( 'Connect this site to AutomateNexus CRM to tag the buyers of this product.', 'automatenexus-crm' ) . '</p>';
			return;
		}
		$refs   = self::tags_for( (int) $post->ID );
		$tags   = Tags::all();
		$picker = array();
		foreach ( $tags as $tag ) {
			$picker[] = array(
				'id'   => $tag['id'],
				'name' => $tag['name'],
			);
		}
		wp_nonce_field( self::FIELD, self::NONCE );
		$label = Connection::label( false );
		?>
		<div class="ancrm-product-box">
			<p class="ancrm-muted"><?php esc_html_e( 'Buyers of this product also get', 'automatenexus-crm' ); ?></p>
			<input type="hidden" name="<?php echo esc_attr( self::FIELD ); ?>_shown" value="1">
			<div class="ancrm-tags" data-ancrm-tags data-name="<?php echo esc_attr( self::FIELD ); ?>[]" data-tags="<?php echo esc_attr( wp_json_encode( $picker ) ); ?>" role="group" aria-label="<?php esc_attr_e( 'Buyers of this product also get', 'automatenexus-crm' ); ?>">
				<?php foreach ( $refs as $ref ) : ?>
					<?php $name = Tags::name_of( $ref ); ?>
					<span class="ancrm-tag"><?php echo esc_html( $name ); ?>
						<?php /* translators: %s: a tag's name. */ ?>
						<button type="button" class="ancrm-tag__x" aria-label="<?php echo esc_attr( sprintf( __( 'Remove %s', 'automatenexus-crm' ), $name ) ); ?>">&#x2715;</button>
						<input type="hidden" name="<?php echo esc_attr( self::FIELD ); ?>[]" value="<?php echo esc_attr( $ref ); ?>">
					</span>
				<?php endforeach; ?>
				<input type="text" class="ancrm-tags__input" list="ancrm-product-tag-list" maxlength="60" aria-label="<?php esc_attr_e( 'Tag name', 'automatenexus-crm' ); ?>" hidden>
				<button type="button" class="button-link ancrm-link ancrm-tags__add"><?php esc_html_e( '+ Add tag', 'automatenexus-crm' ); ?></button>
			</div>
			<datalist id="ancrm-product-tag-list">
				<?php foreach ( $tags as $tag ) : ?>
					<option value="<?php echo esc_attr( $tag['name'] ); ?>"></option>
				<?php endforeach; ?>
			</datalist>
			<p class="ancrm-muted">
				<?php
				echo esc_html(
					'' !== $label
						/* translators: %s: a workspace's name, such as "Bloom & Stem · Main". */
						? sprintf( __( 'Tags come from the %s workspace. New names are made there.', 'automatenexus-crm' ), $label )
						: __( 'Tags come from the connected workspace. New names are made there.', 'automatenexus-crm' )
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Saves the box with the product.
	 *
	 * @param \WC_Product $product The product being saved.
	 * @return void
	 */
	public static function save( $product ) {
		if ( ! isset( $_POST[ self::NONCE ], $_POST[ self::FIELD . '_shown' ] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), self::FIELD ) || ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return;
		}
		$refs = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'sanitize_text_field' ) : array();
		$refs = Settings::clean_tag_refs( $refs );
		$refs = Tags::map_refs( $refs, Tags::resolve( $refs ) );
		if ( $refs ) {
			$product->update_meta_data( self::META, $refs );
		} else {
			$product->delete_meta_data( self::META );
		}
	}

	/**
	 * A product's tags (a variation's are its product's).
	 *
	 * @param int $product_id The product.
	 * @return string[]
	 */
	public static function tags_for( $product_id ) {
		if ( $product_id <= 0 ) {
			return array();
		}
		$refs = get_post_meta( $product_id, self::META, true );
		return Settings::clean_tag_refs( is_array( $refs ) ? $refs : array() );
	}
}
