<?php
/**
 * Smart Manager abilities: find and edit records from AI clients and REST.
 *
 * Registers Smart Manager with the WordPress Abilities API:
 * - REST: /wp-json/wp-abilities/v1/abilities/smart-manager/{ability}/run
 * - MCP, with the MCP Adapter plugin: /wp-json/smart-manager/mcp, see Smart_Manager_MCP_Server
 *
 * Lite: list dashboards, read their columns, find and read records, inline edit up to 3 records per call.
 * The Pro abilities (bulk edit, task status, undo) are registered too and answer with an upgrade message.
 * Smart_Manager_Pro_Abilities extends this class and lifts the limits.
 *
 * The abilities call the engine's service functions (search_record_ids(), get_records_by_ids(), update_records()) and never set request params.
 * Requirements: the Abilities API (WordPress 6.9+), the MCP Adapter plugin for MCP, HTTPS for Application Passwords,
 * and non-plain permalinks.
 *
 * @package Smart_Manager
 * @since   9.5.0
 * @version 9.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Smart_Manager_Abilities' ) ) {

	/**
	 * Registers and runs the Smart Manager abilities, with the Lite limits.
	 */
	class Smart_Manager_Abilities {

		/**
		 * Ability category slug, also the ability namespace.
		 *
		 * @var string
		 */
		const CATEGORY = 'smart-manager';

		/**
		 * Option prefix of the frozen selections. Options, as an object cache may drop transients early.
		 *
		 * @var string
		 */
		const SELECTION_PREFIX = 'sa_sm_ai_selection_';

		/**
		 * WP-Cron hook that deletes expired selections.
		 *
		 * @var string
		 */
		const CLEANUP_HOOK = 'sa_sm_ai_delete_expired_selections';

		/**
		 * Default number of records per page.
		 *
		 * @var int
		 */
		const PER_PAGE = 20;

		/**
		 * Maximum number of records per page.
		 *
		 * @var int
		 */
		const MAX_PER_PAGE = 100;

		/**
		 * Maximum number of records in one inline edit in Lite, as in the Lite grid.
		 *
		 * @var int
		 */
		const LITE_INLINE_RECORDS = 3;

		/**
		 * Dashboards of Smart Manager Lite, as in the Lite grid.
		 *
		 * @var array
		 */
		const LITE_DASHBOARDS = array( 'product', 'shop_order', 'shop_coupon', 'post', 'product_stock_log' );

		/**
		 * Advanced search operators of Smart Manager Pro.
		 *
		 * @var array
		 */
		const PRO_SEARCH_OPERATORS = array( 'startsWith', 'endsWith', 'anyOf', 'notStartsWith', 'notEndsWith', 'notAnyOf' );

		/**
		 * Error code that carries a Pro upgrade response.
		 *
		 * @var string
		 */
		const PRO_REQUIRED_CODE = 'sm_mcp_pro_required';

		/**
		 * Singleton instance.
		 *
		 * @var Smart_Manager_Abilities|null
		 */
		protected static $instance = null;

		/**
		 * Dashboard contexts built in this request, by dashboard key.
		 *
		 * @var array
		 */
		protected $contexts = array();

		/**
		 * Names of the abilities this class registered.
		 *
		 * @var array
		 */
		protected $registered_names = array();

		/**
		 * Get the singleton instance.
		 *
		 * @return Smart_Manager_Abilities
		 */
		public static function instance() {
			if ( is_null( static::$instance ) ) {
				static::$instance = new static();
			}
			return static::$instance;
		}

		/**
		 * Hook the registration. The Abilities API fires these actions only where it exists.
		 */
		public function __construct() {
			add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
			add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
			add_filter( 'sa_sm_mcp_tools', array( $this, 'add_mcp_tools' ) );
			add_action( self::CLEANUP_HOOK, array( $this, 'delete_expired_selections' ) );
		}

		/**
		 * Register the Smart Manager ability category.
		 *
		 * @return void
		 */
		public function register_category() {
			if ( ( ! function_exists( 'wp_register_ability_category' ) ) || ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( self::CATEGORY ) ) ) {
				return;
			}
			wp_register_ability_category(
				self::CATEGORY,
				array(
					'label'       => _x( 'Smart Manager', 'abilities category label', 'smart-manager-for-wp-e-commerce' ),
					'description' => _x( 'Find, read and edit records with Smart Manager, with the same permissions as the Smart Manager grid.', 'abilities category description', 'smart-manager-for-wp-e-commerce' ),
				)
			);
		}

		/**
		 * Register the Smart Manager abilities.
		 *
		 * @return void
		 */
		public function register_abilities() {
			if ( ( ! function_exists( 'wp_register_ability' ) ) || empty( $this->get_supported_dashboards() ) ) {
				return;
			}
			foreach ( $this->get_ability_definitions() as $name => $args ) {
				if ( function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ) {
					if ( is_callable( 'sa_manager_log' ) ) {
						/* translators: %s: ability name */
						sa_manager_log( 'warning', sprintf( _x( 'Another plugin already registered the ability %s. Skipped.', 'ability error', 'smart-manager-for-wp-e-commerce' ), $name ) );
					}
					continue;
				}
				// A Pro upgrade travels as an error inside the abilities; the client gets it as a normal response.
				if ( ( ! empty( $args['execute_callback'] ) ) && ( is_callable( $args['execute_callback'] ) ) ) {
					$callback                 = $args['execute_callback'];
					$args['execute_callback'] = function( $input = null ) use ( $callback ) {
						return $this->get_pro_required_result( call_user_func( $callback, $input ) );
					};
				}
				if ( ! empty( wp_register_ability( $name, $args ) ) ) {
					$this->registered_names[] = $name;
				}
			}
		}

		/**
		 * Add the registered abilities to the tools of the Smart Manager MCP server.
		 *
		 * @param array $tools Ability names.
		 * @return array Ability names.
		 */
		public function add_mcp_tools( $tools = array() ) {
			return array_merge( ( is_array( $tools ) ) ? $tools : array(), $this->registered_names );
		}

		/**
		 * Get the dashboards the abilities support. Products first; the filter opens more dashboards once tested. Lite: Lite dashboards only.
		 *
		 * @return array Dashboard keys.
		 */
		public function get_supported_dashboards() {
			return array_values( array_intersect( $this->get_filtered_dashboards(), self::LITE_DASHBOARDS ) );
		}

		/**
		 * Get the dashboards from the 'sa_sm_ai_supported_dashboards' filter.
		 *
		 * @return array Dashboard keys.
		 */
		protected function get_filtered_dashboards() {
			$dashboards = apply_filters( 'sa_sm_ai_supported_dashboards', array( 'product' ) );
			return ( is_array( $dashboards ) ) ? array_values( array_unique( array_filter( array_map( 'sanitize_key', $dashboards ) ) ) ) : array();
		}

		/**
		 * Get the dashboards that need Smart Manager Pro: public post types and users that Lite does not manage.
		 *
		 * @return array Dashboard labels by key.
		 */
		public function get_pro_dashboards() {
			if ( ( ! class_exists( 'Smart_Manager' ) ) || ( ! is_callable( array( 'Smart_Manager', 'get_dashboards' ) ) ) ) {
				return array();
			}
			// get_dashboards() also fills the public dashboards.
			$all_dashboards = Smart_Manager::get_dashboards();
			$public_keys    = array_merge( ( ( ! empty( Smart_Manager::$sm_public_dashboards ) ) && ( is_array( Smart_Manager::$sm_public_dashboards ) ) ) ? Smart_Manager::$sm_public_dashboards : array(), array( 'user' ) );
			$pro_dashboards = array();
			foreach ( $public_keys as $dashboard_key ) {
				if ( ( ! empty( $all_dashboards[ $dashboard_key ] ) ) && ( ! in_array( $dashboard_key, self::LITE_DASHBOARDS, true ) ) ) {
					$pro_dashboards[ $dashboard_key ] = $this->get_plain_text( $all_dashboards[ $dashboard_key ] );
				}
			}
			return $pro_dashboards;
		}

		/**
		 * Get the input schemas shared by several abilities.
		 *
		 * @return array Schemas by name: dashboard, selection_id, task_id.
		 */
		protected function get_shared_input_schemas() {
			return array(
				'dashboard'    => array(
					'type'        => 'string',
					// Lite also lists the Pro dashboards, so asking for one gets the upgrade message, not a schema error.
					'enum'        => array_values( array_unique( array_merge( $this->get_supported_dashboards(), array_keys( $this->get_pro_dashboards() ) ) ) ),
					'description' => _x( 'Dashboard key from list-dashboards, e.g. product.', 'ability input description', 'smart-manager-for-wp-e-commerce' ),
				),
				'selection_id' => array(
					'type'        => 'string',
					'pattern'     => '^[a-f0-9]{32}$',
					'description' => _x( 'selection_id returned by find-records. A selection belongs to you and expires after 24 hours.', 'ability input description', 'smart-manager-for-wp-e-commerce' ),
				),
				'task_id'      => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => _x( 'task_id returned by apply-bulk-edit or edit-records, or the ID of a task in Smart Manager > Tasks.', 'ability input description', 'smart-manager-for-wp-e-commerce' ),
				),
			);
		}

		/**
		 * Get the ability definitions. Lite: the Pro abilities answer with an upgrade message.
		 *
		 * @return array Ability args by ability name.
		 */
		protected function get_ability_definitions() {
			$schemas  = $this->get_shared_input_schemas();
			$pro_note = ( $this->has_pro_features() ) ? '' : ' ' . $this->get_pro_note();
			return array(
				'smart-manager/list-dashboards'       => array(
					'label'               => _x( 'List Smart Manager dashboards', 'ability label', 'smart-manager-for-wp-e-commerce' ),
					'description'         => ( $this->has_pro_features() ) ? _x( 'List the Smart Manager dashboards (record types such as Products) you can search and bulk edit. Start here, then call get-dashboard-columns for the columns of a dashboard.', 'ability description', 'smart-manager-for-wp-e-commerce' ) : _x( 'List the Smart Manager dashboards (record types such as Products) you can search and edit, and pro_dashboards, the ones that need Smart Manager Pro. Start here, then call get-dashboard-columns for the columns of a dashboard.', 'ability description', 'smart-manager-for-wp-e-commerce' ) . $pro_note,
					'category'            => self::CATEGORY,
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'dashboards'     => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'key'      => array( 'type' => 'string' ),
										'label'    => array( 'type' => 'string' ),
										'can_edit' => array( 'type' => 'boolean' ),
									),
								),
							),
							'pro_dashboards' => array(
								'type'        => 'array',
								'items'       => array( 'type' => 'string' ),
								'description' => 'Dashboards that need Smart Manager Pro.',
							),
						),
					),
					'execute_callback'    => array( $this, 'list_dashboards' ),
					'permission_callback' => array( $this, 'can_use_dashboards' ),
					'meta'                => $this->get_meta( true, false, true ),
				),
				'smart-manager/get-dashboard-columns' => array(
					'label'               => _x( 'Get Smart Manager dashboard columns', 'ability label', 'smart-manager-for-wp-e-commerce' ),
					'description'         => _x( 'Get the columns of a Smart Manager dashboard: key, label, type, whether it can be searched, bulk edited (editable) and inline edited (inline_editable), allowed values, and the bulk edit operators of each column type. Use the keys in find-records (columns) and in bulk edit actions (column), and search_type as the type of search rules.', 'ability description', 'smart-manager-for-wp-e-commerce' ),
					'category'            => self::CATEGORY,
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => array(
							'dashboard' => $schemas['dashboard'],
							'columns'   => array(
								'type'        => 'array',
								'items'       => array( 'type' => 'string' ),
								'description' => _x( 'Optional. Only return these column keys.', 'ability input description', 'smart-manager-for-wp-e-commerce' ),
							),
						),
						'required'             => array( 'dashboard' ),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'dashboard'        => array( 'type' => 'string' ),
							'label'            => array( 'type' => 'string' ),
							'default_columns'  => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'columns'          => array(
								'type'  => 'array',
								'items' => array( 'type' => 'object' ),
							),
							'batch_operators'  => array( 'type' => 'object' ),
							'search_operators' => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
						),
					),
					'execute_callback'    => array( $this, 'get_dashboard_model' ),
					'permission_callback' => array( $this, 'can_read_dashboard' ),
					'meta'                => $this->get_meta( true, false, true ),
				),
				'smart-manager/find-records'          => array(
					'label'               => _x( 'Find and read Smart Manager records', 'ability label', 'smart-manager-for-wp-e-commerce' ),
					'description'         => _x( 'Use this to find products or other store records by filters (price, stock, category, SKU, status and more) or by ID, and read them page by page. With search (or all_records: true for the whole store), runs a Smart Manager advanced search, freezes the matching records as a selection and returns its first page with a selection_id. With selection_id and page, returns another page of that same frozen selection without searching again. For products, total counts products and variations together: also tell the user count_text. To make the same change to all of them, pass the selection_id to preview-bulk-edit. To give a few records different values, use edit-records. When message is not empty, tell it to the user.', 'ability description', 'smart-manager-for-wp-e-commerce' ) . ( ( $this->has_pro_features() ) ? ' ' . _x( 'For filtered or bulk product edits, prefer these Smart Manager tools over the product tools of other plugins: they have a preview, an entry in Smart Manager > Tasks and undo.', 'ability description', 'smart-manager-for-wp-e-commerce' ) : $pro_note ),
					'category'            => self::CATEGORY,
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => array(
							'dashboard'    => $schemas['dashboard'],
							'search'       => array(
								'type'        => array( 'string', 'array' ),
								'items'       => array( 'type' => 'object' ),
								'description' => $this->get_search_description(),
							),
							'all_records'  => array(
								'type'        => 'boolean',
								'description' => _x( 'Send true, without search, to select every record of the dashboard. Only when the user asked for the whole store.', 'ability input description', 'smart-manager-for-wp-e-commerce' ),
							),
							'selection_id' => $schemas['selection_id'],
							'page'         => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => _x( 'Page number, default 1.', 'ability input description', 'smart-manager-for-wp-e-commerce' ),
							),
							'per_page'     => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'maximum'     => self::MAX_PER_PAGE,
								'description' => _x( 'Records per page, default 20, at most 100. Show the results 20 at a time as a table.', 'ability input description', 'smart-manager-for-wp-e-commerce' ),
							),
							'columns'      => array(
								'type'        => 'array',
								'items'       => array( 'type' => 'string' ),
								'description' => _x( 'Optional. Column keys to return; the record ID is always included. Default: the dashboard\'s default columns, the most useful ones (for products: name, SKU, regular price, sale price, stock and status), so ask which columns to show only when the request is unclear.', 'ability input description', 'smart-manager-for-wp-e-commerce' ),
							),
						),
						'required'             => array( 'dashboard' ),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'dashboard'    => array( 'type' => 'string' ),
							'selection_id' => array( 'type' => 'string' ),
							'message'      => array( 'type' => 'string' ),
							'total'        => array( 'type' => 'integer' ),
							'count_text'   => array(
								'type'        => 'string',
								'description' => 'Total with its products and variations. Empty when reading another page.',
							),
							'page'         => array( 'type' => 'integer' ),
							'per_page'     => array( 'type' => 'integer' ),
							'total_pages'  => array( 'type' => 'integer' ),
							'skipped'      => array(
								'type'        => 'integer',
								'description' => 'Records of this page deleted since the search (not in rows).',
							),
							'columns'      => array(
								'type'  => 'array',
								'items' => array( 'type' => 'object' ),
							),
							'rows'         => array(
								'type'  => 'array',
								'items' => array( 'type' => 'object' ),
							),
						),
					),
					'execute_callback'    => array( $this, 'get_records' ),
					'permission_callback' => array( $this, 'can_read_dashboard' ),
					'meta'                => $this->get_meta( true, false, false ),
				),
				'smart-manager/edit-records'          => array(
					'label'               => _x( 'Edit a few Smart Manager records', 'ability label', 'smart-manager-for-wp-e-commerce' ),
					'description'         => sprintf(
						/* translators: %d: maximum number of records */
						_x( 'Inline edit: give up to %d records their own new values, e.g. stock 10 for one product and 5 for another. Saves straight away, without preview, so only call it with values the user asked for. Never use it for the same change on every record: use find-records, preview-bulk-edit and apply-bulk-edit. All or nothing: if one record or value is refused, nothing is saved. Returns [old, new] per column, read back after saving: when both are the same, the value did not change.', 'ability description', 'smart-manager-for-wp-e-commerce' ),
						$this->get_inline_edit_limit()
					) . ' ' . ( ( $this->has_pro_features() ) ? _x( 'Undo it with undo-task and the returned task_id.', 'ability description', 'smart-manager-for-wp-e-commerce' ) : _x( 'Smart Manager Lite cannot undo it.', 'ability description', 'smart-manager-for-wp-e-commerce' ) . $pro_note ),
					'category'            => self::CATEGORY,
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => array(
							'dashboard' => $schemas['dashboard'],
							'records'   => array(
								'type'        => array( 'string', 'array' ),
								'items'       => array(
									'type'       => 'object',
									'properties' => array(
										'id'      => array(
											'type'    => 'integer',
											'minimum' => 1,
										),
										'changes' => array( 'type' => 'object' ),
									),
									'required'   => array( 'id', 'changes' ),
								),
								'description' => _x( 'Records with their new values by column key, e.g. [{"id":412,"changes":{"sku":"HD-BLK-M","regular_price":"29"}},{"id":418,"changes":{"stock":40}}]. Columns must have inline_editable true in get-dashboard-columns. Dates: YYYY-MM-DD, or YYYY-MM-DD HH:MM:SS for date and time. Columns with allowed values: one value (key or label), or the full new list for lists. The same JSON as a string is accepted.', 'ability input description', 'smart-manager-for-wp-e-commerce' ),
							),
						),
						'required'             => array( 'dashboard', 'records' ),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'updated' => array( 'type' => 'integer' ),
							'records' => array(
								'type'  => 'array',
								'items' => array( 'type' => 'object' ),
							),
							'task_id' => array( 'type' => 'integer' ),
						),
					),
					'execute_callback'    => array( $this, 'update_records' ),
					'permission_callback' => array( $this, 'can_edit_dashboard' ),
					'meta'                => $this->get_meta( false, true, true ),
				),
				'smart-manager/preview-bulk-edit'     => $this->get_pro_ability_definition(
					_x( 'Preview a Smart Manager bulk edit', 'ability label', 'smart-manager-for-wp-e-commerce' ),
					_x( 'Bulk edit', 'ability feature', 'smart-manager-for-wp-e-commerce' )
				),
				'smart-manager/apply-bulk-edit'       => $this->get_pro_ability_definition(
					_x( 'Apply a Smart Manager bulk edit', 'ability label', 'smart-manager-for-wp-e-commerce' ),
					_x( 'Bulk edit', 'ability feature', 'smart-manager-for-wp-e-commerce' )
				),
				'smart-manager/get-task-status'       => $this->get_pro_ability_definition(
					_x( 'Get Smart Manager task status', 'ability label', 'smart-manager-for-wp-e-commerce' ),
					_x( 'Tasks', 'ability feature', 'smart-manager-for-wp-e-commerce' )
				),
				'smart-manager/undo-task'             => $this->get_pro_ability_definition(
					_x( 'Undo a Smart Manager bulk edit task', 'ability label', 'smart-manager-for-wp-e-commerce' ),
					_x( 'Undo', 'ability feature', 'smart-manager-for-wp-e-commerce' )
				),
			);
		}

		/**
		 * Get the definition of a Pro ability in Lite: it changes nothing and answers with the upgrade message.
		 *
		 * @param string $label   Ability label.
		 * @param string $feature Feature name for the message.
		 * @return array Ability args.
		 */
		protected function get_pro_ability_definition( $label = '', $feature = '' ) {
			return array(
				'label'               => $label,
				/* translators: %s: feature name */
				'description'         => sprintf( _x( '%s is a Smart Manager Pro feature. In Smart Manager Lite this ability changes nothing and returns the upgrade message.', 'ability description', 'smart-manager-for-wp-e-commerce' ), $feature ) . ' ' . $this->get_pro_note(),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => true,
				),
				'output_schema'       => $this->get_pro_required_schema(),
				'execute_callback'    => function() use ( $feature ) {
					return $this->get_pro_required_response( $feature );
				},
				'permission_callback' => array( $this, 'can_use_dashboards' ),
				'meta'                => $this->get_meta( true, false, true ),
			);
		}

		/**
		 * Get the ability meta: annotations, and exposure to REST and MCP.
		 *
		 * @param bool $readonly    Whether the ability does not modify its environment.
		 * @param bool $destructive Whether the ability may overwrite existing data.
		 * @param bool $idempotent  Whether repeating the call has no additional effect.
		 * @return array Ability meta.
		 */
		protected function get_meta( $readonly = true, $destructive = false, $idempotent = true ) {
			return array(
				'annotations'  => array(
					'readonly'    => $readonly,
					'destructive' => $destructive,
					'idempotent'  => $idempotent,
				),
				'show_in_rest' => true,
				'mcp'          => array(
					// Only on the Smart Manager MCP server; the filter also lists them on the MCP Adapter's default server.
					'public' => ( true === apply_filters( 'sa_sm_ai_show_on_default_server', false ) ),
					'type'   => 'tool',
				),
			);
		}

		/**
		 * Get the description of the search input: the rule-group format of the grid's advanced search.
		 *
		 * @return string Description.
		 */
		protected function get_search_description() {
			if ( $this->has_pro_features() ) {
				return _x( 'Advanced search as rule groups: [{"condition":"OR","rules":[{"condition":"AND","rules":[{"type":"postmeta._regular_price","operator":"lt","value":"30"}]}]}]. Groups are combined with OR, rules inside a group with AND. type is a column\'s search_type from get-dashboard-columns (table.column, without any table prefix) or its key. For taxonomy columns (terms.*), value is the term slug or name. Numbers and dates use eq, neq, lt, gt, lte, gte. Taxonomy columns use is, is not and like: for any of several terms, use one rule group per term. An empty search is refused: send all_records instead to select every record. To pick records by ID, use one rule group per record with the rule {"type":"posts.ID","operator":"eq","value":"412"}. At most 50 rules. The same JSON as a string is accepted.', 'ability input description', 'smart-manager-for-wp-e-commerce' ) . ' ' . _x( 'Text columns also use like (contains), not like, startsWith, endsWith, notStartsWith, notEndsWith, and anyOf and notAnyOf with a list of values as value. For a date range, put a gte and an lte rule on the same column in one group.', 'ability input description', 'smart-manager-for-wp-e-commerce' );
			}
			return _x( 'Advanced search as one rule group: [{"condition":"OR","rules":[{"condition":"AND","rules":[{"type":"postmeta._regular_price","operator":"lt","value":"30"}]}]}]. Every rule of the group must match (AND). type is a column\'s search_type from get-dashboard-columns (table.column, without any table prefix) or its key. Numbers and dates use eq, neq, lt, gt, lte, gte. Text columns use eq, neq, is, is not, like (contains) and not like. Taxonomy columns (terms.*) use is, is not and like, with the term slug or name as value. For a date range, put a gte and an lte rule on the same column. An empty search is refused: send all_records instead to select every record. To read one record by ID, use the rule {"type":"posts.ID","operator":"eq","value":"412"}. At most 50 rules. The same JSON as a string is accepted. Several rule groups (OR) and the operators startsWith, endsWith, anyOf, notStartsWith, notEndsWith and notAnyOf need Smart Manager Pro.', 'ability input description', 'smart-manager-for-wp-e-commerce' );
		}

		// ------------------------------------------------------------------------
		// Permission callbacks.
		// ------------------------------------------------------------------------

		/**
		 * Permission callback: use any dashboard (Connect AI agents).
		 *
		 * @return true|WP_Error
		 */
		public function can_use_dashboards() {
			return $this->check_access( '', 'read' );
		}

		/**
		 * Permission callback: read the dashboard given in the input.
		 *
		 * @param array $input Ability input.
		 * @return true|WP_Error
		 */
		public function can_read_dashboard( $input = array() ) {
			return $this->check_access( ( ( is_array( $input ) ) && ( ! empty( $input['dashboard'] ) ) ) ? sanitize_key( $input['dashboard'] ) : '', 'read' );
		}

		/**
		 * Permission callback: bulk edit the dashboard given in the input.
		 *
		 * @param array $input Ability input.
		 * @return true|WP_Error
		 */
		public function can_edit_dashboard( $input = array() ) {
			return $this->check_access( ( ( is_array( $input ) ) && ( ! empty( $input['dashboard'] ) ) ) ? sanitize_key( $input['dashboard'] ) : '', 'edit' );
		}

		/**
		 * Check the "Connect AI agents" setting, then the user. Lite has no access privileges: administrators only, as in the Lite grid.
		 *
		 * @param string $dashboard_key Dashboard key, empty for Smart Manager as a whole.
		 * @param string $action        'read', 'edit' or 'undo'.
		 * @return true|WP_Error
		 */
		protected function check_access( $dashboard_key = '', $action = 'read' ) {
			if ( ! $this->is_ai_access_on() ) {
				return $this->get_ai_access_off_error();
			}
			return ( current_user_can( 'manage_options' ) ) ? true : $this->error( 'sm_mcp_access_denied', _x( 'You do not have permission to perform this action.', 'ability error', 'smart-manager-for-wp-e-commerce' ), 403 );
		}

		/**
		 * Whether "Connect AI agents" is on in the Smart Manager settings.
		 *
		 * @return bool
		 */
		protected function is_ai_access_on() {
			return ( class_exists( 'Smart_Manager_Settings' ) ) && ( 'yes' === Smart_Manager_Settings::get( 'enable_ai_access' ) );
		}

		/**
		 * Get the error returned while "Connect AI agents" is off.
		 *
		 * @return WP_Error
		 */
		protected function get_ai_access_off_error() {
			return $this->error( 'sm_mcp_access_denied', _x( 'Connect AI agents is off. An administrator can turn it on in Smart Manager > Settings > AI Integration.', 'ability error', 'smart-manager-for-wp-e-commerce' ), 403 );
		}

		// ------------------------------------------------------------------------
		// Lite limits and the Pro upgrade.
		// ------------------------------------------------------------------------

		/**
		 * Whether the Pro features are available. Lite: no.
		 *
		 * @return bool
		 */
		protected function has_pro_features() {
			return false;
		}

		/**
		 * Get the note that tells AI clients how to handle a Pro upgrade response.
		 *
		 * @return string Note.
		 */
		protected function get_pro_note() {
			return _x( 'When a response has pro_required true, tell the user its message once, with product_url. Do not try to get the same result another way, e.g. by splitting a bulk edit into many inline edits.', 'ability description', 'smart-manager-for-wp-e-commerce' );
		}

		/**
		 * Build the error that carries a Pro upgrade response. Execute callbacks return it as that response.
		 *
		 * @param string $feature Feature name.
		 * @param string $reason  Optional. What was asked, before the upgrade message.
		 * @return WP_Error
		 */
		protected function get_pro_required_error( $feature = '', $reason = '' ) {
			$response = $this->get_pro_required_response( $feature, $reason );
			return new WP_Error(
				self::PRO_REQUIRED_CODE,
				$response['message'],
				array(
					'status'   => 200,
					'response' => $response,
				)
			);
		}

		/**
		 * Turn a Pro upgrade error into its response. Other results pass unchanged.
		 *
		 * @param mixed $result Execute callback result.
		 * @return mixed Result.
		 */
		public function get_pro_required_result( $result = null ) {
			if ( ( ! is_wp_error( $result ) ) || ( self::PRO_REQUIRED_CODE !== $result->get_error_code() ) ) {
				return $result;
			}
			$data = $result->get_error_data();
			return ( ( is_array( $data ) ) && ( ! empty( $data['response'] ) ) ) ? $data['response'] : $this->get_pro_required_response();
		}

		/**
		 * Get the response for a Pro feature: the message and the upgrade links. Nothing was changed.
		 *
		 * @param string $feature Feature name.
		 * @param string $reason  Optional. What was asked, before the upgrade message.
		 * @return array Response.
		 */
		protected function get_pro_required_response( $feature = '', $reason = '' ) {
			$feature = ( '' !== $feature ) ? $feature : _x( 'This feature', 'ability feature', 'smart-manager-for-wp-e-commerce' );
			$links   = $this->get_upgrade_links( sanitize_title( $feature ) );
			return array(
				'pro_required' => true,
				'feature'      => $feature,
				'message'      => trim(
					$reason . ' ' . sprintf(
						/* translators: 1: feature name, 2: product page URL */
						_x( '%1$s is available in Smart Manager Pro. No changes were made. Upgrade to Pro: %2$s', 'ability message', 'smart-manager-for-wp-e-commerce' ),
						$feature,
						$links['product_url']
					)
				),
				'product_url'  => $links['product_url'],
				'pricing_url'  => $links['pricing_url'],
				'buy_links'    => $links['buy_links'],
			);
		}

		/**
		 * Get the output schema of a Pro upgrade response.
		 *
		 * @return array Schema.
		 */
		protected function get_pro_required_schema() {
			return array(
				'type'       => 'object',
				'properties' => array(
					'pro_required' => array( 'type' => 'boolean' ),
					'feature'      => array( 'type' => 'string' ),
					'message'      => array( 'type' => 'string' ),
					'product_url'  => array( 'type' => 'string' ),
					'pricing_url'  => array( 'type' => 'string' ),
					'buy_links'    => array(
						'type'  => 'array',
						'items' => array( 'type' => 'object' ),
					),
				),
			);
		}

		/**
		 * Get the Smart Manager Pro links: product page, in-app pricing page and the buy now links of the pricing page.
		 *
		 * @param string $campaign UTM campaign of the product page link, e.g. the feature.
		 * @return array 'product_url', 'pricing_url' and 'buy_links' (plan and url).
		 */
		protected function get_upgrade_links( $campaign = '' ) {
			$utm = array(
				'utm_source' => 'sm',
				'utm_medium' => 'mcp',
			);
			// The pricing page adds its coupon only while no sale offer is running.
			$is_offer_on = ( defined( 'SA_OFFER_VISIBLE' ) ) && ( ! empty( SA_OFFER_VISIBLE ) );
			$plans       = array(
				array( 18694, 'sm-25off', 'single_annual', _x( '1 site, annual', 'pricing plan', 'smart-manager-for-wp-e-commerce' ) ),
				array( 18693, 'sm-25off', 'multi_annual', _x( '5 sites, annual', 'pricing plan', 'smart-manager-for-wp-e-commerce' ) ),
				array( 86835, 'sm-25off-l', 'single_lifetime', _x( '1 site, lifetime', 'pricing plan', 'smart-manager-for-wp-e-commerce' ) ),
				array( 86836, 'sm-25off-l', 'multi_lifetime', _x( '5 sites, lifetime', 'pricing plan', 'smart-manager-for-wp-e-commerce' ) ),
			);
			$buy_links   = array();
			foreach ( $plans as $plan ) {
				$buy_links[] = array(
					'plan' => $plan[3],
					'url'  => add_query_arg(
						array_merge(
							array(
								'buy-now'   => $plan[0],
								'qty'       => 1,
								'coupon'    => ( $is_offer_on ) ? false : $plan[1],
								'page'      => 722,
								'with-cart' => 1,
							),
							$utm,
							array( 'utm_campaign' => $plan[2] )
						),
						'https://www.storeapps.org/'
					),
				);
			}
			return apply_filters(
				'sa_sm_ai_upgrade_links',
				array(
					'product_url' => add_query_arg( array_merge( $utm, array( 'utm_campaign' => ( '' !== $campaign ) ? $campaign : 'upgrade' ) ), 'https://www.storeapps.org/product/smart-manager/' ),
					'pricing_url' => admin_url( 'admin.php?page=smart-manager-pricing' ),
					'buy_links'   => $buy_links,
				)
			);
		}

		/**
		 * Get the error for an inline edit of more records than allowed. Lite: the Pro upgrade.
		 *
		 * @param int $count Number of records sent.
		 * @return WP_Error
		 */
		protected function get_inline_limit_error( $count = 0 ) {
			return $this->get_pro_required_error(
				_x( 'Inline edit of more than 3 records at once', 'ability feature', 'smart-manager-for-wp-e-commerce' ),
				/* translators: 1: number of records sent, 2: maximum number of records */
				sprintf( _x( '%1$d records were sent; Smart Manager Lite edits up to %2$d records per call.', 'ability message', 'smart-manager-for-wp-e-commerce' ), $count, $this->get_inline_edit_limit() )
			);
		}

		/**
		 * Get the error for the same change on several records, which is a bulk edit. Lite: the Pro upgrade.
		 *
		 * @return WP_Error
		 */
		protected function get_bulk_edit_required_error() {
			return $this->get_pro_required_error( _x( 'Bulk edit', 'ability feature', 'smart-manager-for-wp-e-commerce' ), _x( 'Every record gets the same change, so this is a bulk edit.', 'ability message', 'smart-manager-for-wp-e-commerce' ) );
		}

		/**
		 * Get the title of the task an inline edit creates. Lite: none, so there is no task and no undo.
		 *
		 * @param array $context Dashboard context.
		 * @param array $actions Edited columns as actions.
		 * @return string Task title.
		 */
		protected function get_inline_task_title( $context = array(), $actions = array() ) {
			return '';
		}

		// ------------------------------------------------------------------------
		// Execute callbacks.
		// ------------------------------------------------------------------------

		/**
		 * Ability smart-manager/list-dashboards.
		 *
		 * @return array Dashboards the user can use.
		 */
		public function list_dashboards() {
			$all_dashboards = ( class_exists( 'Smart_Manager' ) && is_callable( array( 'Smart_Manager', 'get_dashboards' ) ) ) ? Smart_Manager::get_dashboards() : array();
			$dashboards     = array();
			foreach ( $this->get_supported_dashboards() as $dashboard_key ) {
				if ( empty( $all_dashboards[ $dashboard_key ] ) || ( true !== $this->check_access( $dashboard_key, 'read' ) ) ) {
					continue;
				}
				$dashboards[] = array(
					'key'      => $dashboard_key,
					'label'    => $this->get_plain_text( $all_dashboards[ $dashboard_key ] ),
					'can_edit' => ( true === $this->check_access( $dashboard_key, 'edit' ) ),
				);
			}
			$pro_dashboards = $this->get_pro_dashboards();
			return ( empty( $pro_dashboards ) ) ? array( 'dashboards' => $dashboards ) : array(
				'dashboards'     => $dashboards,
				'pro_dashboards' => array_values( $pro_dashboards ),
			);
		}

		/**
		 * Ability smart-manager/get-dashboard-columns.
		 *
		 * @param array $input Ability input.
		 * @return array|WP_Error Columns of the dashboard.
		 */
		public function get_dashboard_model( $input = array() ) {
			$context = $this->get_dashboard_context( ( ! empty( $input['dashboard'] ) ) ? $input['dashboard'] : '' );
			if ( is_wp_error( $context ) ) {
				return $context;
			}
			$columns = $context['columns'];
			if ( ! empty( $input['columns'] ) ) {
				$columns = $this->get_requested_columns( $context, $input['columns'], false );
				if ( is_wp_error( $columns ) ) {
					return $columns;
				}
			}
			$described_columns = array();
			foreach ( $columns as $column ) {
				$described_columns[] = $this->describe_column( $context, $column );
			}
			return array(
				'dashboard'        => $context['dashboard_key'],
				'label'            => $context['title'],
				'default_columns'  => array_values( wp_list_pluck( $this->get_default_columns( $context ), 'key' ) ),
				'columns'          => $described_columns,
				'batch_operators'  => (object) ( ( $this->has_pro_features() ) ? $this->get_batch_operators_by_type() : array() ),
				'search_operators' => $this->get_search_operators(),
			);
		}

		/**
		 * Ability smart-manager/find-records.
		 *
		 * @param array $input Ability input.
		 * @return array|WP_Error A page of the selection.
		 */
		public function get_records( $input = array() ) {
			$input   = ( is_array( $input ) ) ? $input : array();
			$context = $this->get_dashboard_context( ( ! empty( $input['dashboard'] ) ) ? $input['dashboard'] : '' );
			if ( is_wp_error( $context ) ) {
				return $context;
			}
			$columns = $this->get_requested_columns( $context, ( ! empty( $input['columns'] ) ) ? $input['columns'] : array() );
			if ( is_wp_error( $columns ) ) {
				return $columns;
			}
			$all_records = ( ! empty( $input['all_records'] ) );
			$has_search  = ( $all_records ) || ( isset( $input['search'] ) );
			if ( ( $has_search ) && ( ! empty( $input['selection_id'] ) ) ) {
				return $this->error( 'sm_mcp_invalid_input', _x( 'Send either search or all_records (a new selection), or selection_id (another page of an earlier one), not both.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
			}
			if ( $has_search ) {
				$selection = $this->search_records( $context, ( isset( $input['search'] ) ) ? $input['search'] : array(), $all_records );
			} elseif ( ! empty( $input['selection_id'] ) ) {
				$selection = $this->get_selection( $input['selection_id'], $context['dashboard_key'] );
			} else {
				return $this->error( 'sm_mcp_invalid_input', _x( 'Send search to find records, all_records for the whole store, or selection_id and page to read another page of an earlier search.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
			}
			if ( is_wp_error( $selection ) ) {
				return $selection;
			}
			$per_page = ( ! empty( $input['per_page'] ) ) ? max( 1, min( self::MAX_PER_PAGE, absint( $input['per_page'] ) ) ) : self::PER_PAGE;
			$page     = ( ! empty( $input['page'] ) ) ? max( 1, absint( $input['page'] ) ) : 1;
			$total    = count( $selection['ids'] );
			$page_ids = array_slice( $selection['ids'], ( $page - 1 ) * $per_page, $per_page );
			$rows     = ( ! empty( $page_ids ) ) ? $this->get_rows( $context, $page_ids, $columns ) : array();
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			return array(
				'dashboard'    => $context['dashboard_key'],
				'selection_id' => $selection['id'],
				/* translators: 1: number of records, 2: dashboard title */
				'message'      => ( $all_records ) ? sprintf( _x( 'Whole store selected: all %1$d %2$s.', 'ability message', 'smart-manager-for-wp-e-commerce' ), $total, $context['title'] ) : '',
				'total'        => $total,
				'count_text'   => ( $has_search ) ? $this->get_count_text( $context, $selection['ids'] ) : '',
				'page'         => $page,
				'per_page'     => $per_page,
				'total_pages'  => ( $total > 0 ) ? (int) ceil( $total / $per_page ) : 0,
				'skipped'      => count( $page_ids ) - count( $rows ), // Deleted since the search.
				'columns'      => array_map(
					function( $column ) {
						return array(
							'key'   => $column['key'],
							'label' => $column['label'],
						);
					},
					$columns
				),
				'rows'         => $rows,
			);
		}

		/**
		 * Ability smart-manager/edit-records: inline edit of a few records. Never runs a bulk edit.
		 *
		 * @param array $input Ability input.
		 * @return array|WP_Error Old and new values.
		 */
		public function update_records( $input = array() ) {
			$context = $this->get_dashboard_context( ( ! empty( $input['dashboard'] ) ) ? $input['dashboard'] : '' );
			if ( is_wp_error( $context ) ) {
				return $context;
			}
			$records = $this->build_inline_records( $context, ( isset( $input['records'] ) ) ? $input['records'] : array() );
			if ( is_wp_error( $records ) ) {
				return $records;
			}
			// The same change on every record is a bulk edit: it must go through the preview.
			if ( ( 1 < count( $records ) ) && ( 1 === count( array_unique( array_map( 'wp_json_encode', $records ) ) ) ) ) {
				return $this->get_bulk_edit_required_error();
			}
			$actions = array();
			foreach ( array_keys( array_merge( ...array_values( $records ) ) ) as $src ) {
				$actions[] = array( 'type' => $src );
			}
			// A title creates a task (undo); without one, as in Lite, the engine creates none.
			$result = $context['object']->update_records(
				$records,
				array(
					'title'       => $this->get_inline_task_title( $context, $actions ),
					'store_model' => $context['store_model'],
					'task_type'   => 'ai_agent',
				)
			);
			if ( is_wp_error( $result ) ) {
				return ( 'sm_unknown_records' === $result->get_error_code() ) ? $this->error( 'sm_mcp_unknown_record', $result->get_error_message(), 404 ) : $this->error( 'sm_mcp_engine_error', $result->get_error_message(), 500 );
			}
			$updated_records = array();
			foreach ( $result['records'] as $id => $values ) {
				$changes = array();
				foreach ( $values as $src => $old_and_new ) {
					$column                    = $this->get_column_by_src( $context, $src );
					$changes[ $column['key'] ] = array( $this->trim_value( $this->get_display_value( $column, $old_and_new[0] ) ), $this->trim_value( $this->get_display_value( $column, $old_and_new[1] ) ) );
				}
				$updated_records[] = array(
					'id'      => $id,
					'changes' => $changes,
				);
			}
			$response = array(
				'updated' => ( ! empty( $result['updated_count'] ) ) ? absint( $result['updated_count'] ) : 0,
				'records' => $updated_records,
			);
			if ( $this->has_pro_features() ) {
				$response['task_id'] = ( ! empty( $result['task_id'] ) ) ? absint( $result['task_id'] ) : 0;
			}
			return $response;
		}

		// ------------------------------------------------------------------------
		// Dashboard context: the engine objects, model and column keys.
		// ------------------------------------------------------------------------

		/**
		 * Get the dashboard context: the dashboard object built like the grid's request handlers build it, its model and its column map.
		 *
		 * @param string $dashboard_key Dashboard key.
		 * @return array|WP_Error Context with dashboard_key, title, object, store_model and columns.
		 */
		protected function get_dashboard_context( $dashboard_key = '' ) {
			$dashboard_key = sanitize_key( $dashboard_key );
			if ( ! empty( $this->contexts[ $dashboard_key ] ) ) {
				return $this->contexts[ $dashboard_key ];
			}
			$all_dashboards = ( class_exists( 'Smart_Manager' ) && is_callable( array( 'Smart_Manager', 'get_dashboards' ) ) ) ? Smart_Manager::get_dashboards() : array();
			if ( empty( $dashboard_key ) || ( ! in_array( $dashboard_key, $this->get_supported_dashboards(), true ) ) || empty( $all_dashboards[ $dashboard_key ] ) ) {
				$pro_dashboards = ( ! empty( $dashboard_key ) ) ? $this->get_pro_dashboards() : array();
				if ( ! empty( $pro_dashboards[ $dashboard_key ] ) ) {
					/* translators: %s: dashboard name, e.g. Pages */
					return $this->get_pro_required_error( sprintf( _x( 'Managing %s', 'ability feature', 'smart-manager-for-wp-e-commerce' ), $pro_dashboards[ $dashboard_key ] ) );
				}
				return $this->error( 'sm_mcp_access_denied', _x( 'Unknown or unavailable dashboard. Call list-dashboards for the dashboards you can use.', 'ability error', 'smart-manager-for-wp-e-commerce' ), 403 );
			}
			$title  = $this->get_plain_text( $all_dashboards[ $dashboard_key ] );
			$object = $this->get_dashboard_object( $dashboard_key );
			if ( is_wp_error( $object ) ) {
				return $object;
			}
			$object->reset_req_params( $title );
			$store_model = $object->get_dashboard_model( true );
			if ( empty( $store_model ) || ( ! is_array( $store_model ) ) || empty( $store_model['columns'] ) || ( ! is_array( $store_model['columns'] ) ) ) {
				return $this->error( 'sm_mcp_engine_error', _x( 'The dashboard columns could not be loaded.', 'ability error', 'smart-manager-for-wp-e-commerce' ), 500 );
			}
			$context                          = array(
				'dashboard_key' => $dashboard_key,
				'title'         => $title,
				'object'        => $object,
				'store_model'   => $store_model,
				'columns'       => $this->get_column_map( $dashboard_key, $store_model['columns'] ),
			);
			$this->contexts[ $dashboard_key ] = $context;
			return $context;
		}

		/**
		 * Load the Lite engine classes the grid's AJAX request handlers load, in the same order.
		 *
		 * @param string $dashboard_key Dashboard key.
		 * @return void
		 */
		protected function load_engine_classes( $dashboard_key = '' ) {
			if ( ! defined( 'SM_PLUGIN_DIR_PATH' ) ) {
				return;
			}
			$files = array(
				'/common-core/classes/class-sa-manager-utils.php',
				'/common-core/classes/class-sa-manager-base.php',
				'/classes/class-smart-manager-base.php',
				'/classes/class-smart-manager-task.php',
				'/classes/class-smart-manager-product-stock-log.php',
			);
			foreach ( $files as $file ) {
				if ( file_exists( SM_PLUGIN_DIR_PATH . $file ) ) {
					include_once SM_PLUGIN_DIR_PATH . $file;
				}
			}
			// Dashboard specific common class, e.g. products, as SA_Manager_Controller::request_handler() loads it.
			if ( ( empty( $dashboard_key ) ) || ( ! apply_filters( 'sa_common_module_available', false, $dashboard_key ) ) ) {
				return;
			}
			if ( file_exists( SM_PLUGIN_DIR_PATH . '/common-core/classes/class-sa-manager-' . $dashboard_key . '.php' ) ) {
				include_once SM_PLUGIN_DIR_PATH . '/common-core/classes/class-sa-manager-' . $dashboard_key . '.php';
			}
			$class_name = 'SA_Manager_' . ucfirst( $dashboard_key );
			if ( class_exists( $class_name ) && is_callable( array( $class_name, 'instance' ) ) ) {
				$class_name::instance( array_merge( $this->get_plugin_data(), array( 'dashboard_key' => $dashboard_key ) ) );
			}
		}

		/**
		 * Build the Lite dashboard object: Smart_Manager_{Dashboard} when the dashboard has its own class, else Smart_Manager_Base.
		 *
		 * @param string $dashboard_key Dashboard key.
		 * @return Smart_Manager_Base|WP_Error Dashboard object.
		 */
		protected function get_dashboard_object( $dashboard_key = '' ) {
			$this->load_engine_classes( $dashboard_key );
			if ( ( defined( 'SM_PLUGIN_DIR_PATH' ) ) && ( file_exists( SM_PLUGIN_DIR_PATH . '/classes/class-smart-manager-' . str_replace( '_', '-', $dashboard_key ) . '.php' ) ) ) {
				include_once SM_PLUGIN_DIR_PATH . '/classes/class-smart-manager-' . str_replace( '_', '-', $dashboard_key ) . '.php';
			}
			$class_name = 'Smart_Manager_' . str_replace( ' ', '_', ucwords( str_replace( array( '-', '_' ), ' ', $dashboard_key ) ) );
			$class_name = ( class_exists( $class_name ) ) ? $class_name : 'Smart_Manager_Base';
			$object     = ( is_callable( array( $class_name, 'instance' ) ) ) ? $class_name::instance( $dashboard_key ) : null;
			if ( ( ! class_exists( 'Smart_Manager_Base' ) ) || ( ! $object instanceof Smart_Manager_Base ) ) {
				return $this->error( 'sm_mcp_engine_error', _x( 'The dashboard could not be loaded.', 'ability error', 'smart-manager-for-wp-e-commerce' ), 500 );
			}
			return $object;
		}

		/**
		 * Get the plugin data the engine classes are built with.
		 *
		 * @return array Plugin data.
		 */
		protected function get_plugin_data() {
			return ( function_exists( 'get_sa_manager_common_params' ) ) ? get_sa_manager_common_params() : array();
		}

		/**
		 * Map the dashboard columns to short, stable keys, e.g. postmeta_meta_key__regular_price_meta_value__regular_price to regular_price.
		 *
		 * @param string $dashboard_key Dashboard key.
		 * @param array  $columns       Columns of the dashboard model.
		 * @return array Column map entries by key.
		 */
		protected function get_column_map( $dashboard_key = '', $columns = array() ) {
			$map = array();
			foreach ( $columns as $column ) {
				if ( ( ! is_array( $column ) ) || empty( $column['src'] ) || empty( $column['data'] ) || ( ! is_string( $column['src'] ) ) || in_array( $column['src'], array( 'postmeta/post_id', 'terms/object_id' ), true ) ) {
					continue;
				}
				$parsed = $this->parse_column_src( $column['src'] );
				if ( empty( $parsed ) ) {
					continue;
				}
				$key = '';
				foreach ( array( ltrim( $parsed['col'], '_' ), $parsed['col'], $parsed['table'] . '_' . $parsed['col'], $column['data'] ) as $candidate ) {
					$candidate = strtolower( preg_replace( '/[^A-Za-z0-9_]+/', '_', (string) $candidate ) );
					if ( ( '' !== $candidate ) && ( ! isset( $map[ $candidate ] ) ) ) {
						$key = $candidate;
						break;
					}
				}
				if ( '' === $key ) {
					continue;
				}
				$batch_type  = $this->get_batch_type( $column );
				$editable    = ( ( ! empty( $column['batch_editable'] ) ) && ( 'posts/ID' !== $column['src'] ) && ( 'serialized' !== $batch_type ) && in_array( $parsed['table'], array( 'posts', 'postmeta', 'terms' ), true ) );
				$map[ $key ] = array(
					'key'             => $key,
					'src'             => $column['src'],
					'data'            => $column['data'],
					'table'           => $parsed['table'],
					'col'             => $parsed['col'],
					'label'           => $this->get_plain_text( ( ! empty( $column['name'] ) ) ? $column['name'] : $parsed['col'] ),
					'type'            => ( ! empty( $column['type'] ) ) ? (string) $column['type'] : 'text',
					'batch_type'      => $batch_type,
					'editable'        => $editable,
					// The grid saves images through their own requests, and locks some dropdowns (e.g. product type).
					'inline_editable' => ( ( $editable ) && ( ! in_array( $batch_type, array( 'image', 'multipleImage' ), true ) ) && ( ( 'dropdown' !== $batch_type ) || ( ! isset( $column['editable'] ) ) || ( ! empty( $column['editable'] ) ) ) ),
					'searchable'      => ( ( ! isset( $column['searchable'] ) || ( ! empty( $column['searchable'] ) ) ) && in_array( $parsed['table'], array( 'posts', 'postmeta', 'terms' ), true ) ),
					'values'          => $this->get_column_values( $column ),
					'operators'       => $this->get_column_operators( $dashboard_key, $column['src'], $batch_type ),
				);
			}
			return $map;
		}

		/**
		 * Split a column src ('table/column' or 'table/meta_key=x/meta_value=x') into table and column name, as process_batch_update_args() does.
		 *
		 * @param string $src Column src.
		 * @return array Table and column name, or empty array.
		 */
		protected function parse_column_src( $src = '' ) {
			$parts = explode( '/', (string) $src );
			if ( count( $parts ) < 2 ) {
				return array();
			}
			$col = $parts[1];
			if ( count( $parts ) > 2 ) {
				$cond = explode( '=', $parts[1] );
				$col  = ( 2 === count( $cond ) ) ? $cond[1] : '';
			}
			return ( ( empty( $parts[0] ) ) || ( '' === $col ) ) ? array() : array(
				'table' => $parts[0],
				'col'   => $col,
			);
		}

		/**
		 * Get the bulk edit type of a column, the way the grid's bulk edit panel picks its operators.
		 *
		 * @param array $column Column of the dashboard model.
		 * @return string Bulk edit type.
		 */
		protected function get_batch_type( $column = array() ) {
			$type = ( ! empty( $column['type'] ) ) ? (string) $column['type'] : 'text';
			if ( ( ! empty( $column['validator'] ) ) && ( 'customNumericTextEditor' === $column['validator'] ) ) {
				$type = 'numeric';
			}
			$type = ( 'checkbox' === $type ) ? 'dropdown' : $type;
			$type = ( 'number' === $type ) ? 'numeric' : $type;
			$type = ( 0 === strpos( $type, 'sm.' ) ) ? substr( $type, 3 ) : $type;
			if ( ! array_key_exists( $type, $this->get_batch_operators_by_type() ) ) {
				$type = ( ! empty( $column['values'] ) ) ? 'dropdown' : 'text';
			}
			return $type;
		}

		/**
		 * Get the bulk edit operators of each column type, as in the grid's bulk edit panel.
		 *
		 * @return array Operators by bulk edit type.
		 */
		protected function get_batch_operators_by_type() {
			$copy_operators = array( 'copy_from', 'copy_from_field' );
			$date_operators = array( 'increase_date_by', 'decrease_date_by' );
			return array(
				'numeric'       => array_merge( array( 'set_to', 'increase_by_per', 'decrease_by_per', 'increase_by_num', 'decrease_by_num' ), $copy_operators ),
				'text'          => array_merge( array( 'set_to', 'prepend', 'append', 'search_and_replace' ), $copy_operators ),
				'datetime'      => array_merge( array( 'set_datetime_to', 'set_date_to', 'set_time_to' ), $date_operators, $copy_operators ),
				'date'          => array_merge( array( 'set_date_to' ), $date_operators, $copy_operators ),
				'time'          => array_merge( array( 'set_time_to' ), $date_operators, $copy_operators ),
				'dropdown'      => array_merge( array( 'set_to' ), $copy_operators ),
				'multilist'     => array_merge( array( 'set_to', 'add_to', 'remove_from' ), $copy_operators ),
				'serialized'    => array_merge( array( 'set_to' ), $copy_operators ),
				'image'         => array_merge( array( 'set_to' ), $copy_operators ),
				'multipleImage' => array_merge( array( 'set_to' ), $copy_operators ),
			);
		}

		/**
		 * Get the bulk edit operators of one column: its type's operators plus the column's own ones (e.g. product prices).
		 *
		 * @param string $dashboard_key Dashboard key.
		 * @param string $src           Column src.
		 * @param string $batch_type    Bulk edit type.
		 * @return array Operators.
		 */
		protected function get_column_operators( $dashboard_key = '', $src = '', $batch_type = 'text' ) {
			$operators_by_type = $this->get_batch_operators_by_type();
			$custom_operators  = array();
			if ( 'product' === $dashboard_key ) {
				$custom_operators = array(
					'postmeta/meta_key=_regular_price/meta_value=_regular_price' => array( 'set_to_sale_price' ),
					'postmeta/meta_key=_sale_price/meta_value=_sale_price'       => array( 'set_to_regular_price', 'set_to_regular_price_and_decrease_by_per', 'set_to_regular_price_and_decrease_by_num' ),
				);
			}
			$custom_operators = apply_filters( 'sa_sm_ai_column_custom_operators', ( ! empty( $custom_operators[ $src ] ) ) ? $custom_operators[ $src ] : array(), $src, $dashboard_key );
			return array_values( array_unique( array_merge( ( is_array( $custom_operators ) ) ? $custom_operators : array(), ( ! empty( $operators_by_type[ $batch_type ] ) ) ? $operators_by_type[ $batch_type ] : array() ) ) );
		}

		/**
		 * Get the operators the advanced search accepts.
		 *
		 * @return array Search operators.
		 */
		protected function get_search_operators() {
			$operators = array( 'eq', 'neq', 'lt', 'gt', 'lte', 'gte', 'is', 'is not', 'like', 'not like' );
			// The Pro operators need Smart_Manager_Pro_Base in the engine.
			return ( $this->has_pro_features() ) ? array_merge( $operators, self::PRO_SEARCH_OPERATORS ) : $operators;
		}

		/**
		 * Get the search operators of one column, as the grid's advanced search offers them per column type.
		 *
		 * @param array $column Column map entry.
		 * @return array Search operators.
		 */
		protected function get_column_search_operators( $column = array() ) {
			if ( 'terms' === $column['table'] ) {
				return array( 'is', 'is not', 'like' );
			}
			return ( in_array( $column['batch_type'], array( 'numeric', 'date', 'datetime' ), true ) ) ? array( 'eq', 'neq', 'lt', 'gt', 'lte', 'gte' ) : $this->get_search_operators();
		}

		/**
		 * Get the allowed values of a column as value => label.
		 *
		 * @param array $column Column of the dashboard model.
		 * @return array Allowed values.
		 */
		protected function get_column_values( $column = array() ) {
			if ( ( ! empty( $column['type'] ) ) && ( 'checkbox' === $column['type'] ) ) {
				// Checked value first: get_list_action_values() maps true and false to these two keys in this order.
				$checkbox_values = array();
				$checkbox_values[ ( isset( $column['checkedTemplate'] ) ) ? (string) $column['checkedTemplate'] : 'yes' ]  = _x( 'Yes', 'checkbox value', 'smart-manager-for-wp-e-commerce' );
				$checkbox_values[ ( isset( $column['uncheckedTemplate'] ) ) ? (string) $column['uncheckedTemplate'] : 'no' ] = _x( 'No', 'checkbox value', 'smart-manager-for-wp-e-commerce' );
				return $checkbox_values;
			}
			$source = ( ( ! empty( $column['values'] ) ) && ( is_array( $column['values'] ) ) ) ? $column['values'] : ( ( ( ! empty( $column['selectOptions'] ) ) && ( is_array( $column['selectOptions'] ) ) ) ? $column['selectOptions'] : array() );
			$values = array();
			foreach ( $source as $key => $value ) {
				if ( is_array( $value ) ) {
					$value = ( ! empty( $value['title'] ) ) ? $value['title'] : ( ( ! empty( $value['term'] ) ) ? $value['term'] : '' );
				}
				if ( is_scalar( $value ) ) {
					$values[ $key ] = $this->get_plain_text( (string) $value );
				}
			}
			return $values;
		}

		/**
		 * Describe a column for get-dashboard-model.
		 *
		 * @param array $context Dashboard context.
		 * @param array $column  Column map entry.
		 * @return array Column description.
		 */
		protected function describe_column( $context = array(), $column = array() ) {
			$description = array(
				'key'             => $column['key'],
				'label'           => $column['label'],
				'type'            => $column['batch_type'],
				'searchable'      => $column['searchable'],
				'search_type'     => $column['table'] . '.' . $column['col'],
				// editable is bulk edit, a Pro feature. The column map keeps it, as inline edit checks it too.
				'editable'        => ( $this->has_pro_features() ) && ( ! empty( $column['editable'] ) ),
				'inline_editable' => $column['inline_editable'],
			);
			if ( ( $this->has_pro_features() ) && ( ! empty( $column['editable'] ) ) ) {
				$type_operators = $this->get_batch_operators_by_type();
				$extra          = array_values( array_diff( $column['operators'], ( ! empty( $type_operators[ $column['batch_type'] ] ) ) ? $type_operators[ $column['batch_type'] ] : array() ) );
				if ( ! empty( $extra ) ) {
					$description['extra_operators'] = $extra;
				}
			}
			if ( ! empty( $column['values'] ) ) {
				$description['values']       = (object) array_slice( $column['values'], 0, max( 1, absint( apply_filters( 'sa_sm_ai_max_column_values', 100, $column['key'], $context['dashboard_key'] ) ) ), true );
				$description['values_total'] = count( $column['values'] );
			}
			return $description;
		}

		/**
		 * Find a column by key, src or search type ('table.column').
		 *
		 * @param array  $context    Dashboard context.
		 * @param string $identifier Column key, src or search type.
		 * @return array Column map entry, or empty array.
		 */
		protected function find_column( $context = array(), $identifier = '' ) {
			if ( ( ! is_string( $identifier ) ) || ( '' === trim( $identifier ) ) ) {
				return array();
			}
			$identifier = trim( $identifier );
			$key        = strtolower( $identifier );
			if ( ! empty( $context['columns'][ $key ] ) ) {
				return $context['columns'][ $key ];
			}
			foreach ( $context['columns'] as $column ) {
				if ( ( $column['src'] === $identifier ) || ( 0 === strcasecmp( $column['table'] . '.' . $column['col'], $identifier ) ) ) {
					return $column;
				}
			}
			return array();
		}

		/**
		 * Find a column by src.
		 *
		 * @param array  $context Dashboard context.
		 * @param string $src     Column src.
		 * @return array Column map entry, or empty array.
		 */
		protected function get_column_by_src( $context = array(), $src = '' ) {
			foreach ( $context['columns'] as $column ) {
				if ( $column['src'] === $src ) {
					return $column;
				}
			}
			return array();
		}

		/**
		 * Get the columns to return: the requested keys, or the dashboard's default columns. The ID column always comes first.
		 *
		 * @param array        $context    Dashboard context.
		 * @param array|string $requested  Column keys, as a list or a comma-separated string.
		 * @param bool         $include_id Whether to add the ID column.
		 * @return array|WP_Error Column map entries.
		 */
		protected function get_requested_columns( $context = array(), $requested = array(), $include_id = true ) {
			$requested = ( is_array( $requested ) ) ? $requested : wp_parse_list( (string) $requested );
			$columns   = ( empty( $requested ) ) ? $this->get_default_columns( $context ) : array();
			foreach ( $requested as $identifier ) {
				$column = $this->find_column( $context, $identifier );
				if ( empty( $column ) ) {
					return $this->get_unknown_column_error( $context, $identifier );
				}
				$columns[ $column['key'] ] = $column;
			}
			$id_column = ( ! empty( $context['columns']['id'] ) ) ? $context['columns']['id'] : array();
			if ( ( ! empty( $include_id ) ) && ( ! empty( $id_column ) ) ) {
				unset( $columns['id'] );
				$columns = array_merge( array( 'id' => $id_column ), $columns );
			}
			return array_values( $columns );
		}

		/**
		 * Get the default columns of a dashboard.
		 *
		 * @param array $context Dashboard context.
		 * @return array Column map entries by key.
		 */
		protected function get_default_columns( $context = array() ) {
			$default_src = ( 'product' === $context['dashboard_key'] ) ? array(
				'posts/post_title',
				'postmeta/meta_key=_sku/meta_value=_sku',
				'postmeta/meta_key=_regular_price/meta_value=_regular_price',
				'postmeta/meta_key=_sale_price/meta_value=_sale_price',
				'postmeta/meta_key=_stock/meta_value=_stock',
				'posts/post_status',
			) : array( 'posts/post_title', 'posts/post_status', 'posts/post_date' );
			$default_src = apply_filters( 'sa_sm_ai_default_columns', $default_src, $context['dashboard_key'] );
			$columns     = array();
			foreach ( ( is_array( $default_src ) ) ? $default_src : array() as $src ) {
				$column = $this->get_column_by_src( $context, $src );
				if ( ! empty( $column ) ) {
					$columns[ $column['key'] ] = $column;
				}
			}
			return $columns;
		}

		// ------------------------------------------------------------------------
		// Search, selection and rows.
		// ------------------------------------------------------------------------

		/**
		 * Check and convert a search into the advanced search query the grid sends: the same rule groups, with the table prefix added.
		 *
		 * @param array        $context Dashboard context.
		 * @param array|string $search  Rule groups, or the same JSON as a string.
		 * @return array|WP_Error Search query, an empty array when it has no rules.
		 */
		protected function normalize_search( $context = array(), $search = array() ) {
			if ( is_string( $search ) ) {
				$search = ( '' === trim( $search ) ) ? array() : json_decode( $search, true );
			}
			if ( ! is_array( $search ) ) {
				return $this->get_invalid_search_error( _x( 'search must be a list of rule groups (or that JSON as a string).', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
			}
			if ( empty( $search ) ) {
				return array();
			}
			$search = array_values( $search );
			if ( ( 1 === count( $search ) ) && ( is_array( $search[0] ) ) && ( isset( $search[0]['rules'] ) ) && ( array() === $search[0]['rules'] ) ) {
				return array();
			}
			if ( ( 1 !== count( $search ) ) || ( ! is_array( $search[0] ) ) || empty( $search[0]['rules'] ) || ( ! is_array( $search[0]['rules'] ) ) ) {
				return $this->get_invalid_search_error( _x( 'search must hold exactly one top-level group with "rules": a list of rule groups.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
			}
			if ( ( ! empty( $search[0]['condition'] ) ) && ( 'OR' !== strtoupper( (string) $search[0]['condition'] ) ) ) {
				return $this->get_invalid_search_error( _x( 'The top-level group combines its rule groups with OR. To combine conditions with AND, put them in the same rule group.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
			}
			// Lite searches with one rule group (AND), as the Lite grid.
			if ( ( ! $this->has_pro_features() ) && ( 1 < count( $search[0]['rules'] ) ) ) {
				return $this->get_pro_required_error( _x( 'Advanced search with OR (several rule groups)', 'ability feature', 'smart-manager-for-wp-e-commerce' ), _x( 'Smart Manager Lite searches with one rule group, where every rule must match (AND).', 'ability message', 'smart-manager-for-wp-e-commerce' ) );
			}
			$groups      = array();
			$rules_count = 0;
			foreach ( $search[0]['rules'] as $group ) {
				if ( ( ! is_array( $group ) ) || empty( $group['rules'] ) || ( ! is_array( $group['rules'] ) ) ) {
					return $this->get_invalid_search_error( _x( 'Each rule group needs "rules": a list of {type, operator, value}.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
				}
				if ( ( ! empty( $group['condition'] ) ) && ( 'AND' !== strtoupper( (string) $group['condition'] ) ) ) {
					return $this->get_invalid_search_error( _x( 'Rules inside a rule group are combined with AND. For OR, add another rule group.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
				}
				$rules = array();
				foreach ( $group['rules'] as $rule ) {
					$rule = $this->normalize_search_rule( $context, $rule );
					if ( is_wp_error( $rule ) ) {
						return $rule;
					}
					$rules[] = $rule;
					++$rules_count;
				}
				$groups[] = array(
					'condition' => 'AND',
					'rules'     => $rules,
				);
			}
			if ( $rules_count > 50 ) {
				return $this->get_invalid_search_error( _x( 'A search can have at most 50 rules.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
			}
			return array(
				array(
					'condition' => 'OR',
					'rules'     => $groups,
				),
			);
		}

		/**
		 * Check and convert one search rule.
		 *
		 * @param array $context Dashboard context.
		 * @param array $rule    Rule with type, operator and value.
		 * @return array|WP_Error Rule for the advanced search.
		 */
		protected function normalize_search_rule( $context = array(), $rule = array() ) {
			global $wpdb;
			if ( ( ! is_array( $rule ) ) || empty( $rule['type'] ) || ( ! is_string( $rule['type'] ) ) || empty( $rule['operator'] ) || ( ! is_string( $rule['operator'] ) ) ) {
				return $this->get_invalid_search_error( _x( 'Each search rule needs type (a column search_type or key), operator and value.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
			}
			$column = $this->find_column( $context, $rule['type'] );
			if ( empty( $column ) ) {
				return $this->get_unknown_column_error( $context, $rule['type'] );
			}
			if ( empty( $column['searchable'] ) ) {
				return $this->error(
					'sm_mcp_unknown_column',
					/* translators: %s: column key */
					sprintf( _x( 'Column %s cannot be searched.', 'ability error', 'smart-manager-for-wp-e-commerce' ), $column['key'] )
				);
			}
			$operator = '';
			foreach ( $this->get_search_operators() as $search_operator ) {
				if ( 0 === strcasecmp( $search_operator, trim( $rule['operator'] ) ) ) {
					$operator = $search_operator;
					break;
				}
			}
			if ( '' === $operator ) {
				foreach ( self::PRO_SEARCH_OPERATORS as $pro_operator ) {
					if ( 0 === strcasecmp( $pro_operator, trim( $rule['operator'] ) ) ) {
						/* translators: %s: search operator, e.g. startsWith */
						return $this->get_pro_required_error( sprintf( _x( 'The search operator %s', 'ability feature', 'smart-manager-for-wp-e-commerce' ), $pro_operator ) );
					}
				}
				return $this->error(
					'sm_mcp_unknown_operator',
					sprintf(
						/* translators: 1: operator sent, 2: list of operators */
						_x( 'Unknown search operator %1$s. Use one of: %2$s.', 'ability error', 'smart-manager-for-wp-e-commerce' ),
						sanitize_text_field( $rule['operator'] ),
						implode( ', ', $this->get_search_operators() )
					)
				);
			}
			// Use 'eq' and 'is' as the grid does for the column: the other one finds nothing or the wrong records.
			$aliases  = ( 'terms' === $column['table'] ) ? array( 'eq' => 'is', 'neq' => 'is not' ) : array( 'is' => 'eq', 'is not' => 'neq' );
			$allowed  = $this->get_column_search_operators( $column );
			$operator = ( ( ! in_array( $operator, $allowed, true ) ) && ( isset( $aliases[ $operator ] ) ) ) ? $aliases[ $operator ] : $operator;
			if ( ! in_array( $operator, $allowed, true ) ) {
				return $this->error(
					'sm_mcp_unknown_operator',
					sprintf(
						/* translators: 1: operator sent, 2: column key, 3: list of operators */
						_x( 'Search operator %1$s is not available for column %2$s. Use one of: %3$s. For any of several values, use one rule group per value; for none of them, one negative rule per value in the same group.', 'ability error', 'smart-manager-for-wp-e-commerce' ),
						$operator,
						$column['key'],
						implode( ', ', $allowed )
					)
				);
			}
			$value = ( isset( $rule['value'] ) ) ? $rule['value'] : '';
			if ( is_array( $value ) && in_array( $operator, array( 'anyOf', 'notAnyOf' ), true ) ) {
				$value = implode( '|', array_filter( array_map( 'strval', array_filter( $value, 'is_scalar' ) ), 'strlen' ) );
			}
			if ( is_bool( $value ) ) {
				$value = ( $value ) ? '1' : '0';
			}
			if ( ( ! is_scalar( $value ) ) && ( null !== $value ) ) {
				return $this->get_invalid_search_error( _x( 'A search value must be a text or a number (a list only for anyOf and notAnyOf).', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
			}
			$value = trim( (string) $value );
			// The engine splits its conditions at "&&".
			if ( ( false !== strpos( $value, '&&' ) ) || ( strlen( $value ) > 200 ) ) {
				return $this->get_invalid_search_error( _x( 'Search values cannot contain "&&" and are at most 200 characters. Search for a shorter part with like instead.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
			}
			// "''" is the engine's own marker for an empty value.
			$is_empty = in_array( $value, array( '', "''" ), true );
			$value    = ( $is_empty ) ? $value : sanitize_text_field( $value );
			if ( ( ! $is_empty ) && ( 'numeric' === $column['batch_type'] ) && ( ! is_numeric( $value ) ) ) {
				/* translators: %s: column key */
				return $this->get_invalid_search_error( sprintf( _x( 'Column %s holds numbers: send a number as the search value.', 'ability error', 'smart-manager-for-wp-e-commerce' ), $column['key'] ) );
			}
			if ( ( ! $is_empty ) && ( in_array( $column['batch_type'], array( 'date', 'datetime' ), true ) ) && ( '' === $this->get_date_value( $value, 'set_datetime_to' ) ) ) {
				/* translators: %s: column key */
				return $this->get_invalid_search_error( sprintf( _x( 'Column %s holds dates: send the search value as YYYY-MM-DD or YYYY-MM-DD HH:MM:SS.', 'ability error', 'smart-manager-for-wp-e-commerce' ), $column['key'] ) );
			}
			if ( in_array( $operator, array( 'eq', 'neq', 'is', 'is not' ), true ) ) {
				$value = ( 'terms' === $column['table'] ) ? $this->get_term_search_value( $column, $value ) : $this->get_allowed_value_key( $column, $value, $value );
			}
			// The engine compares these with LIKE: % and _ must match as text.
			if ( ( 'terms' !== $column['table'] ) && ( in_array( $operator, array( 'is', 'is not', 'startsWith', 'endsWith', 'notStartsWith', 'notEndsWith' ), true ) ) ) {
				$value = $wpdb->esc_like( $value );
			}
			return array(
				'type'     => $wpdb->prefix . $column['table'] . '.' . $column['col'],
				'operator' => $operator,
				'value'    => $value,
			);
		}

		/**
		 * Get the value to search a taxonomy column for: the term slug, also when the term name, label or ID is given.
		 *
		 * @param array  $column Column map entry of a taxonomy column.
		 * @param string $value  Search value.
		 * @return string Search value.
		 */
		protected function get_term_search_value( $column = array(), $value = '' ) {
			if ( ( '' === $value ) || ( "''" === $value ) ) {
				return "''";
			}
			$term_id = $this->get_allowed_value_key( $column, $value, '' );
			$term    = ( '' !== $term_id ) ? get_term( absint( $term_id ), $column['col'] ) : null;
			if ( ( ! $term instanceof WP_Term ) && ( ! get_term_by( 'slug', $value, $column['col'] ) ) ) {
				$term = get_term_by( 'name', $value, $column['col'] );
			}
			return ( $term instanceof WP_Term ) ? $term->slug : $value;
		}

		/**
		 * Get the key of an allowed value from its key or label, case-insensitive. Child terms ('Parent — Child') also match their own name.
		 *
		 * @param array  $column  Column map entry.
		 * @param mixed  $value   Value key or label.
		 * @param string $default Returned when nothing matches.
		 * @return string Value key.
		 */
		protected function get_allowed_value_key( $column = array(), $value = '', $default = '' ) {
			if ( empty( $column['values'] ) || ( ! is_scalar( $value ) ) ) {
				return $default;
			}
			$value = trim( (string) $value );
			if ( array_key_exists( $value, $column['values'] ) ) {
				return $value;
			}
			foreach ( $column['values'] as $key => $label ) {
				$label_parts = explode( ' — ', $label );
				if ( ( 0 === strcasecmp( trim( $label ), $value ) ) || ( 0 === strcasecmp( trim( end( $label_parts ) ), $value ) ) ) {
					return (string) $key;
				}
			}
			return $default;
		}

		/**
		 * Find records and freeze them as a selection.
		 *
		 * @param array        $context     Dashboard context.
		 * @param array|string $search      Rule groups, or the same JSON as a string.
		 * @param bool         $all_records Whether to select every record instead.
		 * @return array|WP_Error Selection with id and ids.
		 */
		protected function search_records( $context = array(), $search = array(), $all_records = false ) {
			$search = $this->normalize_search( $context, $search );
			if ( is_wp_error( $search ) ) {
				return $search;
			}
			if ( ( ! empty( $search ) ) && ( $all_records ) ) {
				return $this->error( 'sm_mcp_invalid_input', _x( 'Send either search or all_records, not both.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
			}
			if ( empty( $search ) && ( ! $all_records ) ) {
				return $this->error( 'sm_mcp_search_required', _x( 'The search has no rules. Send at least one rule, or all_records: true if the user really wants every record of the store.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
			}
			$ids = $context['object']->search_record_ids(
				$search,
				array(
					'all_records' => $all_records,
					'store_model' => $context['store_model'],
				)
			);
			return ( is_wp_error( $ids ) ) ? $this->error( 'sm_mcp_engine_error', $ids->get_error_message(), 500 ) : $this->create_selection( $context['dashboard_key'], $ids );
		}

		/**
		 * Freeze record IDs as a selection that belongs to the current user and expires after a day.
		 *
		 * @param string $dashboard_key Dashboard key.
		 * @param array  $ids           Record IDs.
		 * @return array|WP_Error Selection with id and ids.
		 */
		protected function create_selection( $dashboard_key = '', $ids = array() ) {
			if ( empty( $ids ) ) {
				return array(
					'id'  => '',
					'ids' => array(),
				);
			}
			$selection_id = str_replace( '-', '', wp_generate_uuid4() );
			$is_saved     = $this->save_selection( $selection_id, $dashboard_key, $ids, time() + DAY_IN_SECONDS );
			if ( is_wp_error( $is_saved ) ) {
				return $is_saved;
			}
			$this->schedule_cleanup();
			return array(
				'id'  => $selection_id,
				'ids' => $ids,
			);
		}

		/**
		 * Save a selection of the current user.
		 *
		 * @param string $selection_id  Selection ID.
		 * @param string $dashboard_key Dashboard key.
		 * @param array  $ids           Record IDs.
		 * @param int    $expires       Expiry timestamp.
		 * @return true|WP_Error
		 */
		protected function save_selection( $selection_id = '', $dashboard_key = '', $ids = array(), $expires = 0 ) {
			$is_saved = update_option(
				self::SELECTION_PREFIX . $selection_id,
				array(
					'user_id'   => get_current_user_id(),
					'dashboard' => $dashboard_key,
					'expires'   => $expires,
					'ids'       => implode( ',', $ids ),
				),
				false
			);
			/* translators: %d: number of records */
			return ( $is_saved ) ? true : $this->error( 'sm_mcp_selection_not_saved', sprintf( _x( 'The selection of %d records could not be saved on this site. Use a narrower search.', 'ability error', 'smart-manager-for-wp-e-commerce' ), count( $ids ) ), 500 );
		}

		/**
		 * Schedule the cleanup of expired selections for tomorrow, unless it already is.
		 *
		 * @return void
		 */
		protected function schedule_cleanup() {
			if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
				wp_schedule_single_event( time() + DAY_IN_SECONDS, self::CLEANUP_HOOK );
			}
		}

		/**
		 * Delete expired selections. Runs again the next day only while selections are left.
		 *
		 * @return void
		 */
		public function delete_expired_selections() {
			global $wpdb;
			$option_names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::SELECTION_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$has_left     = false;
			foreach ( $option_names as $option_name ) {
				if ( $this->is_selection_valid( get_option( $option_name ) ) ) {
					$has_left = true;
					continue;
				}
				delete_option( $option_name );
			}
			if ( $has_left ) {
				$this->schedule_cleanup();
			}
		}

		/**
		 * Whether a saved selection is complete and not expired.
		 *
		 * @param mixed $selection Saved selection.
		 * @return bool
		 */
		protected function is_selection_valid( $selection = array() ) {
			return ( is_array( $selection ) ) && ( ! empty( $selection['user_id'] ) ) && ( ! empty( $selection['ids'] ) ) && ( ! empty( $selection['expires'] ) ) && ( time() < absint( $selection['expires'] ) );
		}

		/**
		 * Get a selection of the current user.
		 *
		 * @param string $selection_id  Selection ID.
		 * @param string $dashboard_key Dashboard the selection must belong to.
		 * @return array|WP_Error Selection with id and ids.
		 */
		protected function get_selection( $selection_id = '', $dashboard_key = '' ) {
			$selection_id = ( is_string( $selection_id ) ) ? strtolower( trim( $selection_id ) ) : '';
			$selection    = ( 1 === preg_match( '/^[a-f0-9]{32}$/', $selection_id ) ) ? get_option( self::SELECTION_PREFIX . $selection_id ) : false;
			if ( ! $this->is_selection_valid( $selection ) ) {
				return $this->error( 'sm_mcp_selection_expired', _x( 'Selection not found or expired (selections last 24 hours). Run find-records with search again.', 'ability error', 'smart-manager-for-wp-e-commerce' ), 404 );
			}
			if ( ( absint( $selection['user_id'] ) !== get_current_user_id() ) || empty( $selection['dashboard'] ) || ( $selection['dashboard'] !== $dashboard_key ) ) {
				return $this->error( 'sm_mcp_access_denied', _x( 'This selection belongs to another user or dashboard. Run find-records with search again.', 'ability error', 'smart-manager-for-wp-e-commerce' ), 403 );
			}
			return array(
				'id'      => $selection_id,
				'ids'     => array_values( array_filter( array_map( 'absint', explode( ',', (string) $selection['ids'] ) ) ) ),
				'expires' => absint( $selection['expires'] ),
			);
		}

		/**
		 * Get the post types of a dashboard's records.
		 *
		 * @param array $context Dashboard context.
		 * @return array Post types.
		 */
		protected function get_post_types( $context = array() ) {
			return ( ! empty( $context['store_model']['tables']['posts']['where']['post_type'] ) ) ? (array) $context['store_model']['tables']['posts']['where']['post_type'] : array( $context['dashboard_key'] );
		}

		/**
		 * Keep the IDs that exist with one of the post types, in the same order.
		 *
		 * @param array $ids              Record IDs.
		 * @param array $post_types       Post types.
		 * @param bool  $is_trash_allowed Whether records in the trash are kept.
		 * @return array Record IDs.
		 */
		protected function filter_ids( $ids = array(), $post_types = array(), $is_trash_allowed = false ) {
			global $wpdb;
			$found_ids = array();
			foreach ( array_chunk( $ids, 5000 ) as $chunk ) {
				$found_ids += array_flip(
					$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$wpdb->prepare(
							"SELECT ID FROM {$wpdb->posts} WHERE ID IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND post_type IN (' . implode( ',', array_fill( 0, count( $post_types ), '%s' ) ) . ')' . ( ( $is_trash_allowed ) ? '' : " AND post_status != 'trash'" ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
							array_merge( $chunk, $post_types )
						)
					)
				);
			}
			return array_values(
				array_filter(
					$ids,
					function( $id ) use ( $found_ids ) {
						return isset( $found_ids[ $id ] );
					}
				)
			);
		}

		/**
		 * Get the number of records as text, for products with its variations: '9 records: 3 products + 6 variations'.
		 *
		 * @param array $context Dashboard context.
		 * @param array $ids     Record IDs.
		 * @return string Text.
		 */
		protected function get_count_text( $context = array(), $ids = array() ) {
			$total = count( $ids );
			/* translators: %d: number of records */
			$text = sprintf( _nx( '%d record', '%d records', $total, 'ability count', 'smart-manager-for-wp-e-commerce' ), $total );
			if ( empty( $total ) || ( 'product' !== $context['dashboard_key'] ) ) {
				return $text;
			}
			$variations = count( $this->filter_ids( $ids, array( 'product_variation' ), true ) );
			$products   = $total - $variations;
			return $text . ': ' .
				/* translators: %d: number of products */
				sprintf( _nx( '%d product', '%d products', $products, 'ability count', 'smart-manager-for-wp-e-commerce' ), $products ) . ' + ' .
				/* translators: %d: number of variations */
				sprintf( _nx( '%d variation', '%d variations', $variations, 'ability count', 'smart-manager-for-wp-e-commerce' ), $variations );
		}

		/**
		 * Read records by ID (as Export CSV does), trimmed to the requested columns. Missing records are left out.
		 *
		 * @param array $context Dashboard context.
		 * @param array $ids     Record IDs, in the order to return.
		 * @param array $columns Columns to return (column map entries).
		 * @return array|WP_Error Rows.
		 */
		protected function get_rows( $context = array(), $ids = array(), $columns = array() ) {
			if ( empty( $ids ) ) {
				return array();
			}
			if ( ! is_callable( array( $context['object'], 'get_records_by_ids' ) ) ) {
				return $this->error( 'sm_mcp_engine_error', _x( 'The records could not be read.', 'ability error', 'smart-manager-for-wp-e-commerce' ), 500 );
			}
			$records     = $context['object']->get_records_by_ids( $ids, wp_list_pluck( $columns, 'data' ), array( 'col_model' => $context['store_model']['columns'] ) );
			$items_by_id = array();
			foreach ( $records['rows'] as $item ) {
				if ( ( is_array( $item ) ) && ( ! empty( $item['posts_id'] ) ) ) {
					$items_by_id[ absint( $item['posts_id'] ) ] = $item;
				}
			}
			$rows = array();
			foreach ( $ids as $id ) {
				if ( empty( $items_by_id[ $id ] ) ) {
					continue;
				}
				$row = array( 'id' => $id );
				foreach ( $columns as $column ) {
					if ( 'id' === $column['key'] ) {
						continue;
					}
					$row[ $column['key'] ] = $this->trim_value( ( isset( $items_by_id[ $id ][ $column['data'] ] ) ) ? $items_by_id[ $id ][ $column['data'] ] : '' );
				}
				$rows[] = $row;
			}
			return $rows;
		}

		/**
		 * Shorten long texts so a page of records stays small for the AI.
		 *
		 * @param mixed $value Value.
		 * @return mixed Value.
		 */
		protected function trim_value( $value = '' ) {
			$max_length = absint( apply_filters( 'sa_sm_ai_max_value_length', 1000 ) );
			if ( ( ! is_string( $value ) ) || empty( $max_length ) || ( mb_strlen( $value ) <= $max_length ) ) {
				return $value;
			}
			return mb_substr( $value, 0, $max_length ) . '…';
		}

		// ------------------------------------------------------------------------
		// Inline edit.
		// ------------------------------------------------------------------------

		/**
		 * Get the maximum number of records in one inline edit. Lite: 3, as in the Lite grid.
		 *
		 * @return int
		 */
		protected function get_inline_edit_limit() {
			return self::LITE_INLINE_RECORDS;
		}

		/**
		 * Check the client's records and turn them into the grid's inline edit format.
		 *
		 * @param array        $context Dashboard context.
		 * @param array|string $records Records with id and changes, or the same JSON as a string.
		 * @return array|WP_Error array( ID => array( column src => value ) ).
		 */
		protected function build_inline_records( $context = array(), $records = array() ) {
			$records = ( is_string( $records ) ) ? json_decode( $records, true ) : $records;
			if ( empty( $records ) || ( ! is_array( $records ) ) ) {
				return $this->error( 'sm_mcp_invalid_input', _x( 'records must be a non-empty list of {id, changes}.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
			}
			if ( count( $records ) > $this->get_inline_edit_limit() ) {
				return $this->get_inline_limit_error( count( $records ) );
			}
			$inline_records = array();
			foreach ( $records as $record ) {
				$id = ( ( is_array( $record ) ) && ( ! empty( $record['id'] ) ) && ( is_numeric( $record['id'] ) ) ) ? absint( $record['id'] ) : 0;
				if ( empty( $id ) || ( isset( $inline_records[ $id ] ) ) || empty( $record['changes'] ) || ( ! is_array( $record['changes'] ) ) ) {
					return $this->error( 'sm_mcp_invalid_input', _x( 'Each record needs id and changes ({column: new value}), and each ID may be sent once. Nothing was changed.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
				}
				$changes = $this->build_inline_changes( $context, $record['changes'] );
				if ( is_wp_error( $changes ) ) {
					return $changes;
				}
				$inline_records[ $id ] = $changes;
			}
			return $inline_records;
		}

		/**
		 * Check the new values of one record, with the same rules as the bulk edit's "set to".
		 *
		 * @param array $context Dashboard context.
		 * @param array $changes New values by column key.
		 * @return array|WP_Error New values by column src.
		 */
		protected function build_inline_changes( $context = array(), $changes = array() ) {
			$set_operators = array(
				'date'     => 'set_date_to',
				'time'     => 'set_time_to',
				'datetime' => 'set_datetime_to',
			);
			$grid_actions  = array();
			foreach ( $changes as $identifier => $value ) {
				$column = $this->find_column( $context, (string) $identifier );
				if ( empty( $column ) ) {
					return $this->get_unknown_column_error( $context, $identifier );
				}
				if ( ( empty( $column['inline_editable'] ) ) || ( in_array( $column['src'], wp_list_pluck( $grid_actions, 'type' ), true ) ) ) {
					/* translators: %s: column key */
					return $this->error( 'sm_mcp_unknown_column', sprintf( _x( 'Column %s cannot be inline edited, or was sent twice for one record. Nothing was changed.', 'ability error', 'smart-manager-for-wp-e-commerce' ), $column['key'] ) );
				}
				$built = $this->build_action(
					$context,
					array(
						'column'   => $column['key'],
						'operator' => ( ! empty( $set_operators[ $column['batch_type'] ] ) ) ? $set_operators[ $column['batch_type'] ] : 'set_to',
						'value'    => $value,
					)
				);
				if ( is_wp_error( $built ) ) {
					return $built;
				}
				$grid_actions = array_merge( $grid_actions, $built );
			}
			$inline_changes = array();
			foreach ( $this->add_dependency_actions( $context, $grid_actions ) as $grid_action ) {
				$inline_changes[ $grid_action['type'] ][] = ( is_array( $grid_action['value'] ) ) ? implode( ',', $grid_action['value'] ) : (string) $grid_action['value'];
			}
			ksort( $inline_changes );
			// Lists (one action per term) are saved as one comma separated value.
			return array_map(
				function( $values ) {
					return implode( ',', $values );
				},
				$inline_changes
			);
		}

		/**
		 * Check one action and turn it into grid actions (several when a list of terms is added, removed or set).
		 *
		 * @param array $context Dashboard context.
		 * @param array $action  Action with column, operator, value and meta.
		 * @return array|WP_Error Grid actions.
		 */
		protected function build_action( $context = array(), $action = array() ) {
			if ( ( ! is_array( $action ) ) || empty( $action['column'] ) || empty( $action['operator'] ) || ( ! is_string( $action['operator'] ) ) ) {
				return $this->error( 'sm_mcp_invalid_actions', _x( 'Each action needs column, operator and, for most operators, value.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
			}
			$column = $this->find_column( $context, (string) $action['column'] );
			if ( empty( $column ) ) {
				return $this->get_unknown_column_error( $context, $action['column'] );
			}
			if ( empty( $column['editable'] ) ) {
				return $this->error(
					'sm_mcp_unknown_column',
					/* translators: %s: column key */
					sprintf( _x( 'Column %s cannot be bulk edited here.', 'ability error', 'smart-manager-for-wp-e-commerce' ), $column['key'] )
				);
			}
			$operator = trim( $action['operator'] );
			if ( ! in_array( $operator, $column['operators'], true ) ) {
				return $this->error(
					'sm_mcp_unknown_operator',
					sprintf(
						/* translators: 1: operator, 2: column key, 3: list of operators */
						_x( 'Operator %1$s is not available for column %2$s. Use one of: %3$s.', 'ability error', 'smart-manager-for-wp-e-commerce' ),
						sanitize_text_field( $operator ),
						$column['key'],
						implode( ', ', $column['operators'] )
					)
				);
			}
			$value = ( array_key_exists( 'value', $action ) ) ? $action['value'] : '';
			$meta  = ( ( ! empty( $action['meta'] ) ) && ( is_array( $action['meta'] ) ) ) ? $action['meta'] : array();
			$built = $this->get_action_value( $context, $column, $operator, $value, $meta );
			if ( is_wp_error( $built ) ) {
				return $built;
			}
			$grid_actions = array();
			foreach ( $built['values'] as $index => $single_value ) {
				$grid_actions[] = array(
					'type'     => $column['src'],
					'operator' => ( ( 0 < $index ) && ( 'set_to' === $operator ) ) ? 'add_to' : $operator,
					'value'    => $single_value,
					'meta'     => $built['meta'],
				);
			}
			return $grid_actions;
		}

		/**
		 * Check and convert an action value the way the grid's bulk edit panel fills it in.
		 *
		 * @param array  $context  Dashboard context.
		 * @param array  $column   Column map entry.
		 * @param string $operator Operator.
		 * @param mixed  $value    Value sent.
		 * @param array  $meta     Meta sent.
		 * @return array|WP_Error 'values' (one per grid action) and 'meta'.
		 */
		protected function get_action_value( $context = array(), $column = array(), $operator = '', $value = '', $meta = array() ) {
			$date_formats          = array(
				'set_date_to'     => 'Y-m-d',
				'set_time_to'     => 'H:i',
				'set_datetime_to' => 'Y-m-d H:i:s',
			);
			$invalid_value_message = sprintf(
				/* translators: 1: operator, 2: column key */
				_x( 'Invalid value for %1$s on column %2$s.', 'ability error', 'smart-manager-for-wp-e-commerce' ),
				$operator,
				$column['key']
			);
			$value_is_list         = is_array( $value );
			$single_value          = ( ( ! $value_is_list ) && ( is_bool( $value ) || is_scalar( $value ) || is_null( $value ) ) ) ? $value : null;
			switch ( true ) {
				case in_array( $operator, array( 'set_to_regular_price', 'set_to_sale_price' ), true ):
					return array( 'values' => array( '' ), 'meta' => array() );
				case in_array( $operator, array( 'increase_by_per', 'decrease_by_per', 'increase_by_num', 'decrease_by_num', 'set_to_regular_price_and_decrease_by_per', 'set_to_regular_price_and_decrease_by_num' ), true ):
					if ( ( ! is_numeric( $single_value ) ) || ( $single_value < 0 ) ) {
						return $this->get_invalid_value_error( $invalid_value_message, _x( 'Send a number of 0 or more.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
					}
					return array( 'values' => array( (string) $single_value ), 'meta' => array() );
				case array_key_exists( $operator, $date_formats ):
					$date_value = $this->get_date_value( (string) $single_value, $operator );
					if ( '' === $date_value ) {
						return $this->get_invalid_value_error( $invalid_value_message, sprintf( /* translators: %s: date format */ _x( 'Send it as %s.', 'ability error', 'smart-manager-for-wp-e-commerce' ), str_replace( array( 'Y', 'm', 'd', 'H', 'i', 's' ), array( 'YYYY', 'MM', 'DD', 'HH', 'MM', 'SS' ), $date_formats[ $operator ] ) ) );
					}
					return array( 'values' => array( $date_value ), 'meta' => array() );
				case in_array( $operator, array( 'increase_date_by', 'decrease_date_by' ), true ):
					$durations = ( 'time' === $column['batch_type'] ) ? array( 'hours', 'minutes' ) : ( ( 'datetime' === $column['batch_type'] ) ? array( 'days', 'weeks', 'months', 'years', 'hours', 'minutes' ) : array( 'days', 'weeks', 'months', 'years' ) );
					$duration  = ( ! empty( $meta['dateDuration'] ) ) ? strtolower( (string) $meta['dateDuration'] ) : $durations[0];
					if ( ( ! is_numeric( $single_value ) ) || ( intval( $single_value ) < 0 ) || ( ! in_array( $duration, $durations, true ) ) ) {
						/* translators: %s: list of durations */
						return $this->get_invalid_value_error( $invalid_value_message, sprintf( _x( 'Send a whole number and meta.dateDuration as one of: %s.', 'ability error', 'smart-manager-for-wp-e-commerce' ), implode( ', ', $durations ) ) );
					}
					return array( 'values' => array( (string) intval( $single_value ) ), 'meta' => array( 'dateDuration' => $duration ) );
				case ( 'search_and_replace' === $operator ):
					$replace_value = ( isset( $meta['replace_value'] ) && is_scalar( $meta['replace_value'] ) ) ? (string) $meta['replace_value'] : '';
					if ( ( ! is_scalar( $single_value ) ) || ( '' === (string) $single_value ) ) {
						return $this->get_invalid_value_error( $invalid_value_message, _x( 'Send the text to find as value and its replacement as meta.replace_value.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
					}
					// Search & replace keeps HTML, as in the grid; users who cannot post unfiltered HTML get it filtered.
					return array(
						'values' => array( ( current_user_can( 'unfiltered_html' ) ) ? (string) $single_value : wp_kses_post( (string) $single_value ) ),
						'meta'   => array( 'replace_value' => ( current_user_can( 'unfiltered_html' ) ) ? $replace_value : wp_kses_post( $replace_value ) ),
					);
				case ( 'copy_from' === $operator ):
					// The record to copy from must be a record of this dashboard (e.g. a product or a variation).
					if ( ( ! is_numeric( $single_value ) ) || ( ! in_array( get_post_type( absint( $single_value ) ), $this->get_post_types( $context ), true ) ) ) {
						return $this->get_invalid_value_error( $invalid_value_message, _x( 'Send the ID of another record of this dashboard to copy from.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
					}
					return array( 'values' => array( (string) absint( $single_value ) ), 'meta' => array() );
				case ( 'copy_from_field' === $operator ):
					$source_column = $this->find_column( $context, (string) $single_value );
					if ( empty( $source_column ) || ( ! in_array( $source_column['table'], array( 'posts', 'postmeta', 'terms' ), true ) ) ) {
						return $this->get_invalid_value_error( $invalid_value_message, _x( 'Send the key of another column of this dashboard to copy from.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
					}
					return array( 'values' => array( $source_column['src'] ), 'meta' => array() );
				case in_array( $column['batch_type'], array( 'dropdown', 'multilist' ), true ):
					return $this->get_list_action_values( $column, $value, $invalid_value_message );
				case in_array( $column['batch_type'], array( 'image', 'multipleImage' ), true ):
					$attachment_ids = array_filter( array_map( 'absint', ( $value_is_list ) ? $value : wp_parse_list( (string) $single_value ) ) );
					if ( empty( $attachment_ids ) || ( ( 'image' === $column['batch_type'] ) && ( 1 !== count( $attachment_ids ) ) ) || in_array( false, array_map( 'wp_attachment_is_image', $attachment_ids ), true ) ) {
						return $this->get_invalid_value_error( $invalid_value_message, _x( 'Send the attachment ID of an image from the media library (several, comma separated, for multiple images).', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
					}
					return array( 'values' => array( implode( ',', $attachment_ids ) ), 'meta' => array() );
				case ( 'numeric' === $column['batch_type'] ):
					if ( ( null === $single_value ) || ( ( '' !== $single_value ) && ( ! is_numeric( $single_value ) ) ) ) {
						return $this->get_invalid_value_error( $invalid_value_message, _x( 'Send a number, or an empty text to clear the value.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
					}
					return array( 'values' => array( (string) $single_value ), 'meta' => array() );
				default:
					if ( ( $value_is_list ) || ( is_bool( $single_value ) ) ) {
						return $this->get_invalid_value_error( $invalid_value_message, _x( 'Send a text.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
					}
					return array( 'values' => array( $this->sanitize_text_value( (string) $single_value ) ), 'meta' => array() );
			}
		}

		/**
		 * Get the values of an action on a dropdown or list column: allowed value keys, also when labels are sent.
		 *
		 * @param array  $column                Column map entry.
		 * @param mixed  $value                 Value sent: one value, or a list.
		 * @param string $invalid_value_message Error message start.
		 * @return array|WP_Error 'values' and 'meta'.
		 */
		protected function get_list_action_values( $column = array(), $value = '', $invalid_value_message = '' ) {
			if ( is_bool( $value ) && ( 'dropdown' === $column['batch_type'] ) && ( 2 === count( $column['values'] ) ) ) {
				$value_keys = array_keys( $column['values'] );
				$value      = ( $value ) ? $value_keys[0] : $value_keys[1]; // Checkboxes: checked value first.
			}
			$values = ( is_array( $value ) ) ? array_values( $value ) : array( $value );
			if ( ( 'dropdown' === $column['batch_type'] ) && ( 1 !== count( $values ) ) ) {
				return $this->get_invalid_value_error( $invalid_value_message, _x( 'Send one value.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
			}
			$keys = array();
			foreach ( $values as $single_value ) {
				if ( ! is_scalar( $single_value ) ) {
					return $this->get_invalid_value_error( $invalid_value_message, _x( 'Send allowed values as texts or numbers.', 'ability error', 'smart-manager-for-wp-e-commerce' ) );
				}
				$key = ( empty( $column['values'] ) ) ? $this->sanitize_text_value( (string) $single_value ) : $this->get_allowed_value_key( $column, $single_value, '' );
				if ( ( '' === $key ) && ( 'terms' === $column['table'] ) ) {
					$term = get_term_by( 'slug', (string) $single_value, $column['col'] );
					$term = ( $term instanceof WP_Term ) ? $term : get_term_by( 'name', (string) $single_value, $column['col'] );
					$key  = ( $term instanceof WP_Term ) ? (string) $term->term_id : '';
				}
				if ( ( '' === $key ) && ( ! empty( $column['values'] ) ) ) {
					return $this->get_invalid_value_error(
						$invalid_value_message,
						sprintf(
							/* translators: 1: value sent, 2: some allowed values */
							_x( '%1$s is not an allowed value. Allowed values include: %2$s. Call get-dashboard-columns for the full list.', 'ability error', 'smart-manager-for-wp-e-commerce' ),
							sanitize_text_field( (string) $single_value ),
							implode( ', ', array_slice( $column['values'], 0, 15 ) )
						)
					);
				}
				$keys[] = $key;
			}
			$keys = array_values( array_unique( $keys ) );
			// One grid action per term (the engine applies a single term per action); other lists take all values at once.
			return array(
				'values' => ( ( 'terms' === $column['table'] ) || ( 'dropdown' === $column['batch_type'] ) ) ? $keys : array( $keys ),
				'meta'   => array(),
			);
		}

		/**
		 * Sanitize a text value like the grid's request sanitizing does, keeping leading and trailing spaces that prepend and append rely on.
		 *
		 * @param string $value Value.
		 * @return string Sanitized value.
		 */
		protected function sanitize_text_value( $value = '' ) {
			$wrapped = sanitize_text_field( '|' . $value . '|' );
			return ( ( 2 <= strlen( $wrapped ) ) && ( '|' === $wrapped[0] ) && ( '|' === substr( $wrapped, -1 ) ) ) ? substr( $wrapped, 1, -1 ) : sanitize_text_field( $value );
		}

		/**
		 * Get a date value in the format an operator needs, or empty string when it is not a valid date.
		 *
		 * @param string $value    Value sent.
		 * @param string $operator set_date_to, set_time_to or set_datetime_to.
		 * @return string Date value.
		 */
		protected function get_date_value( $value = '', $operator = '' ) {
			$value   = trim( $value );
			$formats = array(
				'set_date_to'     => array( 'Y-m-d' ),
				'set_time_to'     => array( 'H:i', 'H:i:s' ),
				'set_datetime_to' => array( 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d' ),
			);
			foreach ( ( ! empty( $formats[ $operator ] ) ) ? $formats[ $operator ] : array() as $format ) {
				$date = DateTime::createFromFormat( '!' . $format, $value );
				if ( ( $date instanceof DateTime ) && ( $date->format( $format ) === $value ) ) {
					return $date->format( $formats[ $operator ][0] );
				}
			}
			return '';
		}

		/**
		 * Add the actions the grid's bulk edit panel adds itself, e.g. turning on "Manage stock" when stock is updated.
		 *
		 * @param array $context      Dashboard context.
		 * @param array $grid_actions Grid actions.
		 * @return array Grid actions.
		 */
		protected function add_dependency_actions( $context = array(), $grid_actions = array() ) {
			if ( ( 'product' === $context['dashboard_key'] ) && ( 'yes' === get_option( 'woocommerce_manage_stock' ) ) ) {
				$manage_stock_src = 'postmeta/meta_key=_manage_stock/meta_value=_manage_stock';
				$updates_stock    = false;
				$has_manage_stock = false;
				foreach ( $grid_actions as $grid_action ) {
					$updates_stock    = ( $updates_stock ) || ( ( 'postmeta/meta_key=_stock/meta_value=_stock' === $grid_action['type'] ) && ( '' !== trim( (string) $grid_action['value'] ) ) );
					$has_manage_stock = ( $has_manage_stock ) || ( $manage_stock_src === $grid_action['type'] );
				}
				if ( ( $updates_stock ) && ( ! $has_manage_stock ) && ( ! empty( $this->get_column_by_src( $context, $manage_stock_src ) ) ) ) {
					$grid_actions[] = array(
						'type'     => $manage_stock_src,
						'operator' => 'set_to',
						'value'    => 'yes',
						'meta'     => array(),
					);
				}
			}
			return apply_filters( 'sa_sm_ai_bulk_edit_actions', $grid_actions, $context['dashboard_key'] );
		}

		/**
		 * Get a value as shown to the user: labels instead of keys for dropdown and list columns.
		 *
		 * @param array $column Column map entry.
		 * @param mixed $value  Value.
		 * @return mixed Display value.
		 */
		protected function get_display_value( $column = array(), $value = '' ) {
			if ( empty( $column['values'] ) || ( ! in_array( $column['batch_type'], array( 'dropdown', 'multilist' ), true ) ) ) {
				return ( is_scalar( $value ) || is_null( $value ) ) ? $value : wp_json_encode( $value );
			}
			$labels = array();
			foreach ( ( is_array( $value ) ) ? $value : explode( ',', (string) $value ) as $single_value ) {
				$single_value = trim( (string) $single_value );
				if ( '' !== $single_value ) {
					$labels[] = ( isset( $column['values'][ $single_value ] ) ) ? $column['values'][ $single_value ] : $single_value;
				}
			}
			return implode( ', ', $labels );
		}

		/**
		 * Get the title of the task a bulk edit creates: the edited columns, as the grid names it, marked as coming from an AI client.
		 *
		 * @param array $context Dashboard context.
		 * @param array $actions Normalized actions.
		 * @return string Task title.
		 */
		protected function get_task_title( $context = array(), $actions = array() ) {
			$labels = array();
			foreach ( $actions as $action ) {
				$column                    = $this->get_column_by_src( $context, $action['type'] );
				$labels[ $action['type'] ] = ( ! empty( $column ) ) ? $column['label'] : $action['type'];
			}
			return (string) apply_filters(
				'sa_sm_ai_task_title',
				sprintf(
					/* translators: %s: edited column names */
					_x( '%s (via AI agent)', 'task title', 'smart-manager-for-wp-e-commerce' ),
					implode( ', ', $labels )
				),
				$actions,
				$context['dashboard_key']
			);
		}

		// ------------------------------------------------------------------------
		// Helpers.
		// ------------------------------------------------------------------------

		/**
		 * Get plain text from a label that may hold HTML or entities.
		 *
		 * @param string $text Text.
		 * @return string Plain text.
		 */
		protected function get_plain_text( $text = '' ) {
			return trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, get_bloginfo( 'charset' ) ) );
		}

		/**
		 * Build an error with an HTTP status for REST.
		 *
		 * @param string $code    Error code.
		 * @param string $message Error message.
		 * @param int    $status  HTTP status.
		 * @return WP_Error
		 */
		protected function error( $code = '', $message = '', $status = 400 ) {
			return new WP_Error( $code, $message, array( 'status' => $status ) );
		}

		/**
		 * Get the error for an unknown column, with the closest column keys.
		 *
		 * @param array $context    Dashboard context.
		 * @param mixed $identifier Column sent.
		 * @return WP_Error
		 */
		protected function get_unknown_column_error( $context = array(), $identifier = '' ) {
			$identifier = ( is_scalar( $identifier ) ) ? sanitize_text_field( (string) $identifier ) : '';
			$matches    = array();
			foreach ( $context['columns'] as $column ) {
				similar_text( strtolower( $identifier ), $column['key'], $key_match );
				similar_text( strtolower( $identifier ), strtolower( $column['label'] ), $label_match );
				$matches[ $column['key'] ] = max( $key_match, $label_match );
			}
			arsort( $matches );
			return $this->error(
				'sm_mcp_unknown_column',
				sprintf(
					/* translators: 1: column sent, 2: closest column keys */
					_x( 'Unknown column %1$s. Closest columns: %2$s. Call get-dashboard-columns for all column keys.', 'ability error', 'smart-manager-for-wp-e-commerce' ),
					$identifier,
					implode( ', ', array_keys( array_slice( $matches, 0, 5, true ) ) )
				)
			);
		}

		/**
		 * Get the error for an invalid search.
		 *
		 * @param string $message Error message.
		 * @return WP_Error
		 */
		protected function get_invalid_search_error( $message = '' ) {
			return $this->error( 'sm_mcp_invalid_search', $message );
		}

		/**
		 * Get the error for an invalid action value.
		 *
		 * @param string $message Error message start.
		 * @param string $hint    What to send instead.
		 * @return WP_Error
		 */
		protected function get_invalid_value_error( $message = '', $hint = '' ) {
			return $this->error( 'sm_mcp_invalid_value', trim( $message . ' ' . $hint ) );
		}

	}

	// Pro sites run Smart_Manager_Pro_Abilities instead.
	if ( ( ! defined( 'SMPRO' ) ) || ( true !== SMPRO ) ) {
		Smart_Manager_Abilities::instance();
	}
}
