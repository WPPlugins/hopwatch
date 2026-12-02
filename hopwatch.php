<?php
/**
 * Plugin Name:       Hopwatch
 * Description:       Sends page requests and fatal PHP errors to Azure Application Insights, with optional cookieless browser monitoring.
 * Version:           1.0.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Syndicate.Consulting
 * Author URI:        https://syndicate.consulting
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hopwatch
 *
 * Hopwatch is an independent product and is not affiliated with, sponsored
 * by or endorsed by Microsoft. Microsoft, Azure and Application Insights are
 * trademarks of the Microsoft group of companies.
 *
 * @package Hopwatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class.
 */
final class Hopwatch_Plugin {

	const VERSION     = '1.0.0';
	const OPTION      = 'hopwatch_settings';
	const PAGE        = 'hopwatch';
	const TEST_ACTION = 'hopwatch_test';
	const SDK_VERSION = '3.4.6';

	/**
	 * Name of the App Service setting / environment variable / constant that holds the connection string.
	 */
	const ENV = 'APPLICATIONINSIGHTS_CONNECTION_STRING';

	/**
	 * Requests taking at least this many seconds are always reported.
	 */
	const SLOW_SECONDS = 3;

	/**
	 * After a failed delivery, nothing is sent for this many seconds, so that an unreachable
	 * ingestion endpoint cannot keep PHP workers busy.
	 */
	const BACKOFF_SECONDS = 60;

	/**
	 * Transient that marks the backoff period.
	 */
	const BACKOFF_KEY = 'hopwatch_backoff';

	/**
	 * Request start time.
	 *
	 * @var float
	 */
	private static $start;

	/**
	 * Operation id shared by all telemetry of this request.
	 *
	 * @var string
	 */
	private static $operation_id;

	/**
	 * Parsed connection string; null = not parsed yet, false = missing or invalid.
	 *
	 * @var array{ikey: string, endpoint: string}|false|null
	 */
	private static $conn;

