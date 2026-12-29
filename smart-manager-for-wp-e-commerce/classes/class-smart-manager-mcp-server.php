<?php
/**
 * Smart Manager MCP server: /wp-json/smart-manager/mcp, on the MCP Adapter plugin.
 *
 * Lists only the Smart Manager abilities. Exists only while "Connect AI agents" is on in the Smart Manager settings.
 *
 * @package Smart_Manager
 * @since   9.5.0
 * @version 9.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Smart_Manager_MCP_Server' ) ) {

	/**
	 * Registers the Smart Manager MCP server.
	 */
	class Smart_Manager_MCP_Server {

		/**
		 * Singleton instance.
		 *
		 * @var Smart_Manager_MCP_Server|null
		 */
		protected static $instance = null;

		/**
		 * Get the singleton instance.
		 *
		 * @return Smart_Manager_MCP_Server
		 */
		public static function instance() {
			if ( is_null( self::$instance ) ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Hook the server. The MCP Adapter plugin fires this action; without it nothing happens.
		 */
		public function __construct() {
			add_action( 'mcp_adapter_init', array( $this, 'register_server' ) );
		}

		/**
		 * Register the MCP server with the Smart Manager abilities as tools.
		 *
		 * @param object $adapter MCP Adapter.
		 * @return void
		 */
		public function register_server( $adapter = null ) {
			if ( ( ! $this->is_ai_access_on() ) || ( ! is_object( $adapter ) ) || ( ! is_callable( array( $adapter, 'create_server' ) ) ) || ( ! function_exists( 'wp_get_abilities' ) ) || ( ! class_exists( 'WP\MCP\Transport\HttpTransport' ) ) || ( ! class_exists( 'WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler' ) ) ) {
				return;
			}
			wp_get_abilities(); // Registers the abilities, if nothing asked for them yet.
			$tools = apply_filters( 'sa_sm_mcp_tools', array() );
			if ( empty( $tools ) || ( ! is_array( $tools ) ) ) {
				return;
			}
			try {
				$result = $adapter->create_server(
					'smart-manager',
					'smart-manager',
					'mcp',
					_x( 'Smart Manager', 'MCP server name', 'smart-manager-for-wp-e-commerce' ),
					_x( 'Find, edit and bulk edit store records with Smart Manager, with preview, Tasks and undo.', 'MCP server description', 'smart-manager-for-wp-e-commerce' ),
					( defined( 'SM_PLUGIN_FILE' ) ) ? (string) get_file_data( SM_PLUGIN_FILE, array( 'version' => 'Version' ) )['version'] : '',
					array( 'WP\MCP\Transport\HttpTransport' ),
					'WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler',
					null,
					array_values( array_unique( $tools ) ),
					array(),
					array(),
					array( $this, 'can_connect' )
				);
				$error  = ( is_wp_error( $result ) ) ? $result->get_error_message() : '';
			} catch ( Throwable $e ) {
				$error = $e->getMessage();
			}
			if ( ( '' !== $error ) && ( is_callable( 'sa_manager_log' ) ) ) {
				/* translators: %s: error message */
				sa_manager_log( 'error', sprintf( _x( 'The Smart Manager MCP server could not be created: %s', 'MCP server error', 'smart-manager-for-wp-e-commerce' ), $error ) );
			}
		}

		/**
		 * Whether the current user may connect. Each ability checks its own dashboard and action as well.
		 *
		 * @return bool
		 */
		public function can_connect() {
			if ( ( ! $this->is_ai_access_on() ) || ( ! is_user_logged_in() ) ) {
				return false;
			}
			// Without Access Privilege (Lite), only administrators.
			return ( is_callable( array( 'Smart_Manager_Pro_Access_Privilege', 'check_access' ) ) ) ? ( true === Smart_Manager_Pro_Access_Privilege::check_access( '', 'read', 'ai' ) ) : current_user_can( 'manage_options' );
		}

		/**
		 * Whether "Connect AI agents" is on in the Smart Manager settings.
		 *
		 * @return bool
		 */
		protected function is_ai_access_on() {
			return ( ( class_exists( 'Smart_Manager_Settings' ) ) && ( 'yes' === Smart_Manager_Settings::get( 'enable_ai_access' ) ) );
		}
	}

	Smart_Manager_MCP_Server::instance();
}
