<?php
/**
 * Settings → Facebook import: status, "Run import now", "Connect with
 * Facebook" and the settings form. Plain admin-post handlers with nonces.
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin_Page {

	const SLUG = 'soli-facebook-import';

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_soli_fb_import_save', array( $this, 'handle_save' ) );
		add_action( 'admin_post_soli_fb_import_run', array( $this, 'handle_run' ) );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'options-general.php' ) );
	}

	public function add_menu(): void {
		add_options_page(
			__( 'Facebook import', 'soli-facebook-import' ),
			__( 'Facebook import', 'soli-facebook-import' ),
			Access::CAP,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function handle_save(): void {
		self::authorize( 'soli_fb_import_save' );

		$previous       = Settings::all();
		$previous_token = (string) $previous['access_token'];
		$input          = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Settings::sanitize() validates each field.
		[ $settings, $errors ] = Settings::sanitize( is_array( $input ) ? $input : array() );
		Settings::save( $settings );
		Cron::schedule();

		if ( $settings['access_token'] !== $previous_token ) {
			Status::forget_connection();
		}
		// A changed date means "look again from there", also when it moved back past posts that were already passed.
		if ( $settings['since_date'] !== $previous['since_date'] ) {
			Status::reset_cursor( (string) $settings['page_id'] );
		}
		Facebook_Login::refresh_data_access();

		self::finish( $errors ? 'invalid' : 'saved', array( 'errors' => $errors ) );
	}

	public function handle_run(): void {
		self::authorize( 'soli_fb_import_run' );
		self::finish( 'ran', array( 'result' => Importer::run() ) );
	}

	/**
	 * Replaces a secret's field when wp-config.php sets it.
	 */
	private static function render_constant( string $key, string $id ): void {
		printf(
			'<p class="description" id="%1$s">%2$s</p>',
			esc_attr( $id ),
			wp_kses(
				sprintf(
					/* translators: %s: name of the PHP constant */
					__( 'Set in wp-config.php with %s. Change it there.', 'soli-facebook-import' ),
					'<code>' . esc_html( Settings::constant_name( $key ) ) . '</code>'
				),
				array( 'code' => array() )
			)
		);
	}

	public function render(): void {
		if ( ! Access::can() ) {
			wp_die( esc_html__( 'You are not allowed to manage the Facebook import.', 'soli-facebook-import' ), 403 );
		}

		$settings = Settings::all();
		$notice   = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$flash    = get_transient( self::flash_key() );
		delete_transient( self::flash_key() );
		?>
		<div class="wrap soli-facebook-import">
			<h1><?php esc_html_e( 'Facebook import', 'soli-facebook-import' ); ?></h1>
			<p><?php esc_html_e( 'Imports new posts from the Facebook Page, as drafts or published right away. Images are copied into the media library; posts with several images get an image carousel.', 'soli-facebook-import' ); ?></p>

			<?php $this->render_notice( $notice, is_array( $flash ) ? $flash : array() ); ?>
			<?php $this->render_status(); ?>
			<?php $this->render_connect(); ?>

			<h2><?php esc_html_e( 'Settings', 'soli-facebook-import' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="soli-fb-import-settings">
				<input type="hidden" name="action" value="soli_fb_import_save" />
				<?php wp_nonce_field( 'soli_fb_import_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="soli-fb-page-id"><?php esc_html_e( 'Page ID', 'soli-facebook-import' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="soli-fb-page-id" name="page_id" inputmode="numeric" value="<?php echo esc_attr( $settings['page_id'] ); ?>" />
							<p class="description"><?php esc_html_e( 'The numeric ID of the Facebook Page.', 'soli-facebook-import' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="soli-fb-token"><?php esc_html_e( 'Access token', 'soli-facebook-import' ); ?></label></th>
						<td>
							<?php if ( Settings::from_constant( 'access_token' ) ) : ?>
								<?php self::render_constant( 'access_token', 'soli-fb-token-state' ); ?>
							<?php else : ?>
								<input type="password" class="regular-text" id="soli-fb-token" name="access_token" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( Settings::masked() ); ?>" />
								<p class="description" id="soli-fb-token-state">
									<?php
									echo '' !== $settings['access_token']
										? esc_html( sprintf( /* translators: %s: last characters of the token */ __( 'A token ending in %s is saved. Leave the field empty to keep it.', 'soli-facebook-import' ), substr( $settings['access_token'], -4 ) ) )
										: esc_html__( 'No token saved. Use "Connect with Facebook" above, or paste a System User token or a Page token (see the README).', 'soli-facebook-import' );
									?>
								</p>
								<?php if ( '' !== $settings['access_token'] ) : ?>
									<label><input type="checkbox" name="clear_token" value="1" /> <?php esc_html_e( 'Remove the saved token', 'soli-facebook-import' ); ?></label>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="soli-fb-app-id"><?php esc_html_e( 'App ID', 'soli-facebook-import' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="soli-fb-app-id" name="app_id" inputmode="numeric" value="<?php echo esc_attr( $settings['app_id'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Needed for "Connect with Facebook" and for the data access date. In the Meta app dashboard under App settings → Basic.', 'soli-facebook-import' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="soli-fb-app-secret"><?php esc_html_e( 'App secret', 'soli-facebook-import' ); ?></label></th>
						<td>
							<?php if ( Settings::from_constant( 'app_secret' ) ) : ?>
								<?php self::render_constant( 'app_secret', 'soli-fb-app-secret-state' ); ?>
							<?php else : ?>
								<input type="password" class="regular-text" id="soli-fb-app-secret" name="app_secret" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( Settings::masked( 'app_secret' ) ); ?>" />
								<p class="description" id="soli-fb-app-secret-state">
									<?php
									echo '' !== $settings['app_secret']
										? esc_html( sprintf( /* translators: %s: last characters of the app secret */ __( 'An app secret ending in %s is saved. Leave the field empty to keep it.', 'soli-facebook-import' ), substr( $settings['app_secret'], -4 ) ) )
										: esc_html__( 'No app secret saved.', 'soli-facebook-import' );
									?>
								</p>
								<?php if ( '' !== $settings['app_secret'] ) : ?>
									<label><input type="checkbox" name="clear_app_secret" value="1" /> <?php esc_html_e( 'Remove the saved app secret', 'soli-facebook-import' ); ?></label>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="soli-fb-config-id"><?php esc_html_e( 'Login configuration ID', 'soli-facebook-import' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="soli-fb-config-id" name="config_id" inputmode="numeric" value="<?php echo esc_attr( $settings['config_id'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Optional. Only when the app uses a Facebook Login for Business configuration; leave empty to ask for the permissions directly.', 'soli-facebook-import' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="soli-fb-api-version"><?php esc_html_e( 'Graph API version', 'soli-facebook-import' ); ?></label></th>
						<td>
							<input type="text" class="small-text" id="soli-fb-api-version" name="api_version" value="<?php echo esc_attr( $settings['api_version'] ); ?>" placeholder="<?php echo esc_attr( SOLI_FACEBOOK_IMPORT__GRAPH_API_VERSION ); ?>" />
							<p class="description">
								<?php
								echo esc_html( sprintf( /* translators: %s: default Graph API version */ __( 'Leave empty to use the plugin default (%s), which moves along with plugin updates.', 'soli-facebook-import' ), SOLI_FACEBOOK_IMPORT__GRAPH_API_VERSION ) );
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="soli-fb-interval"><?php esc_html_e( 'Check for new posts', 'soli-facebook-import' ); ?></label></th>
						<td>
							<select id="soli-fb-interval" name="interval">
								<?php
								$schedules = wp_get_schedules();
								foreach ( Settings::INTERVALS as $interval ) :
									?>
									<option value="<?php echo esc_attr( $interval ); ?>" <?php selected( $settings['interval'], $interval ); ?>><?php echo esc_html( $schedules[ $interval ]['display'] ?? $interval ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="soli-fb-post-status"><?php esc_html_e( 'Imported posts are', 'soli-facebook-import' ); ?></label></th>
						<td>
							<select id="soli-fb-post-status" name="post_status">
								<option value="draft" <?php selected( $settings['post_status'], 'draft' ); ?>><?php esc_html_e( 'Drafts, for an editor to publish', 'soli-facebook-import' ); ?></option>
								<option value="publish" <?php selected( $settings['post_status'], 'publish' ); ?>><?php esc_html_e( 'Published right away', 'soli-facebook-import' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Applies to posts imported from now on. Jetpack Social does not share imported posts, so they do not appear on the Facebook Page a second time.', 'soli-facebook-import' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="soli-fb-gemini-key"><?php esc_html_e( 'Gemini API key', 'soli-facebook-import' ); ?></label></th>
						<td>
							<?php if ( Settings::from_constant( 'gemini_api_key' ) ) : ?>
								<?php self::render_constant( 'gemini_api_key', 'soli-fb-gemini-key-state' ); ?>
							<?php else : ?>
								<input type="password" class="regular-text" id="soli-fb-gemini-key" name="gemini_api_key" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( Settings::masked( 'gemini_api_key' ) ); ?>" />
								<p class="description" id="soli-fb-gemini-key-state">
									<?php
									echo '' !== $settings['gemini_api_key']
										? esc_html( sprintf( /* translators: %s: last characters of the API key */ __( 'A key ending in %s is saved. Leave the field empty to keep it.', 'soli-facebook-import' ), substr( $settings['gemini_api_key'], -4 ) ) )
										: esc_html__( 'Optional. Without a key, the title is taken from the first line of the Facebook post.', 'soli-facebook-import' );
									?>
								</p>
								<p class="description"><?php esc_html_e( 'With a key from Google AI Studio (aistudio.google.com), Gemini Flash writes the titles, or Gemini Flash-Lite when Flash is over its limit. When both fail, the first line is used and the import carries on. The text of each imported post is sent to Google.', 'soli-facebook-import' ); ?></p>
								<?php if ( '' !== $settings['gemini_api_key'] ) : ?>
									<label><input type="checkbox" name="clear_gemini_api_key" value="1" /> <?php esc_html_e( 'Remove the saved key', 'soli-facebook-import' ); ?></label>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="soli-fb-author"><?php esc_html_e( 'Post author', 'soli-facebook-import' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_users(
								array(
									'name'              => 'author_id',
									'id'                => 'soli-fb-author',
									'capability'        => array( 'edit_posts' ),
									'selected'          => $settings['author_id'],
									'show_option_none'  => __( '— First administrator —', 'soli-facebook-import' ),
									'option_none_value' => 0,
								)
							);
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="soli-fb-category"><?php esc_html_e( 'Category', 'soli-facebook-import' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_categories(
								array(
									'name'              => 'category_id',
									'id'                => 'soli-fb-category',
									'hide_empty'        => false,
									'hierarchical'      => true,
									'selected'          => $settings['category_id'],
									'show_option_none'  => __( '— Default category —', 'soli-facebook-import' ),
									'option_none_value' => 0,
								)
							);
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="soli-fb-since"><?php esc_html_e( 'Import posts newer than', 'soli-facebook-import' ); ?></label></th>
						<td>
							<input type="date" id="soli-fb-since" name="since_date" value="<?php echo esc_attr( $settings['since_date'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Optional. Keeps the first run from importing the whole history of the Page.', 'soli-facebook-import' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'soli-facebook-import' ) ); ?>
			</form>
		</div>
		<?php
	}

	private function render_connect(): void {
		$status = Status::all();
		$ready  = Facebook_Login::is_ready();
		?>
		<h2><?php esc_html_e( 'Connect with Facebook', 'soli-facebook-import' ); ?></h2>
		<div id="soli-fb-connect-section">
			<p><?php esc_html_e( 'Log in with a Facebook account that manages the Page. The plugin then stores a Page token itself. Facebook ends the access after 90 days; connecting again renews it, and you get a reminder two weeks before.', 'soli-facebook-import' ); ?></p>
			<p>
				<label for="soli-fb-redirect-uri"><?php esc_html_e( 'Add this exact URL to Valid OAuth Redirect URIs in the Meta app:', 'soli-facebook-import' ); ?></label><br />
				<input type="text" class="large-text code" id="soli-fb-redirect-uri" readonly value="<?php echo esc_attr( Facebook_Login::redirect_uri() ); ?>" onfocus="this.select()" />
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="soli-fb-connect">
				<input type="hidden" name="action" value="<?php echo esc_attr( Facebook_Login::ACTION_START ); ?>" />
				<?php wp_nonce_field( Facebook_Login::ACTION_START ); ?>
				<?php
				submit_button(
					$status['connected_at'] ? __( 'Connect with Facebook again', 'soli-facebook-import' ) : __( 'Connect with Facebook', 'soli-facebook-import' ),
					'primary',
					'connect',
					false,
					$ready ? array() : array( 'disabled' => 'disabled' )
				);
				?>
			</form>
			<?php if ( ! $ready ) : ?>
				<p class="description"><?php esc_html_e( 'Save the Page ID, App ID and App secret below first.', 'soli-facebook-import' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_status(): void {
		$status = Status::all();
		$next   = wp_next_scheduled( Cron::HOOK );
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$never  = __( 'never', 'soli-facebook-import' );
		$cursor = Status::cursor( (string) Settings::get( 'page_id' ) );
		?>
		<h2><?php esc_html_e( 'Status', 'soli-facebook-import' ); ?></h2>
		<?php if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( Post_Builder::CAROUSEL_BLOCK ) ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'The Soli Image Carousel plugin is not active. Posts with several images still get the carousel block, but it shows nothing until that plugin is activated.', 'soli-facebook-import' ); ?></p></div>
		<?php endif; ?>
		<table class="widefat striped" id="soli-fb-import-status" style="max-width:60em">
			<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Last successful run', 'soli-facebook-import' ); ?></th>
					<td data-field="last_success"><?php echo esc_html( $status['last_success'] ? wp_date( $format, $status['last_success'] ) : $never ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Last run', 'soli-facebook-import' ); ?></th>
					<td data-field="last_run"><?php echo esc_html( $status['last_run'] ? wp_date( $format, $status['last_run'] ) : $never ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Last error', 'soli-facebook-import' ); ?></th>
					<td data-field="last_error">
						<?php if ( Status::has_error() ) : ?>
							<strong><?php echo esc_html( wp_date( $format, $status['last_error_time'] ) ); ?></strong>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: number of failed runs in a row */
									_n( '(%d failed run in a row)', '(%d failed runs in a row)', (int) $status['consecutive_failures'], 'soli-facebook-import' ),
									(int) $status['consecutive_failures']
								)
							);
							?>
							<br /><?php echo nl2br( esc_html( $status['last_error'] ) ); ?>
						<?php else : ?>
							<?php esc_html_e( 'none', 'soli-facebook-import' ); ?>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Newest imported Facebook post', 'soli-facebook-import' ); ?></th>
					<td data-field="cursor"><?php echo esc_html( $cursor ? wp_date( $format, $cursor ) : __( 'none yet', 'soli-facebook-import' ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Facebook data access until', 'soli-facebook-import' ); ?></th>
					<td data-field="data_access">
						<?php
						if ( $status['data_access_expires'] ) {
							echo esc_html( wp_date( get_option( 'date_format' ), $status['data_access_expires'] ) );
							if ( Facebook_Login::expires_soon() ) {
								echo ' <strong>' . esc_html__( 'Connect with Facebook again before then.', 'soli-facebook-import' ) . '</strong>';
							}
						} else {
							esc_html_e( 'unknown (needs the App ID and App secret)', 'soli-facebook-import' );
						}
						if ( $status['connected_at'] ) {
							$by = get_userdata( (int) $status['connected_by'] );
							echo '<br />' . esc_html(
								sprintf(
									/* translators: 1: date, 2: user name */
									__( 'Connected on %1$s by %2$s.', 'soli-facebook-import' ),
									wp_date( $format, $status['connected_at'] ),
									$by ? $by->display_name : '?'
								)
							);
						}
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Titles by Gemini', 'soli-facebook-import' ); ?></th>
					<td data-field="titles">
						<?php
						if ( '' === (string) Settings::get( 'gemini_api_key' ) ) {
							esc_html_e( 'off (no API key; titles come from the first line)', 'soli-facebook-import' );
						} elseif ( $status['title_ok_time'] ) {
							echo esc_html(
								sprintf(
									/* translators: 1: date, 2: Gemini model name */
									__( 'Last title written on %1$s by %2$s.', 'soli-facebook-import' ),
									wp_date( $format, $status['title_ok_time'] ),
									$status['title_ok_model']
								)
							);
						} else {
							esc_html_e( 'no title written yet', 'soli-facebook-import' );
						}
						if ( '' !== (string) Settings::get( 'gemini_api_key' ) && $status['title_error_time'] > $status['title_ok_time'] ) {
							echo '<br /><strong>' . esc_html(
								sprintf(
									/* translators: 1: date, 2: model and error message */
									__( 'Failed on %1$s: %2$s', 'soli-facebook-import' ),
									wp_date( $format, $status['title_error_time'] ),
									$status['title_error']
								)
							) . '</strong>';
						}
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Next scheduled run', 'soli-facebook-import' ); ?></th>
					<td data-field="next_run"><?php echo esc_html( $next ? wp_date( $format, $next ) : __( 'not scheduled (the import is not configured)', 'soli-facebook-import' ) ); ?></td>
				</tr>
			</tbody>
		</table>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="soli-fb-import-run">
			<input type="hidden" name="action" value="soli_fb_import_run" />
			<?php wp_nonce_field( 'soli_fb_import_run' ); ?>
			<?php submit_button( __( 'Run import now', 'soli-facebook-import' ), 'secondary', 'run', true, Settings::is_configured() ? array() : array( 'disabled' => 'disabled' ) ); ?>
		</form>
		<?php
	}

	private function render_notice( string $notice, array $flash ): void {
		if ( 'saved' === $notice ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html__( 'Settings saved.', 'soli-facebook-import' ) );
		} elseif ( 'invalid' === $notice ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Some settings were not saved:', 'soli-facebook-import' ) . '</p><ul>';
			foreach ( (array) ( $flash['errors'] ?? array() ) as $error ) {
				echo '<li>' . esc_html( $error ) . '</li>';
			}
			echo '</ul></div>';
		} elseif ( 'ran' === $notice && isset( $flash['result'] ) ) {
			$this->render_run_result( $flash['result'] );
		} elseif ( 'connected' === $notice ) {
			printf( '<div class="notice notice-success" id="soli-fb-connect-result"><p>%s</p></div>', esc_html__( 'Connected with Facebook. The Page token is saved.', 'soli-facebook-import' ) );
		} elseif ( 'connect_failed' === $notice ) {
			printf(
				'<div class="notice notice-error" id="soli-fb-connect-result"><p>%s</p><p>%s</p></div>',
				esc_html__( 'Connecting with Facebook failed. The saved token was not changed.', 'soli-facebook-import' ),
				esc_html( (string) ( $flash['error'] ?? '' ) )
			);
		}
	}

	private function render_run_result( array $result ): void {
		if ( ! empty( $result['locked'] ) ) {
			printf( '<div class="notice notice-warning" id="soli-fb-run-result"><p>%s</p></div>', esc_html__( 'An import is already running. Try again in a few minutes.', 'soli-facebook-import' ) );
			return;
		}

		$summary = sprintf(
			/* translators: 1: number of posts created, 2: number of posts already imported */
			__( 'Import finished: %1$d new post(s), %2$d already imported.', 'soli-facebook-import' ),
			$result['imported'],
			$result['skipped']
		);
		if ( ! empty( $result['updated'] ) ) {
			$summary .= ' ' . sprintf(
				/* translators: %d: number of posts updated */
				__( '%d post(s) updated because they changed on Facebook.', 'soli-facebook-import' ),
				$result['updated']
			);
		}
		if ( $result['waiting'] ) {
			$summary .= ' ' . sprintf(
				/* translators: %d: number of posts left for the next run */
				__( '%d more wait for the next run.', 'soli-facebook-import' ),
				$result['waiting']
			);
		}

		$class = $result['errors'] ? 'notice-error' : 'notice-success';
		echo '<div class="notice ' . esc_attr( $class ) . '" id="soli-fb-run-result"><p>' . esc_html( $summary ) . '</p>';
		if ( $result['imported'] ) {
			echo '<p><a href="' . esc_url( admin_url( 'edit.php?post_type=post&post_status=' . ( Settings::publishes() ? 'publish' : 'draft' ) ) ) . '">' . esc_html__( 'View the imported posts', 'soli-facebook-import' ) . '</a></p>';
		}
		if ( ! empty( $result['kept'] ) ) {
			echo '<p>' . esc_html__( 'Changed on Facebook, but not updated because they were edited here:', 'soli-facebook-import' ) . '</p><ul class="soli-fb-kept">';
			foreach ( $result['kept'] as $post_id ) {
				$link = get_edit_post_link( (int) $post_id, 'raw' );
				$name = get_the_title( (int) $post_id );
				echo '<li>' . ( $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name ) ) . '</li>';
			}
			echo '</ul>';
		}
		foreach ( $result['errors'] as $error ) {
			echo '<p>' . esc_html( $error ) . '</p>';
		}
		echo '</div>';
	}

	public static function authorize( string $action ): void {
		if ( ! Access::can() ) {
			wp_die( esc_html__( 'You are not allowed to manage the Facebook import.', 'soli-facebook-import' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Back to the settings page with a notice; $flash survives the redirect.
	 */
	public static function finish( string $notice, array $flash = array() ): void {
		set_transient( self::flash_key(), $flash, MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url( array( 'notice' => $notice ) ) );
		exit;
	}

	private static function flash_key(): string {
		return 'soli_fb_import_flash_' . get_current_user_id();
	}
}
