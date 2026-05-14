<?php
/**
 * Plugin Name:       Unattached Images Cleaner
 * Plugin URI:        https://example.com/unattached-images-cleaner
 * Description:       Find and delete unattached images (media not linked to any post or page) from your WordPress media library.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Your Name
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       unattached-images-cleaner
 *
 * @package UnattachedImagesCleaner
 */

// Block direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'UIC_VERSION', '1.0.0' );
define( 'UIC_PLUGIN_FILE', __FILE__ );
define( 'UIC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'UIC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Main plugin class.
 */
final class Unattached_Images_Cleaner {

	/**
	 * Singleton instance.
	 *
	 * @var Unattached_Images_Cleaner|null
	 */
	private static $instance = null;

	/**
	 * Items per page on the admin screen.
	 */
	const PER_PAGE = 40;

	/**
	 * Required capability to manage this plugin.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Get singleton instance.
	 *
	 * @return Unattached_Images_Cleaner
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor – register hooks.
	 */
	private function __construct() {
		add_action( 'admin_menu',            array( $this, 'register_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_uic_delete', array( $this, 'handle_delete' ) );
		add_action( 'admin_notices',         array( $this, 'maybe_show_notice' ) );
	}

	/**
	 * Add a submenu page under Media.
	 */
	public function register_admin_menu() {
		add_media_page(
			__( 'Unattached Images Cleaner', 'unattached-images-cleaner' ),
			__( 'Unattached Cleaner', 'unattached-images-cleaner' ),
			self::CAPABILITY,
			'unattached-images-cleaner',
			array( $this, 'render_admin_page' )
		);
	}

	/**
	 * Enqueue small inline styles/scripts only on our screen.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		if ( 'media_page_unattached-images-cleaner' !== $hook ) {
			return;
		}

		// Tiny inline CSS – no separate file needed.
		$css = '
			.uic-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:14px;margin-top:18px;}
			.uic-card{background:#fff;border:1px solid #dcdcde;border-radius:4px;padding:10px;position:relative;}
			.uic-card img{max-width:100%;height:140px;object-fit:cover;display:block;border-radius:2px;}
			.uic-card .uic-filename{font-size:12px;margin-top:6px;word-break:break-all;}
			.uic-card .uic-meta{font-size:11px;color:#646970;margin-top:4px;}
			.uic-card input[type=checkbox]{position:absolute;top:14px;left:14px;width:20px;height:20px;}
			.uic-toolbar{display:flex;gap:10px;align-items:center;margin:14px 0;flex-wrap:wrap;}
			.uic-empty{padding:30px;text-align:center;color:#646970;background:#fff;border:1px solid #dcdcde;border-radius:4px;}
			.uic-card.is-selected{outline:2px solid #2271b1;}
		';
		wp_register_style( 'uic-admin', false );
		wp_enqueue_style( 'uic-admin' );
		wp_add_inline_style( 'uic-admin', $css );

		// Inline JS – select-all + confirm.
		$js = "
			document.addEventListener('DOMContentLoaded',function(){
				var selectAll = document.getElementById('uic-select-all');
				if(selectAll){
					selectAll.addEventListener('change',function(){
						document.querySelectorAll('input[name=\"ids[]\"]').forEach(function(cb){
							cb.checked = selectAll.checked;
							cb.closest('.uic-card').classList.toggle('is-selected', cb.checked);
						});
					});
				}
				document.querySelectorAll('input[name=\"ids[]\"]').forEach(function(cb){
					cb.addEventListener('change',function(){
						cb.closest('.uic-card').classList.toggle('is-selected', cb.checked);
					});
				});
				var form = document.getElementById('uic-form');
				if(form){
					form.addEventListener('submit',function(e){
						var count = document.querySelectorAll('input[name=\"ids[]\"]:checked').length;
						if(count===0){
							e.preventDefault();
							alert(" . wp_json_encode( __( 'Select at least one image.', 'unattached-images-cleaner' ) ) . ");
							return;
						}
						var msg = " . wp_json_encode( __( 'Permanently delete %d image(s)? This cannot be undone.', 'unattached-images-cleaner' ) ) . ";
						if(!confirm(msg.replace('%d', count))){
							e.preventDefault();
						}
					});
				}
			});
		";
		wp_register_script( 'uic-admin', '', array(), UIC_VERSION, true );
		wp_enqueue_script( 'uic-admin' );
		wp_add_inline_script( 'uic-admin', $js );
	}

	/**
	 * Query unattached image attachments.
	 *
	 * Unattached = post_parent = 0. We also exclude items used as featured images
	 * or referenced in post content (best-effort) when the "deep scan" option is on.
	 *
	 * @param int  $paged     Page number.
	 * @param bool $deep_scan Whether to also exclude images referenced in content/meta.
	 * @return WP_Query
	 */
	private function query_unattached( $paged = 1, $deep_scan = false ) {
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_parent'    => 0,
			'post_mime_type' => 'image',
			'posts_per_page' => self::PER_PAGE,
			'paged'          => max( 1, (int) $paged ),
			'orderby'        => 'date',
			'order'          => 'DESC',
		);

		if ( $deep_scan ) {
			$exclude = $this->find_referenced_attachment_ids();
			if ( ! empty( $exclude ) ) {
				$args['post__not_in'] = $exclude;
			}
		}

		return new WP_Query( $args );
	}

	/**
	 * Best-effort discovery of attachment IDs referenced elsewhere (featured images,
	 * post content URLs, common meta). Used by the optional "deep scan" mode so we
	 * don't surface images that are technically unattached but actually in use.
	 *
	 * @return int[]
	 */
	private function find_referenced_attachment_ids() {
		global $wpdb;

		$ids = array();

		// Featured images (_thumbnail_id).
		$thumb_ids = $wpdb->get_col(
			"SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value > 0"
		);
		foreach ( $thumb_ids as $id ) {
			$ids[] = (int) $id;
		}

		// Images referenced by URL in post_content. Match wp-content/uploads URLs and resolve to IDs.
		$upload_dir = wp_get_upload_dir();
		$base_url   = isset( $upload_dir['baseurl'] ) ? $upload_dir['baseurl'] : '';

		if ( $base_url ) {
			$like  = '%' . $wpdb->esc_like( $base_url ) . '%';
			$rows  = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_content FROM {$wpdb->posts} WHERE post_status IN ('publish','draft','pending','private','future') AND post_content LIKE %s",
					$like
				)
			);
			$regex = '#' . preg_quote( $base_url, '#' ) . '/([^\s"\'<>)]+\.(?:jpe?g|png|gif|webp|svg|bmp|avif))#i';
			foreach ( $rows as $content ) {
				if ( preg_match_all( $regex, $content, $matches ) ) {
					foreach ( $matches[1] as $relative_path ) {
						$attach_id = $this->attachment_id_from_relative_path( $relative_path );
						if ( $attach_id ) {
							$ids[] = $attach_id;
						}
					}
				}
			}
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Resolve a relative upload path (e.g. "2024/05/image.jpg" or "2024/05/image-300x200.jpg")
	 * back to an attachment ID by matching against _wp_attached_file meta.
	 *
	 * @param string $relative_path Path relative to the uploads base dir.
	 * @return int Attachment ID or 0.
	 */
	private function attachment_id_from_relative_path( $relative_path ) {
		global $wpdb;

		// Strip any "-WxH" size suffix before extension to get the original file path.
		$original = preg_replace( '/-\d+x\d+(\.\w+)$/', '$1', $relative_path );

		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1",
				$original
			)
		);

		return (int) $id;
	}

	/**
	 * Render the admin screen.
	 */
	public function render_admin_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'unattached-images-cleaner' ) );
		}

		$paged     = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		$deep_scan = ! empty( $_GET['deep_scan'] );

		$query = $this->query_unattached( $paged, $deep_scan );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Unattached Images Cleaner', 'unattached-images-cleaner' ); ?></h1>
			<p>
				<?php esc_html_e( 'These images are not attached to any post or page. Review carefully before deleting — deletions are permanent.', 'unattached-images-cleaner' ); ?>
			</p>

			<form method="get" action="">
				<input type="hidden" name="page" value="unattached-images-cleaner" />
				<label>
					<input type="checkbox" name="deep_scan" value="1" <?php checked( $deep_scan ); ?> onchange="this.form.submit()" />
					<?php esc_html_e( 'Deep scan: also hide images used as featured images or referenced in post content (slower, recommended).', 'unattached-images-cleaner' ); ?>
				</label>
			</form>

			<?php if ( ! $query->have_posts() ) : ?>
				<div class="uic-empty">
					<strong><?php esc_html_e( 'No unattached images found.', 'unattached-images-cleaner' ); ?></strong>
				</div>
			<?php else : ?>
				<form id="uic-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="uic_delete" />
					<?php wp_nonce_field( 'uic_delete_action', 'uic_nonce' ); ?>

					<div class="uic-toolbar">
						<label>
							<input type="checkbox" id="uic-select-all" />
							<strong><?php esc_html_e( 'Select all on this page', 'unattached-images-cleaner' ); ?></strong>
						</label>
						<button type="submit" class="button button-primary">
							<?php esc_html_e( 'Delete Selected Permanently', 'unattached-images-cleaner' ); ?>
						</button>
						<span class="description">
							<?php
							/* translators: %d: total count */
							printf( esc_html__( 'Total unattached: %d', 'unattached-images-cleaner' ), (int) $query->found_posts );
							?>
						</span>
					</div>

					<div class="uic-grid">
						<?php while ( $query->have_posts() ) : $query->the_post(); ?>
							<?php
							$id        = get_the_ID();
							$thumb_url = wp_get_attachment_image_url( $id, 'medium' );
							if ( ! $thumb_url ) {
								$thumb_url = wp_get_attachment_url( $id );
							}
							$filename = wp_basename( get_attached_file( $id ) );
							$filesize = size_format( (int) filesize( get_attached_file( $id ) ) );
							?>
							<label class="uic-card">
								<input type="checkbox" name="ids[]" value="<?php echo esc_attr( $id ); ?>" />
								<img src="<?php echo esc_url( $thumb_url ); ?>" alt="" loading="lazy" />
								<div class="uic-filename"><?php echo esc_html( $filename ); ?></div>
								<div class="uic-meta">
									<?php echo esc_html( get_the_date() ); ?> &middot; <?php echo esc_html( $filesize ); ?>
								</div>
							</label>
						<?php endwhile; ?>
					</div>

					<?php $this->render_pagination( $query, $paged, $deep_scan ); ?>
				</form>
			<?php endif; ?>
			<?php wp_reset_postdata(); ?>
		</div>
		<?php
	}

	/**
	 * Render pagination links.
	 *
	 * @param WP_Query $query     The query.
	 * @param int      $paged     Current page.
	 * @param bool     $deep_scan Deep scan flag.
	 */
	private function render_pagination( $query, $paged, $deep_scan ) {
		if ( $query->max_num_pages <= 1 ) {
			return;
		}

		$base = add_query_arg(
			array(
				'page'      => 'unattached-images-cleaner',
				'deep_scan' => $deep_scan ? 1 : false,
				'paged'     => '%#%',
			),
			admin_url( 'upload.php' )
		);

		$links = paginate_links(
			array(
				'base'      => $base,
				'format'    => '',
				'current'   => $paged,
				'total'     => $query->max_num_pages,
				'prev_text' => __( '« Previous', 'unattached-images-cleaner' ),
				'next_text' => __( 'Next »', 'unattached-images-cleaner' ),
			)
		);

		if ( $links ) {
			echo '<div class="tablenav"><div class="tablenav-pages" style="margin:18px 0;">' . wp_kses_post( $links ) . '</div></div>';
		}
	}

	/**
	 * Handle deletion POST request.
	 */
	public function handle_delete() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'unattached-images-cleaner' ) );
		}

		check_admin_referer( 'uic_delete_action', 'uic_nonce' );

		$ids = isset( $_POST['ids'] ) ? (array) wp_unslash( $_POST['ids'] ) : array();
		$ids = array_map( 'intval', $ids );
		$ids = array_filter( $ids );

		$deleted = 0;
		$failed  = 0;

		foreach ( $ids as $id ) {
			$post = get_post( $id );

			// Safety re-check: must be an attachment AND unattached.
			if ( ! $post || 'attachment' !== $post->post_type || 0 !== (int) $post->post_parent ) {
				$failed++;
				continue;
			}

			// wp_delete_attachment( $id, true ) forces permanent deletion AND removes files from disk.
			$result = wp_delete_attachment( $id, true );
			if ( $result ) {
				$deleted++;
			} else {
				$failed++;
			}
		}

		$redirect = add_query_arg(
			array(
				'page'        => 'unattached-images-cleaner',
				'uic_deleted' => $deleted,
				'uic_failed'  => $failed,
			),
			admin_url( 'upload.php' )
		);

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Show admin notice after deletion.
	 */
	public function maybe_show_notice() {
		if ( ! isset( $_GET['page'] ) || 'unattached-images-cleaner' !== $_GET['page'] ) {
			return;
		}
		if ( ! isset( $_GET['uic_deleted'] ) && ! isset( $_GET['uic_failed'] ) ) {
			return;
		}

		$deleted = isset( $_GET['uic_deleted'] ) ? (int) $_GET['uic_deleted'] : 0;
		$failed  = isset( $_GET['uic_failed'] )  ? (int) $_GET['uic_failed']  : 0;

		if ( $deleted > 0 ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of images deleted */
						_n( '%d image deleted permanently.', '%d images deleted permanently.', $deleted, 'unattached-images-cleaner' ),
						$deleted
					)
				)
			);
		}
		if ( $failed > 0 ) {
			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of failed items */
						_n( '%d image could not be deleted.', '%d images could not be deleted.', $failed, 'unattached-images-cleaner' ),
						$failed
					)
				)
			);
		}
	}
}

// Bootstrap.
Unattached_Images_Cleaner::instance();
