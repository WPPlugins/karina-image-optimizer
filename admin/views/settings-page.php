<?php
/**
 * Settings page template.
 *
 * Included from Settings_Page::render(), which provides:
 *
 * @var array  $karina_io_stats   Counters.
 * @var array  $karina_io_status  Status pill { class, label }.
 * @var array  $karina_io_checks  Server checks.
 * @var int    $karina_io_saved   Bytes saved in total.
 * @var float  $karina_io_percent Average saving, in percent.
 * @var bool   $karina_io_webp    Whether uploads are converted to WebP.
 * @var array  $karina_io_queue    Queue snapshot (Queue::snapshot()).
 * @var bool   $karina_io_active   Whether a queue run is running or paused.
 * @var int    $karina_io_eligible Images "optimize all" would process.
 * @var array  $karina_io_types    Featured post types (slug => label).
 * @var array  $karina_io_targets  Start choices: key => { count, label }.
 * @var string $karina_io_blocked  Why the queue cannot run, or ''.
 * @var array  $karina_io_failures Recent failures { id, message }.
 * @var bool   $karina_io_no_cron  Whether WP-Cron is disabled.
 * @var bool   $karina_io_buy_tokens Whether the last error means the token balance ran out.
 * @var string $karina_io_notice  One-off notice key.
 * @var array  $karina_io_tabs    Tabs: key => label.
 * @var string $karina_io_tab     Tab shown first.
 *
 * @package Karina_Image_Optimizer
 */

use Karina_Image_Optimizer\Admin\Ajax;
use Karina_Image_Optimizer\Admin\Settings_Page;
use Karina_Image_Optimizer\Queue;
use Karina_Image_Optimizer\Settings;

defined( 'ABSPATH' ) || exit;