	/**
	 * Boot.
	 */
	public static function init(): void {
		self::$start        = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && is_numeric( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		self::$operation_id = bin2hex( random_bytes( 16 ) );

		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
			add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
			add_action( 'admin_post_' . self::TEST_ACTION, array( __CLASS__, 'send_test' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_links' ) );
		}

		// Nothing is sent anywhere until an administrator switches sending on in the
		// settings, even when a connection string is already present on the server.
		if ( ! self::opt( 'enabled' ) || ! self::connection() ) {
			return;
		}

		// Runs at the end of every request, also after a fatal error: the WordPress
		// fatal-error handler shows its error page without exiting.
		register_shutdown_function( array( __CLASS__, 'on_shutdown' ) );

		if ( self::opt( 'browser' ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_browser_script' ) );
		}
	}

	/* ---------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------- */

	/**
	 * Setting value, with defaults. A stored value of the wrong type falls back to the default.
	 *
	 * @param string $key Key.
	 * @return string|int|bool
	 */
	private static function opt( $key ) {
		$defaults = array(
			'enabled'           => false,
			'connection_string' => '',
			'role_name'         => '',
			'sampling'          => 100,
			'browser'           => false,
			'track_admin'       => false,
		);
		$stored   = get_option( self::OPTION, array() );
		$value    = is_array( $stored ) && array_key_exists( $key, $stored ) ? $stored[ $key ] : null;
		$default  = isset( $defaults[ $key ] ) ? $defaults[ $key ] : '';
		if ( is_string( $default ) ) {
			return is_string( $value ) ? $value : $default;
		}
		if ( is_int( $default ) ) {
			return is_int( $value ) ? $value : $default;
		}
		return is_bool( $value ) ? $value : $default;
	}

	/**
	 * A $_SERVER value as an unslashed string ('' when missing or not a string).
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private static function server_value( $key ) {
		return isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ? wp_unslash( $_SERVER[ $key ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by every caller.
	}

	/**
	 * Cloud role name: the setting, or else the site's domain.
	 *
	 * @return string
	 */
	private static function role_name() {
		$role = (string) self::opt( 'role_name' );
		if ( '' === $role ) {
			$role = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}
		return '' !== $role ? $role : 'website';
	}

	/**
	 * Whether the connection string comes from the server (constant or environment variable).
	 *
	 * @return bool
	 */
	private static function from_server() {
		return defined( self::ENV ) || false !== getenv( self::ENV );
	}

	/**
	 * Connection string: constant or environment variable first, then the plugin setting.
	 *
	 * @return string
	 */
	private static function connection_string() {
		if ( defined( self::ENV ) ) {
			return (string) constant( self::ENV );
		}
		$env = getenv( self::ENV );
		return false !== $env ? (string) $env : (string) self::opt( 'connection_string' );
	}

	/**
	 * Instrumentation key and ingestion URL from the connection string.
	 *
	 * @return array{ikey: string, endpoint: string}|null
	 */
	private static function connection() {
		if ( null === self::$conn ) {
			$parts = array();
			foreach ( explode( ';', self::connection_string() ) as $pair ) {
				$kv = explode( '=', trim( $pair ), 2 );
				if ( 2 === count( $kv ) ) {
					$parts[ strtolower( trim( $kv[0] ) ) ] = trim( $kv[1] );
				}
			}
			$endpoint   = empty( $parts['ingestionendpoint'] ) ? 'https://dc.services.visualstudio.com' : $parts['ingestionendpoint'];
			self::$conn = empty( $parts['instrumentationkey'] ) || 'https' !== wp_parse_url( $endpoint, PHP_URL_SCHEME ) ? false : array(
				'ikey'     => $parts['instrumentationkey'],
				'endpoint' => untrailingslashit( $endpoint ) . '/v2/track',
			);
		}
		return self::$conn ? self::$conn : null;
	}

	/**
	 * Admin menu.
	 */
	public static function admin_menu(): void {
		add_options_page(
			__( 'Hopwatch', 'hopwatch' ),
			__( 'Hopwatch', 'hopwatch' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'settings_page' )
		);
	}

	/**
	 * "Settings" link on the plugins screen.
	 *
	 * @param array<int|string, string> $links Links.
	 * @return array<int|string, string>
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ), esc_html__( 'Settings', 'hopwatch' ) )
		);
		return $links;
	}

	/**
	 * Register the option.
	 */
	public static function register_settings(): void {
		register_setting(
			self::OPTION,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			)
		);
	}

	/**
	 * Sanitize settings.
	 *
	 * @param mixed $in Input.
	 * @return array{enabled: bool, connection_string: string, role_name: string, sampling: int, browser: bool, track_admin: bool}
	 */
	public static function sanitize( $in ) {
		$in = (array) $in;
		return array(
			'enabled'           => ! empty( $in['enabled'] ),
			'connection_string' => isset( $in['connection_string'] ) && is_string( $in['connection_string'] ) ? sanitize_text_field( $in['connection_string'] ) : '',
			'role_name'         => isset( $in['role_name'] ) && is_string( $in['role_name'] ) ? sanitize_text_field( $in['role_name'] ) : '',
			'sampling'          => isset( $in['sampling'] ) && is_scalar( $in['sampling'] ) ? (int) max( 0, min( 100, absint( $in['sampling'] ) ) ) : 100,
			'browser'           => ! empty( $in['browser'] ),
			'track_admin'       => ! empty( $in['track_admin'] ),
		);
	}

	/**
	 * Settings page.
	 */
	public static function settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$conn = self::connection();
		$name = self::OPTION;

		$test_key = self::TEST_ACTION . '_' . get_current_user_id();
		$test     = get_transient( $test_key );
		if ( false !== $test ) {
			delete_transient( $test_key );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Hopwatch', 'hopwatch' ); ?></h1>
			<p><?php esc_html_e( 'Sends page requests and fatal PHP errors to Azure Application Insights.', 'hopwatch' ); ?></p>

			<?php if ( is_array( $test ) && isset( $test['ok'], $test['message'] ) && is_string( $test['message'] ) ) : ?>
				<?php if ( $test['ok'] ) : ?>
					<div class="notice notice-success"><p><?php esc_html_e( 'The test message was accepted. It appears within a few minutes under Logs (traces).', 'hopwatch' ); ?></p></div>
				<?php else : ?>
					<div class="notice notice-error"><p>
						<?php
						/* translators: %s: error message returned by the ingestion endpoint or the HTTP client. */
						echo esc_html( sprintf( __( 'The test message was not accepted: %s', 'hopwatch' ), $test['message'] ) );
						?>
					</p></div>
				<?php endif; ?>
			<?php endif; ?>

			<p>
				<?php esc_html_e( 'Status:', 'hopwatch' ); ?>
				<?php if ( $conn && self::opt( 'enabled' ) ) : ?>
					<strong><?php esc_html_e( 'active', 'hopwatch' ); ?></strong> &mdash;
					<?php
					/* translators: %s: host name of the ingestion endpoint. */
					printf( esc_html__( 'data is sent to %s', 'hopwatch' ), '<code>' . esc_html( (string) wp_parse_url( $conn['endpoint'], PHP_URL_HOST ) ) . '</code>' );
					?>
				<?php elseif ( $conn ) : ?>
					<strong><?php esc_html_e( 'not active', 'hopwatch' ); ?></strong> &mdash;
					<?php esc_html_e( 'a connection string is available, but sending is switched off. Nothing is sent until you switch it on below.', 'hopwatch' ); ?>
				<?php else : ?>
					<strong><?php esc_html_e( 'not active', 'hopwatch' ); ?></strong> &mdash;
					<?php esc_html_e( 'enter a valid connection string below.', 'hopwatch' ); ?>
				<?php endif; ?>
			</p>

			<form method="post" action="options.php">
				<?php settings_fields( self::OPTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Send telemetry', 'hopwatch' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[enabled]" value="1" <?php checked( self::opt( 'enabled' ) ); ?>> <?php esc_html_e( 'Send data from this site to Azure Application Insights', 'hopwatch' ); ?></label>
							<p class="description"><?php esc_html_e( 'Off by default. While this is off, the plugin contacts no external service, except when you click "Send test message".', 'hopwatch' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hopwatch-cs"><?php esc_html_e( 'Connection string', 'hopwatch' ); ?></label></th>
						<td>
							<?php if ( self::from_server() ) : ?>
								<p><strong>
									<?php
									/* translators: %s: name of the server setting. */
									printf( esc_html__( 'Taken from the server setting %s.', 'hopwatch' ), '<code>' . esc_html( self::ENV ) . '</code>' );
									?>
								</strong></p>
								<input type="hidden" name="<?php echo esc_attr( $name ); ?>[connection_string]" value="<?php echo esc_attr( (string) self::opt( 'connection_string' ) ); ?>">
							<?php else : ?>
								<input type="text" class="large-text code" id="hopwatch-cs" name="<?php echo esc_attr( $name ); ?>[connection_string]" value="<?php echo esc_attr( (string) self::opt( 'connection_string' ) ); ?>" placeholder="InstrumentationKey=…;IngestionEndpoint=https://…">
								<p class="description"><?php esc_html_e( 'Azure portal → your Application Insights resource → Overview → Connection String.', 'hopwatch' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hopwatch-role"><?php esc_html_e( 'Site name', 'hopwatch' ); ?></label></th>
						<td>
							<input type="text" id="hopwatch-role" name="<?php echo esc_attr( $name ); ?>[role_name]" value="<?php echo esc_attr( (string) self::opt( 'role_name' ) ); ?>" placeholder="<?php echo esc_attr( self::role_name() ); ?>" class="regular-text">
							<p class="description"><?php esc_html_e( 'Cloud role name in Application Insights. Leave empty to use the site\'s domain name.', 'hopwatch' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hopwatch-sampling"><?php esc_html_e( 'Request sampling', 'hopwatch' ); ?></label></th>
						<td>
							<input type="number" min="0" max="100" id="hopwatch-sampling" name="<?php echo esc_attr( $name ); ?>[sampling]" value="<?php echo esc_attr( (string) self::opt( 'sampling' ) ); ?>" class="small-text"> %
							<p class="description"><?php esc_html_e( 'Share of normal page requests that is reported. Fatal errors, failed (5xx) and slow requests are always reported.', 'hopwatch' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Admin area', 'hopwatch' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[track_admin]" value="1" <?php checked( self::opt( 'track_admin' ) ); ?>> <?php esc_html_e( 'Also report normal requests in wp-admin', 'hopwatch' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Browser', 'hopwatch' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[browser]" value="1" <?php checked( self::opt( 'browser' ) ); ?>> <?php esc_html_e( 'Also measure in visitors\' browsers (page load time, JavaScript errors)', 'hopwatch' ); ?></label>
							<p class="description"><?php esc_html_e( 'Uses no cookies and stores nothing in the browser. Visitors\' browsers send data directly to Application Insights; mention this in your privacy policy.', 'hopwatch' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<?php if ( $conn ) : ?>
				<h2><?php esc_html_e( 'Test the connection', 'hopwatch' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::TEST_ACTION ); ?>">
					<?php wp_nonce_field( self::TEST_ACTION ); ?>
					<?php submit_button( __( 'Send test message', 'hopwatch' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * "Send test message" button.
	 */
	public static function send_test(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'hopwatch' ) );
		}
		check_admin_referer( self::TEST_ACTION );

		$result = ! self::connection() ? 'not configured' : self::post(
			array(
				self::envelope(
					'Message',
					'MessageData',
					array(
						'ver'           => 2,
						'message'       => 'Hopwatch test message from ' . home_url( '/' ),
						'severityLevel' => 1,
					)
				),
			),
			true
		);
		set_transient(
			self::TEST_ACTION . '_' . get_current_user_id(),
			array(
				'ok'      => true === $result,
				'message' => true === $result ? '' : (string) $result,
			),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Server telemetry
	 * ------------------------------------------------------------------- */

	/**
	 * End of request: report the request and any fatal error.
	 */
	public static function on_shutdown(): void {
		try {
			$error = error_get_last();
			$fatal = $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true );
			$code  = (int) http_response_code();
			if ( $fatal && $code < 500 ) {
				$code = 500;
			}

			if ( $code < 500 && ! self::should_track_request() ) {
				return;
			}

			if ( false !== get_transient( self::BACKOFF_KEY ) ) {
				return; // A recent delivery failed: pause sending for a moment.
			}

			$items   = $fatal ? array( self::exception_envelope( $error ) ) : array();
			$items[] = self::request_envelope( $code );

			// Deliver the page to the visitor first, then send.
			if ( function_exists( 'fastcgi_finish_request' ) ) {
				fastcgi_finish_request();
				self::post( $items, true );
			} else {
				self::post( $items, false );
			}
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Monitoring must never break the site.
		}
	}

	/**
	 * Whether a request without a server error should be reported.
	 *
	 * @return bool
	 */
	private static function should_track_request() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return false;
		}
		// The heartbeat runs every 15-60 seconds while wp-admin is open: noise.
		if ( wp_doing_ajax() && isset( $_POST['action'] ) && 'heartbeat' === $_POST['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only comparison, no data is processed.
			return false;
		}
		if ( ( is_admin() || wp_doing_ajax() ) && ! self::opt( 'track_admin' ) ) {
			return false;
		}
		if ( microtime( true ) - self::$start >= self::SLOW_SECONDS ) {
			return true;
		}
		$rate = (int) self::opt( 'sampling' );
		return $rate >= 100 || ( $rate > 0 && wp_rand( 1, 100 ) <= $rate );
	}

	/**
	 * Request telemetry.
	 *
	 * @param int $code HTTP status.
	 * @return array<string, mixed>
	 */
	private static function request_envelope( $code ) {
		$code   = $code ? $code : 200;
		$method = strtoupper( sanitize_key( self::server_value( 'REQUEST_METHOD' ) ) );
		$method = '' !== $method ? $method : 'GET';
		$name   = $method . ' ' . self::current_path();

		return self::envelope(
			'Request',
			'RequestData',
			array(
				'ver'          => 2,
				'id'           => self::$operation_id,
				'name'         => $name,
				'duration'     => self::timespan( microtime( true ) - self::$start ),
				'responseCode' => (string) $code,
				'success'      => $code < 400,
				'url'          => self::current_url(),
				'properties'   => array(
					'requestType'  => self::request_type(),
					'wpVersion'    => get_bloginfo( 'version' ),
					'phpVersion'   => PHP_VERSION,
					'memoryPeakMB' => (string) round( memory_get_peak_usage( true ) / 1048576, 1 ),
				),
			),
			$name
		);
	}

	/**
	 * Exception telemetry from an error_get_last() array.
	 *
	 * @param array{type: int, message: string, file: string, line: int} $error Error.
	 * @return array<string, mixed>
	 */
	private static function exception_envelope( $error ) {
		$message = (string) $error['message'];
		$file    = (string) $error['file'];
		$line    = (int) $error['line'];
		$type    = 'PHP Fatal error';
		// "Uncaught TypeError: ..." - report the real class name.
		if ( preg_match( '/^Uncaught ([\\\\A-Za-z0-9_]+)(:| in )/', $message, $m ) ) {
			$type = $m[1];
		}
		// Plugin or theme the error came from, e.g. "plugins/woocommerce".
		$component = preg_match( '#wp-content/(plugins|themes|mu-plugins)/([^/]+)#', $file, $m ) ? $m[1] . '/' . $m[2] : 'core';

		return self::envelope(
			'Exception',
			'ExceptionData',
			array(
				'ver'           => 2,
				'severityLevel' => 4,
				'exceptions'    => array(
					array(
						'id'           => 1,
						'typeName'     => $type,
						'message'      => substr( (string) strtok( $message, "\n" ), 0, 1024 ),
						'hasFullStack' => false,
						'stack'        => substr( self::strip_stack_arguments( $message ), 0, 32000 ),
						'parsedStack'  => array(
							array(
								'level'    => 0,
								'method'   => $component,
								'assembly' => $component,
								'fileName' => $file,
								'line'     => $line,
							),
						),
					),
				),
				'properties'    => array(
					'component' => $component,
					'file'      => $file,
					'line'      => (string) $line,
				),
			)
		);
	}

	/**
	 * Remove argument values from the stack trace lines of an error message, e.g.
	 * "#0 /path/file.php(12): login('secret')" becomes "#0 /path/file.php(12): login(...)".
	 * Argument values can contain passwords or personal data.
	 *
	 * @param string $message Error message, possibly with a stack trace.
	 * @return string
	 */
	private static function strip_stack_arguments( $message ) {
		$clean = preg_replace( '/^(#\d+ (?:\[internal function\]|.*?\(\d+\)): [^\s(]+)\(.*\)$/m', '$1(...)', $message );
		return is_string( $clean ) ? $clean : '';
	}

	/**
	 * Telemetry envelope.
	 *
	 * @param string $kind      Request|Exception|Message.
	 * @param string $base_type Data type.
	 * @param array<string, mixed> $base_data Data.
	 * @param string $op_name   Operation name.
	 * @return array<string, mixed>
	 */
	private static function envelope( $kind, $base_type, $base_data, $op_name = '' ) {
		$conn     = self::connection();
		$ikey     = $conn ? $conn['ikey'] : '';
		$instance = getenv( 'WEBSITE_INSTANCE_ID' ); // Set by Azure App Service.
		$tags     = array(
			'ai.cloud.role'          => self::role_name(),
			'ai.cloud.roleInstance'  => $instance ? substr( $instance, 0, 12 ) : (string) gethostname(),
			'ai.operation.id'        => self::$operation_id,
			'ai.internal.sdkVersion' => 'php-hopwatch:' . self::VERSION,
		);
		if ( $op_name ) {
			$tags['ai.operation.name'] = $op_name;
		}
		$ip = self::client_ip();
		if ( $ip ) {
			$tags['ai.location.ip'] = $ip; // Used to derive the country; masked by Application Insights by default.
		}
		$now = microtime( true );
		return array(
			'name' => 'Microsoft.ApplicationInsights.' . str_replace( '-', '', $ikey ) . '.' . $kind,
			'time' => gmdate( 'Y-m-d\TH:i:s', (int) $now ) . sprintf( '.%03dZ', (int) ( fmod( $now, 1 ) * 1000 ) ),
			'iKey' => $ikey,
			'tags' => $tags,
			'data' => array(
				'baseType' => $base_type,
				'baseData' => $base_data,
			),
		);
	}

	/**
	 * Send telemetry.
	 *
	 * @param array<int, array<string, mixed>> $items Envelopes.
	 * @param bool  $blocking Wait for the answer.
	 * @return true|string True when accepted (or sent without waiting), otherwise an error description.
	 */
	private static function post( $items, $blocking ) {
		$conn = self::connection();
		if ( ! $conn ) {
			return 'not configured';
		}
		$body = wp_json_encode( $items );
		if ( false === $body ) {
			return 'could not encode telemetry';
		}
		// wp_safe_remote_post() refuses local and private network addresses.
		$res = wp_safe_remote_post(
			$conn['endpoint'],
			array(
				'timeout'  => $blocking ? 2.0 : 0.5,
				'blocking' => $blocking,
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => $body,
			)
		);
		if ( ! $blocking ) {
			return true;
		}
		if ( is_wp_error( $res ) ) {
			set_transient( self::BACKOFF_KEY, 1, self::BACKOFF_SECONDS );
			return $res->get_error_message();
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 === $code ) {
			return true;
		}
		if ( 408 === $code || 429 === $code || $code >= 500 ) {
			set_transient( self::BACKOFF_KEY, 1, self::BACKOFF_SECONDS );
		}
		$data   = json_decode( wp_remote_retrieve_body( $res ), true );
		$errors = is_array( $data ) && isset( $data['errors'] ) && is_array( $data['errors'] ) ? $data['errors'] : array();
		$first  = isset( $errors[0] ) && is_array( $errors[0] ) ? $errors[0] : array();
		$msg    = isset( $first['message'] ) && is_string( $first['message'] ) ? $first['message'] : wp_remote_retrieve_body( $res );
		return 'HTTP ' . $code . ' ' . substr( $msg, 0, 200 );
	}

	/* ---------------------------------------------------------------------
	 * Browser telemetry
	 * ------------------------------------------------------------------- */

	/**
	 * Enqueue the bundled Application Insights JavaScript SDK (no cookies).
	 */
	public static function enqueue_browser_script(): void {
		if ( is_customize_preview() ) {
			return;
		}
		$suffix = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
		wp_enqueue_script(
			'hopwatch-sdk',
			plugins_url( 'assets/js/ai.' . self::SDK_VERSION . '.gbl' . $suffix . '.js', __FILE__ ),
			array(),
			self::SDK_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_enqueue_script(
			'hopwatch-browser',
			plugins_url( 'assets/js/hopwatch.js', __FILE__ ),
			array( 'hopwatch-sdk' ),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		$config = wp_json_encode(
			array(
				'connectionString' => self::connection_string(),
				'roleName'         => self::role_name() . '-browser',
				'operationId'      => self::$operation_id,
			)
		);
		if ( false === $config ) {
			wp_dequeue_script( 'hopwatch-browser' );
			return;
		}
		wp_add_inline_script( 'hopwatch-browser', 'var hopwatchConfig = ' . $config . ';', 'before' );
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Duration as Application Insights timespan "d.hh:mm:ss.fffffff".
	 *
	 * @param float $seconds Seconds.
	 * @return string
	 */
	private static function timespan( $seconds ) {
		$ms = (int) round( max( 0, $seconds ) * 1000 );
		return sprintf( '%d.%02d:%02d:%02d.%03d0000', intdiv( $ms, 86400000 ), intdiv( $ms, 3600000 ) % 24, intdiv( $ms, 60000 ) % 60, intdiv( $ms, 1000 ) % 60, $ms % 1000 );
	}

	/**
	 * Request path without query string (which may contain personal data).
	 *
	 * @return string
	 */
	private static function current_path() {
		$uri  = esc_url_raw( self::server_value( 'REQUEST_URI' ) );
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		return '' !== $path ? $path : '/';
	}

	/**
	 * Current URL without query string.
	 *
	 * @return string
	 */
	private static function current_url() {
		$host = sanitize_text_field( self::server_value( 'HTTP_HOST' ) );
		$host = '' !== $host ? $host : (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return ( is_ssl() ? 'https://' : 'http://' ) . $host . self::current_path();
	}

	/**
	 * Visitor IP, also behind a load balancer.
	 *
	 * @return string
	 */
	private static function client_ip() {
		foreach ( array( 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ) as $key ) {
			$raw = sanitize_text_field( self::server_value( $key ) );
			if ( '' !== $raw ) {
				$list = explode( ',', $raw );
				$ip   = (string) preg_replace( '/^(\d+\.\d+\.\d+\.\d+):\d+$/', '$1', trim( $list[0] ) ); // Strip "ip:port".
				if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
					return $ip;
				}
			}
		}
		return '';
	}

	/**
	 * Kind of request.
	 *
	 * @return string
	 */
	private static function request_type() {
		if ( wp_doing_cron() ) {
			return 'cron';
		}
		if ( wp_doing_ajax() ) {
			return 'ajax';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}
		if ( is_admin() ) {
			return 'admin';
		}
		if ( ! did_action( 'wp' ) ) {
			return 'other';
		}
		$types = array(
			'is_front_page' => 'front-page',
			'is_home'       => 'blog',
			'is_singular'   => 'single',
			'is_search'     => 'search',
			'is_404'        => '404',
			'is_archive'    => 'archive',
			'is_feed'       => 'feed',
		);
		foreach ( $types as $fn => $label ) {
			if ( $fn() ) {
				return $label;
			}
		}
		return 'other';
	}
}

Hopwatch_Plugin::init();
