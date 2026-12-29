<?php
/**
 * MCP Adapter plugin setup: whether it's ready, and installing and activating it in one click from the Smart Manager settings.
 *
 * Only needed while the Smart Manager MCP server runs on the MCP Adapter plugin. To drop that dependency, delete this file,
 * its include in class-smart-manager.php and the 'mcpAdapter' entry of sa_sm_get_ai_apps_connection_params() (classes/class-smart-manager-utils.php):
 * the settings panel skips the MCP Adapter notice when that entry is missing.
 *
 * @package Smart_Manager
 * @since   9.5.0
 * @version 9.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Smart_Manager_MCP_Adapter_Setup' ) ) {

	/**
	 * Installs and activates the MCP Adapter plugin.
	 */
	class Smart_Manager_MCP_Adapter_Setup {

		/**
		 * The MCP Adapter plugin's slug on WordPress.org.
		 *
		 * @var string
		 */
		const SLUG = 'mcp-adapter';

		/**
		 * The MCP Adapter plugin's main file, relative to the plugins folder.
		 *
		 * @var string
		 */
		const PLUGIN_FILE = 'mcp-adapter/mcp-adapter.php';

		/**
		 * AJAX action, also the nonce action.
		 *
		 * @var string
		 */
		const AJAX_ACTION = 'sm_install_mcp_adapter';

		/**
		 * Singleton instance.
		 *
		 * @var Smart_Manager_MCP_Adapter_Setup|null
		 */
		protected static $instance = null;

		/**
		 * Get the singleton instance.
		 *
		 * @return Smart_Manager_MCP_Adapter_Setup
		 */
		public static function instance() {
			if ( is_null( self::$instance ) ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Hook the AJAX action.
		 */
		public function __construct() {
			add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'install_and_activate' ) );
		}

		/**
		 * The MCP Adapter plugin's state, for the settings panel.
		 *
		 * @return array Whether it's active and installed, whether the current user can install and activate it, the AJAX action and nonce, and the plugin's Add New search.
		 */
		public static function get_status() {
			return array(
				'active'      => self::is_active(),
				'installed'   => self::is_installed(),
				'canInstall'  => current_user_can( 'install_plugins' ),
				'canActivate' => current_user_can( 'activate_plugins' ),
				'action'      => self::AJAX_ACTION,
				'nonce'       => wp_create_nonce( self::AJAX_ACTION ),
				'installURL'  => self_admin_url( 'plugin-install.php?s=' . self::SLUG . '&tab=search&type=term' ),
			);
		}

		/**
		 * Whether the MCP Adapter plugin is active (its main class is loaded).
		 *
		 * @return bool
		 */
		public static function is_active() {
			return class_exists( 'WP\MCP\Core\McpAdapter' );
		}

		/**
		 * Whether the MCP Adapter plugin is installed.
		 *
		 * @return bool
		 */
		public static function is_installed() {
			return file_exists( WP_PLUGIN_DIR . '/' . self::PLUGIN_FILE );
		}

		/**
		 * AJAX: install the MCP Adapter plugin from WordPress.org if it's missing, then activate it.
		 *
		 * @return void Sends a JSON response: success, or an error with a message ('installed' set once only activating failed).
		 */
		public function install_and_activate() {
			check_ajax_referer( self::AJAX_ACTION, 'security' );
			if ( ! current_user_can( 'activate_plugins' ) ) {
				wp_send_json_error( array( 'message' => _x( 'You do not have permission to activate plugins.', 'MCP Adapter setup', 'smart-manager-for-wp-e-commerce' ) ), 403 );
			}
			if ( self::is_active() ) {
				wp_send_json_success();
			}
			if ( ! self::is_installed() ) {
				$installed = $this->install();
				if ( is_wp_error( $installed ) ) {
					wp_send_json_error( array( 'message' => $installed->get_error_message() ) );
				}
			}
			if ( ! function_exists( 'activate_plugin' ) ) {
				if ( ! file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
					wp_send_json_error(
						array(
							'message'   => _x( 'The MCP Adapter plugin could not be activated.', 'MCP Adapter setup', 'smart-manager-for-wp-e-commerce' ),
							'installed' => true,
						)
					);
				}
				include_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$activated = activate_plugin( self::PLUGIN_FILE );
			if ( is_wp_error( $activated ) ) {
				wp_send_json_error(
					array(
						'message'   => $activated->get_error_message(),
						'installed' => true,
					)
				);
			}
			wp_send_json_success();
		}

		/**
		 * Install the MCP Adapter plugin from WordPress.org.
		 *
		 * @return true|WP_Error True once installed, else the error.
		 */
		protected function install() {
			if ( ! current_user_can( 'install_plugins' ) ) {
				return new WP_Error( 'sm_mcp_adapter_cannot_install', _x( 'You do not have permission to install plugins.', 'MCP Adapter setup', 'smart-manager-for-wp-e-commerce' ) );
			}
			foreach ( array( 'file.php', 'misc.php', 'plugin.php', 'plugin-install.php', 'class-wp-upgrader.php' ) as $file ) {
				if ( ! file_exists( ABSPATH . 'wp-admin/includes/' . $file ) ) {
					return new WP_Error( 'sm_mcp_adapter_install_failed', _x( 'The MCP Adapter plugin could not be installed.', 'MCP Adapter setup', 'smart-manager-for-wp-e-commerce' ) );
				}
				include_once ABSPATH . 'wp-admin/includes/' . $file;
			}
			$api = plugins_api(
				'plugin_information',
				array(
					'slug'   => self::SLUG,
					'fields' => array( 'sections' => false ),
				)
			);
			if ( is_wp_error( $api ) ) {
				return $api;
			}
			if ( empty( $api->download_link ) ) {
				return new WP_Error( 'sm_mcp_adapter_install_failed', _x( 'The MCP Adapter plugin could not be downloaded from WordPress.org.', 'MCP Adapter setup', 'smart-manager-for-wp-e-commerce' ) );
			}
			$skin   = new WP_Ajax_Upgrader_Skin();
			$result = ( new Plugin_Upgrader( $skin ) )->install( $api->download_link );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( is_wp_error( $skin->result ) ) {
				return $skin->result;
			}
			if ( $skin->get_errors()->has_errors() ) {
				return new WP_Error( 'sm_mcp_adapter_install_failed', $skin->get_error_messages() );
			}
			if ( is_null( $result ) ) {
				// WordPress couldn't write to the plugins folder without FTP details.
				return new WP_Error( 'sm_mcp_adapter_install_failed', _x( 'The MCP Adapter plugin could not be installed: WordPress needs FTP details to write to the plugins folder.', 'MCP Adapter setup', 'smart-manager-for-wp-e-commerce' ) );
			}
			return ( true === $result ) ? true : new WP_Error( 'sm_mcp_adapter_install_failed', _x( 'The MCP Adapter plugin could not be installed.', 'MCP Adapter setup', 'smart-manager-for-wp-e-commerce' ) );
		}
	}

	Smart_Manager_MCP_Adapter_Setup::instance();
}