$karina_io_saved_text = $karina_io_saved > 0 ? size_format( $karina_io_saved, 1 ) : number_format_i18n( 0 ) . ' B';
?>
<div class="wrap karina-io">
	<header class="karina-io-header">
		<div class="karina-io-header__brand">
			<span class="karina-io-header__logo"><?php Settings_Page::icon( 'sparkles' ); ?></span>
			<div>
				<h1><?php esc_html_e( 'Karina Image Optimizer', 'karina-image-optimizer' ); ?></h1>
				<p class="karina-io-header__tagline"><?php esc_html_e( 'Optimized images, straight from the upload.', 'karina-image-optimizer' ); ?></p>
			</div>
		</div>
		<div class="karina-io-header__meta">
			<span class="karina-io-pill <?php echo esc_attr( $karina_io_status['class'] ); ?>"><?php echo esc_html( $karina_io_status['label'] ); ?></span>
			<span class="karina-io-version">v<?php echo esc_html( KARINA_IO_VERSION ); ?></span>
			<button type="submit" form="karina-io-settings" class="button button-primary karina-io-header__save">
				<?php Settings_Page::icon( 'save' ); ?>
				<?php esc_html_e( 'Save settings', 'karina-image-optimizer' ); ?>
			</button>
		</div>
	</header>

	<hr class="wp-header-end" />

	<?php
	$karina_io_notices = array(
		'stats-reset'     => array( 'success', __( 'Statistics reset.', 'karina-image-optimizer' ) ),
		'queue-started'   => array( 'success', __( 'Optimization of existing images started. It continues in the background when you leave this page.', 'karina-image-optimizer' ) ),
		'queue-empty'     => array( 'info', __( 'There are no existing images left to optimize.', 'karina-image-optimizer' ) ),
		'queue-no-types'  => array( 'error', __( 'Choose posts, products or both to optimize their featured images.', 'karina-image-optimizer' ) ),
		'queue-blocked'   => array( 'error', $karina_io_blocked ),
		'queue-paused'    => array( 'info', __( 'Queue paused.', 'karina-image-optimizer' ) ),
		'queue-resumed'   => array( 'success', __( 'Queue resumed.', 'karina-image-optimizer' ) ),
		'queue-cancelled' => array( 'info', __( 'Queue cancelled. Images optimized so far stay optimized.', 'karina-image-optimizer' ) ),
	);
	?>
	<?php if ( isset( $karina_io_notices[ $karina_io_notice ] ) && '' !== $karina_io_notices[ $karina_io_notice ][1] ) : ?>
		<div class="notice notice-<?php echo esc_attr( $karina_io_notices[ $karina_io_notice ][0] ); ?> is-dismissible"><p><?php echo esc_html( $karina_io_notices[ $karina_io_notice ][1] ); ?></p></div>
	<?php endif; ?>

	<section class="karina-io-hero" aria-labelledby="karina-io-hero-title">
		<div class="karina-io-hero__intro">
			<p class="karina-io-hero__badge">
				<span class="karina-io-hero__badge-icon"><?php Settings_Page::icon( 'bolt' ); ?></span>
				<span><?php echo esc_html( $karina_io_webp ? __( 'Convert to WebP', 'karina-image-optimizer' ) : __( 'Keep the original format', 'karina-image-optimizer' ) ); ?></span>
			</p>
			<h2 class="karina-io-hero__headline" id="karina-io-hero-title"><?php esc_html_e( 'Statistics', 'karina-image-optimizer' ); ?></h2>
			<?php if ( (int) $karina_io_stats['skipped'] > 0 ) : ?>
				<p class="karina-io-hero__text">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: Number of images. */
							_n( '%s image was kept because the optimized version was not smaller.', '%s images were kept because the optimized version was not smaller.', (int) $karina_io_stats['skipped'], 'karina-image-optimizer' ),
							number_format_i18n( (int) $karina_io_stats['skipped'] )
						)
					);
					?>
				</p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="karina-io-reset">
				<input type="hidden" name="action" value="<?php echo esc_attr( Ajax::RESET_ACTION ); ?>" />
				<?php wp_nonce_field( Ajax::RESET_ACTION ); ?>
				<button type="submit" class="karina-io-hero__link"><?php esc_html_e( 'Reset statistics', 'karina-image-optimizer' ); ?></button>
			</form>
		</div>
		<dl class="karina-io-stats">
			<div class="karina-io-stat">
				<dt><?php esc_html_e( 'Images optimized', 'karina-image-optimizer' ); ?></dt>
				<dd><?php echo esc_html( number_format_i18n( (int) $karina_io_stats['optimized'] ) ); ?></dd>
			</div>
			<div class="karina-io-stat">
				<dt><?php esc_html_e( 'Space saved', 'karina-image-optimizer' ); ?></dt>
				<dd><?php echo esc_html( $karina_io_saved_text ); ?></dd>
			</div>
			<div class="karina-io-stat">
				<dt><?php esc_html_e( 'Average saving', 'karina-image-optimizer' ); ?></dt>
				<dd><?php echo esc_html( number_format_i18n( $karina_io_percent, 1 ) ); ?>%</dd>
			</div>
			<div class="karina-io-stat">
				<dt><?php esc_html_e( 'Failed', 'karina-image-optimizer' ); ?></dt>
				<dd><?php echo esc_html( number_format_i18n( (int) $karina_io_stats['failed'] ) ); ?></dd>
			</div>
		</dl>
	</section>

	<?php if ( ! empty( $karina_io_stats['last_error'] ) && is_array( $karina_io_stats['last_error'] ) ) : ?>
		<div class="karina-io-alert" role="status">
			<span class="karina-io-alert__icon"><?php Settings_Page::icon( 'alert' ); ?></span>
			<div>
				<strong><?php esc_html_e( 'Last error', 'karina-image-optimizer' ); ?></strong>
				<span class="karina-io-muted">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: Human-readable time difference, e.g. "5 mins". */
							__( '%s ago', 'karina-image-optimizer' ),
							human_time_diff( (int) $karina_io_stats['last_error']['time'] )
						)
					);
					?>
				</span>
				<p><?php echo esc_html( $karina_io_stats['last_error']['message'] ); ?></p>
				<?php if ( $karina_io_buy_tokens ) : ?>
					<p><?php echo wp_kses( Settings_Page::external_link( Settings::PRICING_URL, __( 'Buy tokens at karinaco.net', 'karina-image-optimizer' ) ), Settings_Page::link_html() ); ?></p>
				<?php endif; ?>
			</div>
		</div>
	<?php endif; ?>

	<nav class="karina-io-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Karina Image Optimizer', 'karina-image-optimizer' ); ?>">
		<?php foreach ( $karina_io_tabs as $karina_io_key => $karina_io_label ) : ?>
			<a
				href="<?php echo esc_url( add_query_arg( 'karina-io-tab', $karina_io_key, Settings_Page::url() ) ); ?>"
				class="karina-io-tab"
				id="karina-io-tab-<?php echo esc_attr( $karina_io_key ); ?>"
				role="tab"
				aria-controls="karina-io-panel-<?php echo esc_attr( $karina_io_key ); ?>"
				aria-selected="<?php echo $karina_io_key === $karina_io_tab ? 'true' : 'false'; ?>"
				tabindex="<?php echo $karina_io_key === $karina_io_tab ? '0' : '-1'; ?>"
				data-karina-io-tab="<?php echo esc_attr( $karina_io_key ); ?>"
			><?php echo esc_html( $karina_io_label ); ?></a>
		<?php endforeach; ?>
	</nav>

	<form method="post" action="options.php" id="karina-io-settings" novalidate="novalidate">
		<?php settings_fields( Settings::GROUP ); ?>

		<div class="karina-io-panel" id="karina-io-panel-optimization" role="tabpanel" aria-labelledby="karina-io-tab-optimization" <?php echo 'optimization' === $karina_io_tab ? '' : 'hidden'; ?>>
			<section class="karina-io-card">
				<div class="karina-io-card__header">
					<span class="karina-io-card__icon"><?php Settings_Page::icon( 'sparkles' ); ?></span>
					<div>
						<h2><?php esc_html_e( 'Optimization', 'karina-image-optimizer' ); ?></h2>
						<p><?php esc_html_e( 'Which uploads are converted. If the API fails, the original upload is always kept.', 'karina-image-optimizer' ); ?></p>
					</div>
				</div>
				<table class="form-table" role="presentation">
					<?php do_settings_fields( Settings_Page::SLUG, Settings_Page::SECTION_OPTIMIZATION ); ?>
				</table>
				<div class="karina-io-card__footer">
					<?php submit_button( __( 'Save settings', 'karina-image-optimizer' ), 'primary', 'submit', false ); ?>
				</div>
			</section>

			<section class="karina-io-card">
				<div class="karina-io-card__header">
					<span class="karina-io-card__icon"><?php Settings_Page::icon( 'help' ); ?></span>
					<div>
						<h2><?php esc_html_e( 'How it works', 'karina-image-optimizer' ); ?></h2>
					</div>
				</div>
				<ol class="karina-io-steps">
					<li><?php esc_html_e( 'You upload an image to the Media Library.', 'karina-image-optimizer' ); ?></li>
					<?php if ( $karina_io_webp ) : ?>
						<li><?php esc_html_e( 'Karina Image Optimizer sends it to the API, which returns an optimized WebP.', 'karina-image-optimizer' ); ?></li>
						<li><?php esc_html_e( 'The original is replaced and deleted; WordPress builds every thumbnail from the WebP.', 'karina-image-optimizer' ); ?></li>
					<?php else : ?>
						<li><?php esc_html_e( 'Karina Image Optimizer sends it to the API, which returns a smaller file in the same format.', 'karina-image-optimizer' ); ?></li>
						<li><?php esc_html_e( 'The file is replaced in place, keeping its name and URL; WordPress builds every thumbnail from it.', 'karina-image-optimizer' ); ?></li>
					<?php endif; ?>
				</ol>
			</section>
		</div>

		<div class="karina-io-panel" id="karina-io-panel-connection" role="tabpanel" aria-labelledby="karina-io-tab-connection" <?php echo 'connection' === $karina_io_tab ? '' : 'hidden'; ?>>
			<section class="karina-io-card">
				<div class="karina-io-card__header">
					<span class="karina-io-card__icon"><?php Settings_Page::icon( 'key' ); ?></span>
					<div>
						<h2><?php esc_html_e( 'API connection', 'karina-image-optimizer' ); ?></h2>
						<p><?php esc_html_e( 'Where images are sent and how this site authenticates.', 'karina-image-optimizer' ); ?></p>
					</div>
				</div>
				<table class="form-table" role="presentation">
					<?php do_settings_fields( Settings_Page::SLUG, Settings_Page::SECTION_CONNECTION ); ?>
				</table>
				<div class="karina-io-card__footer karina-io-test">
					<button type="button" class="button" id="karina-io-test"><?php esc_html_e( 'Test connection', 'karina-image-optimizer' ); ?></button>
					<span class="spinner" id="karina-io-test-spinner"></span>
					<span class="karina-io-test__result" id="karina-io-test-result" role="status" aria-live="polite"></span>
					<?php submit_button( __( 'Save settings', 'karina-image-optimizer' ), 'primary', 'submit', false, array( 'id' => 'karina-io-submit-connection' ) ); ?>
				</div>
			</section>
		</div>
	</form>

	<div class="karina-io-panel" id="karina-io-panel-bulk" role="tabpanel" aria-labelledby="karina-io-tab-bulk" <?php echo 'bulk' === $karina_io_tab ? '' : 'hidden'; ?>>
		<section class="karina-io-card karina-io-bulk" id="karina-io-bulk" data-status="<?php echo esc_attr( $karina_io_queue['status'] ); ?>">
			<div class="karina-io-card__header">
				<span class="karina-io-card__icon"><?php Settings_Page::icon( 'image' ); ?></span>
				<div>
					<h2><?php esc_html_e( 'Existing images', 'karina-image-optimizer' ); ?></h2>
					<p><?php esc_html_e( 'Optimize images that were uploaded before Karina Image Optimizer was active. They are processed in the background, one at a time.', 'karina-image-optimizer' ); ?></p>
				</div>
			</div>

			<div class="karina-io-bulk__body">
				<?php if ( $karina_io_active ) : ?>
					<p class="karina-io-bulk__summary" aria-live="polite">
						<?php
						printf(
							/* translators: 1: Images processed, 2: Images in the run. */
							esc_html__( '%1$s of %2$s images processed', 'karina-image-optimizer' ),
							'<strong data-field="processed">' . esc_html( number_format_i18n( $karina_io_queue['processed'] ) ) . '</strong>',
							'<span data-field="total">' . esc_html( number_format_i18n( $karina_io_queue['total'] ) ) . '</span>'
						);
						?>
					</p>

					<div class="karina-io-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) $karina_io_queue['percent'] ); ?>" aria-label="<?php esc_attr_e( 'Optimization progress', 'karina-image-optimizer' ); ?>">
						<span class="karina-io-progress__bar" style="width: <?php echo esc_attr( (string) $karina_io_queue['percent'] ); ?>%"></span>
					</div>

					<ul class="karina-io-bulk__counts">
						<li><span data-field="optimized"><?php echo esc_html( number_format_i18n( $karina_io_queue['optimized'] ) ); ?></span> <?php esc_html_e( 'optimized', 'karina-image-optimizer' ); ?></li>
						<li><span data-field="saved"><?php echo esc_html( $karina_io_queue['saved'] > 0 ? size_format( (int) $karina_io_queue['saved'], 1 ) : number_format_i18n( 0 ) . ' B' ); ?></span> <?php esc_html_e( 'saved', 'karina-image-optimizer' ); ?></li>
						<li><span data-field="skipped"><?php echo esc_html( number_format_i18n( $karina_io_queue['skipped'] ) ); ?></span> <?php esc_html_e( 'skipped', 'karina-image-optimizer' ); ?></li>
						<li><span data-field="failed"><?php echo esc_html( number_format_i18n( $karina_io_queue['failed'] ) ); ?></span> <?php esc_html_e( 'failed', 'karina-image-optimizer' ); ?></li>
						<li><span data-field="remaining"><?php echo esc_html( number_format_i18n( $karina_io_queue['remaining'] ) ); ?></span> <?php esc_html_e( 'remaining', 'karina-image-optimizer' ); ?></li>
					</ul>

					<?php if ( Queue::STATUS_PAUSED === $karina_io_queue['status'] ) : ?>
						<p class="karina-io-bulk__status is-paused">
							<strong><?php esc_html_e( 'Paused.', 'karina-image-optimizer' ); ?></strong>
							<?php echo esc_html( $karina_io_queue['message'] ); ?>
							<?php if ( $karina_io_buy_tokens ) : ?>
								<?php echo wp_kses( Settings_Page::external_link( Settings::PRICING_URL, __( 'Buy tokens at karinaco.net', 'karina-image-optimizer' ) ), Settings_Page::link_html() ); ?>
							<?php endif; ?>
						</p>
					<?php else : ?>
						<p class="karina-io-bulk__status is-running">
							<span class="spinner is-active"></span>
							<?php esc_html_e( 'Running. You can leave this page; the queue continues in the background.', 'karina-image-optimizer' ); ?>
						</p>
						<p class="karina-io-bulk__retry" data-field="message"><?php echo esc_html( $karina_io_queue['message'] ); ?></p>
					<?php endif; ?>

					<div class="karina-io-bulk__actions">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( Ajax::QUEUE_ACTION ); ?>" />
							<?php wp_nonce_field( Ajax::QUEUE_ACTION ); ?>
							<?php if ( Queue::STATUS_PAUSED === $karina_io_queue['status'] ) : ?>
								<button type="submit" name="command" value="resume" class="button button-primary"><?php esc_html_e( 'Resume', 'karina-image-optimizer' ); ?></button>
							<?php else : ?>
								<button type="submit" name="command" value="pause" class="button"><?php esc_html_e( 'Pause', 'karina-image-optimizer' ); ?></button>
							<?php endif; ?>
							<button type="submit" name="command" value="cancel" class="button-link button-link-delete"><?php esc_html_e( 'Cancel', 'karina-image-optimizer' ); ?></button>
						</form>
					</div>
				<?php else : ?>
					<?php if ( Queue::STATUS_DONE === $karina_io_queue['status'] && $karina_io_queue['processed'] > 0 ) : ?>
						<div class="karina-io-bulk__done">
							<?php Settings_Page::icon( 'check' ); ?>
							<span>
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: Images optimized, 2: Space saved, 3: Images skipped, 4: Images failed. */
										__( 'Last run finished: %1$s optimized (%2$s saved), %3$s skipped, %4$s failed.', 'karina-image-optimizer' ),
										number_format_i18n( $karina_io_queue['optimized'] ),
										$karina_io_queue['saved'] > 0 ? size_format( (int) $karina_io_queue['saved'], 1 ) : number_format_i18n( 0 ) . ' B',
										number_format_i18n( $karina_io_queue['skipped'] ),
										number_format_i18n( $karina_io_queue['failed'] )
									)
								);
								?>
							</span>
						</div>
					<?php endif; ?>

					<p class="karina-io-bulk__eligible">
						<?php if ( $karina_io_eligible > 0 ) : ?>
							<?php
							printf(
								/* translators: %s: Number of images. */
								esc_html( _n( '%s image in your Media Library has not been optimized yet.', '%s images in your Media Library have not been optimized yet.', $karina_io_eligible, 'karina-image-optimizer' ) ),
								'<strong>' . esc_html( number_format_i18n( $karina_io_eligible ) ) . '</strong>'
							);
							?>
						<?php else : ?>
							<?php esc_html_e( 'Every image in an enabled format is already optimized.', 'karina-image-optimizer' ); ?>
						<?php endif; ?>
					</p>

					<?php if ( '' !== $karina_io_blocked ) : ?>
						<p class="karina-io-bulk__status is-paused"><?php echo esc_html( $karina_io_blocked ); ?></p>
					<?php endif; ?>

					<?php
					// "Featured images only" is the default whenever it is offered: the
					// safest choice, especially when converting to WebP.
					$karina_io_featured_key = '';

					foreach ( array_keys( $karina_io_targets ) as $karina_io_key ) {
						if ( 0 === strpos( $karina_io_key, Queue::TARGET_FEATURED . ':' ) && strlen( $karina_io_key ) > strlen( $karina_io_featured_key ) ) {
							$karina_io_featured_key = $karina_io_key;
						}
					}

					$karina_io_default_key = '' !== $karina_io_featured_key ? $karina_io_featured_key : Queue::TARGET_ALL;
					?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="karina-io-bulk__start" data-karina-io-targets="<?php echo esc_attr( (string) wp_json_encode( $karina_io_targets ) ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( Ajax::QUEUE_ACTION ); ?>" />
						<input type="hidden" name="command" value="start" />
						<?php wp_nonce_field( Ajax::QUEUE_ACTION ); ?>

						<fieldset class="karina-io-target">
							<legend class="karina-io-target__legend"><?php esc_html_e( 'Which images to optimize', 'karina-image-optimizer' ); ?></legend>

							<?php if ( '' !== $karina_io_featured_key ) : ?>
								<div class="karina-io-target__choice">
									<label class="karina-io-target__option">
										<input type="radio" name="target" value="<?php echo esc_attr( Queue::TARGET_FEATURED ); ?>" checked />
										<span>
											<strong><?php esc_html_e( 'Only featured images', 'karina-image-optimizer' ); ?></strong>
											<span class="karina-io-muted"><?php esc_html_e( 'Recommended. Themes and WooCommerce find featured images by their ID, so they show the optimized file automatically, even after a WebP conversion.', 'karina-image-optimizer' ); ?></span>
										</span>
									</label>
									<div class="karina-io-target__types karina-io-formats">
										<?php foreach ( $karina_io_types as $karina_io_type => $karina_io_type_label ) : ?>
											<?php
											$karina_io_type_key   = Queue::TARGET_FEATURED . ':' . $karina_io_type;
											$karina_io_type_count = isset( $karina_io_targets[ $karina_io_type_key ] ) ? (int) $karina_io_targets[ $karina_io_type_key ]['count'] : 0;

											if ( ! isset( $karina_io_targets[ $karina_io_type_key ] ) ) {
												continue;
											}
											?>
											<label class="karina-io-chip">
												<input type="checkbox" name="post_types[]" value="<?php echo esc_attr( $karina_io_type ); ?>" checked />
												<span>
													<?php
													echo esc_html(
														sprintf(
															/* translators: 1: Post type label, e.g. "Products". 2: Number of images. */
															__( '%1$s (%2$s)', 'karina-image-optimizer' ),
															$karina_io_type_label,
															number_format_i18n( $karina_io_type_count )
														)
													);
													?>
												</span>
											</label>
										<?php endforeach; ?>
									</div>
								</div>
							<?php endif; ?>

							<div class="karina-io-target__choice">
								<label class="karina-io-target__option">
									<input type="radio" name="target" value="<?php echo esc_attr( Queue::TARGET_ALL ); ?>" <?php checked( Queue::TARGET_ALL, $karina_io_default_key ); ?> />
									<span>
										<strong><?php esc_html_e( 'All images in the Media Library', 'karina-image-optimizer' ); ?></strong>
										<span class="karina-io-muted">
											<?php
											echo esc_html(
												sprintf(
													/* translators: %s: Number of images. */
													_n( '%s image', '%s images', max( 1, $karina_io_eligible ), 'karina-image-optimizer' ),
													number_format_i18n( $karina_io_eligible )
												)
											);
											?>
										</span>
									</span>
								</label>
							</div>
						</fieldset>

						<ul class="karina-io-bulk__notes">
							<?php if ( $karina_io_webp ) : ?>
								<li class="is-warning"><?php esc_html_e( 'Images are converted to WebP: their files are renamed (photo.jpg → photo.webp) and the old files, including the full-size original, are deleted. Back up your uploads folder first.', 'karina-image-optimizer' ); ?></li>
								<li><?php esc_html_e( 'Links in post content are updated (see the setting above) and old file URLs redirect to the new files. Links stored by page builders or other plugins rely on that redirect.', 'karina-image-optimizer' ); ?></li>
							<?php else : ?>
								<li><?php esc_html_e( 'Images keep their format, file name and URL. The full-size file is replaced by its optimized version and every thumbnail is regenerated from it.', 'karina-image-optimizer' ); ?></li>
							<?php endif; ?>
							<li><?php esc_html_e( 'Each image is one API request and is billed by your API plan, like an upload.', 'karina-image-optimizer' ); ?></li>
							<li><?php esc_html_e( 'Images that fail can be retried by starting again; to retry a single image, use “Optimize” in Media › Library (list view).', 'karina-image-optimizer' ); ?></li>
						</ul>

						<div class="karina-io-bulk__actions">
							<button type="submit" class="button button-primary" data-karina-io-start <?php echo '' !== $karina_io_blocked ? 'data-blocked' : ''; ?> <?php disabled( 0 === (int) $karina_io_targets[ $karina_io_default_key ]['count'] || '' !== $karina_io_blocked ); ?>
								<?php if ( $karina_io_webp ) : ?>
									data-confirm="<?php esc_attr_e( 'Convert the selected images to WebP? Their original files will be deleted. Make sure you have a backup of your uploads folder.', 'karina-image-optimizer' ); ?>"
								<?php endif; ?>
							>
								<?php echo esc_html( $karina_io_targets[ $karina_io_default_key ]['label'] ); ?>
							</button>
						</div>
					</form>
				<?php endif; ?>

				<?php if ( ! empty( $karina_io_failures ) ) : ?>
					<div class="karina-io-bulk__failures">
						<strong><?php esc_html_e( 'Recent failures', 'karina-image-optimizer' ); ?></strong>
						<ul>
							<?php foreach ( $karina_io_failures as $karina_io_failure ) : ?>
								<li>
									<a href="<?php echo esc_url( (string) get_edit_post_link( $karina_io_failure['id'] ) ); ?>"><?php echo esc_html( get_the_title( $karina_io_failure['id'] ) ); ?></a>
									<span class="karina-io-muted"><?php echo esc_html( $karina_io_failure['message'] ); ?></span>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>

				<?php if ( $karina_io_no_cron ) : ?>
					<p class="karina-io-muted"><?php esc_html_e( 'WP-Cron is disabled on this site (DISABLE_WP_CRON). The queue only advances while this page is open, unless a server cron job calls wp-cron.php.', 'karina-image-optimizer' ); ?></p>
				<?php endif; ?>
			</div>
		</section>
	</div>

	<div class="karina-io-panel" id="karina-io-panel-server" role="tabpanel" aria-labelledby="karina-io-tab-server" <?php echo 'server' === $karina_io_tab ? '' : 'hidden'; ?>>
		<section class="karina-io-card">
			<div class="karina-io-card__header">
				<span class="karina-io-card__icon"><?php Settings_Page::icon( 'cloud' ); ?></span>
				<div>
					<h2><?php esc_html_e( 'Server check', 'karina-image-optimizer' ); ?></h2>
				</div>
			</div>
			<ul class="karina-io-checks">
				<?php foreach ( $karina_io_checks as $karina_io_check ) : ?>
					<li class="karina-io-check is-<?php echo esc_attr( $karina_io_check['state'] ); ?>">
						<span class="karina-io-check__icon"><?php Settings_Page::icon( 'ok' === $karina_io_check['state'] ? 'check' : ( 'info' === $karina_io_check['state'] ? 'info' : 'alert' ) ); ?></span>
						<div>
							<strong><?php echo esc_html( $karina_io_check['label'] ); ?></strong>
							<p><?php echo esc_html( $karina_io_check['detail'] ); ?></p>
						</div>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
	</div>
</div>
