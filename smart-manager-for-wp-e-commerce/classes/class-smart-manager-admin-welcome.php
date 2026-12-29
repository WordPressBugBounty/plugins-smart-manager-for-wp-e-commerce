<?php
/**
 * Welcome Page Class
*/

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * SM_Admin_Welcome class
 */
class Smart_Manager_Admin_Welcome {

	/**
	 * Hook in tabs.
	 */
	public $sm_redirect_url, $plugin_url;

	static $text_domain, $prefix, $sku, $plugin_file;

	public function __construct() {

		$this->sm_redirect_url = admin_url( 'admin.php?page=smart-manager' );

		self::$text_domain = (defined('SM_TEXT_DOMAIN')) ? SM_TEXT_DOMAIN : 'smart-manager-for-wp-e-commerce';
		self::$prefix = (defined('SM_PREFIX')) ? SM_PREFIX : 'sa_smart_manager';
		self::$sku = (defined('SM_SKU')) ? SM_SKU : 'sm';
		self::$plugin_file = (defined('SM_PLUGIN_FILE')) ? SM_PLUGIN_FILE : '';

		add_action( 'admin_head', array( $this, 'admin_head' ) );
		add_action( 'admin_init', array( $this, 'smart_manager_welcome' ), 11 );
		add_action( 'admin_footer', array( $this, 'smart_manager_support_ticket_content' ) );

		$this->plugin_url = plugins_url( '', __FILE__ );
	}

	/**
	 * Handle welcome page
	 */
	public function show_welcome_page() {
		
		if( empty($_GET['landing-page']) ) {
			return;
		}
		
		switch ( $_GET['landing-page'] ) {
			case 'sm-about' :
				$this->about_screen();
			break;
			case 'sm-faqs' :
				$this->faqs_screen();
			break;
		}

		?>
		<script type="text/javascript">
			jQuery(document).ready(function() {
				jQuery('#toplevel_page_smart-manager').find('.wp-first-item').closest('li').removeClass('current');
				jQuery('#toplevel_page_smart-manager').find('a[href$=sm-about]').closest('li').addClass('current');
				jQuery('#toplevel_page_smart-manager').find('a[href$=sm-faqs]').closest('li').addClass('current');
				jQuery('#sa_smart_manager_beta_post_query_table').find('input[name="include_data"]').attr('checked', true);
			});
		</script>
		<?php

	}

	/**
	 * Hide other plugins' notices on the About page.
	 */
	public function admin_head() {

		if ( ! ( isset( $_GET['page'] ) && ( "smart-manager" === $_GET['page'] ) && ( isset( $_GET['landing-page'] ) ) ) ) {
			return;
		}
		?>
		<style type="text/css">
			.update-nag, .updated, .error {
				display: none;
			}
			/* No admin footer on the About and FAQ pages; also drop the space WordPress keeps for it. */
			body.wp-admin.smart-manager-dashboard #wpfooter {
				display: none !important;
			}
			body.wp-admin.smart-manager-dashboard #wpbody-content {
				padding-bottom: 0;
			}
			/* White page behind short content (e.g. Pro, with no offer section), so no grey strip shows at the bottom. */
			body.wp-admin.smart-manager-dashboard {
				background: #fff;
			}
			/* Feature notices sit in the page's column below the header: no extra margins. In the utilities layer to beat Tailwind's ml-4. */
			@layer utilities {
				body.wp-admin.smart-manager-dashboard .wrap .sm_feature_notice {
					margin: 0 !important;
				}
			}
		</style>
		<?php
	}

	/**
	 * Smart Manager's Support Form
	 */
	function smart_manager_support_ticket_content() {

		if ( !( isset( $_GET['page'] ) && ( "smart-manager" === $_GET['page'] ) && ( isset( $_GET['landing-page'] ) && "sm-faqs" === $_GET['landing-page'] ) ) ) {
			return;
		}

		global $smart_manager_beta;

		if (!wp_script_is('thickbox')) {
			if (!function_exists('add_thickbox')) {
				require_once ABSPATH . 'wp-includes/general-template.php';
			}
			add_thickbox();
		}

		if( !is_callable( array( $smart_manager_beta, 'get_latest_upgrade_class' ) ) ){
			return;
		}

		$latest_upgrade_class = $smart_manager_beta->get_latest_upgrade_class();

		if ( ! method_exists( $latest_upgrade_class, 'support_ticket_content' ) ) return;

		$plugin_data = get_plugin_data( self::$plugin_file );
		$license_key = get_site_option( self::$prefix.'_license_key' );

		$latest_upgrade_class::support_ticket_content( self::$prefix, self::$sku, $plugin_data, $license_key, 'smart-manager-for-wp-e-commerce' );
	}

	/**
	 * Output the About page with the "Know Smart Manager" tab open.
	 */
	public function about_screen() {
		$this->render_welcome_page( 'know' );
	}

	/**
	 * Output the About page with the "FAQs" tab open.
	 */
	public function faqs_screen() {
		$this->render_welcome_page( 'faq' );
	}

	/**
	 * Get the feature cards of the "Know Smart Manager" tab.
	 *
	 * @return array Cards with icon SVG path, title, text, YouTube video ID and whether the feature is Pro only.
	 */
	private function get_feature_cards() {
		return array(
			array(
				'icon'  => '<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>',
				'title' => __( 'Find any record', 'smart-manager-for-wp-e-commerce' ),
				'text'  => __( 'Keyword search, or AND / OR filters.', 'smart-manager-for-wp-e-commerce' ),
				'video' => '20iodFpP5ow',
				'pro'   => false,
			),
			array(
				'icon'  => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
				'title' => __( 'Edit in the grid', 'smart-manager-for-wp-e-commerce' ),
				'text'  => __( 'Prices, stock, status. No edit screens.', 'smart-manager-for-wp-e-commerce' ),
				'video' => 'BrvU6GD9pWU',
				'pro'   => false,
			),
			array(
				'icon'  => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16M15 4v16"/>',
				'title' => __( 'Pick your columns', 'smart-manager-for-wp-e-commerce' ),
				'text'  => __( 'Hide, show, sort. Your layout is saved.', 'smart-manager-for-wp-e-commerce' ),
				'video' => 'WHQtEsmPDbw',
				'pro'   => false,
			),
			array(
				'icon'  => '<path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14"/>',
				'title' => __( 'Delete in one click', 'smart-manager-for-wp-e-commerce' ),
				'text'  => __( 'Select rows or results, delete at once.', 'smart-manager-for-wp-e-commerce' ),
				'video' => 'e9bpXTPdSqc',
				'pro'   => false,
			),
			array(
				'icon'  => '<path d="M13 2 3 14h9l-1 8 10-12h-9z"/>',
				'title' => __( 'Unlimited bulk edit', 'smart-manager-for-wp-e-commerce' ),
				'text'  => __( 'Change hundreds of records at once.', 'smart-manager-for-wp-e-commerce' ),
				'video' => 'UnOG4sTvjCI',
				'pro'   => true,
			),
			array(
				'icon'  => '<path d="M12 3v12M7 10l5 5 5-5M5 21h14"/>',
				'title' => __( 'Export to CSV', 'smart-manager-for-wp-e-commerce' ),
				'text'  => __( 'Everything, or just your search results.', 'smart-manager-for-wp-e-commerce' ),
				'video' => 'GMgysSQw7_g',
				'pro'   => true,
			),
		);
	}

	/**
	 * Get the FAQs of the "FAQs" tab. Questions about upgrading are shown in Lite only.
	 *
	 * @param bool $is_lite True for Lite.
	 * @return array Two lists of questions and HTML answers: 'main' (always visible) and 'more' (under "More questions").
	 */
	private function get_faqs( $is_lite = true ) {
		$link = function( $url = '', $text = '', $new_tab = true ) {
			return '<a href="' . esc_url( $url ) . '"' . ( ( $new_tab ) ? ' target="_blank" rel="noopener"' : '' ) . '>' . esc_html( $text ) . '</a>';
		};
		$pricing_url = admin_url( 'admin.php?page=smart-manager-pricing' );
		$main        = array();
		if ( $is_lite ) {
			$main[] = array(
				'que' => __( 'What can I do in Lite?', 'smart-manager-for-wp-e-commerce' ),
				'ans' => esc_html__( 'Edit products, variations, orders, coupons, posts and custom fields in one grid. Lite also includes Advanced Search and filters, a stock log, and add, duplicate and delete. Inline editing saves 3 rows at once.', 'smart-manager-for-wp-e-commerce' ),
			);
		}
		$main[] = array(
			'que' => __( 'Smart Manager is empty?', 'smart-manager-for-wp-e-commerce' ),
			'ans' => sprintf(
				/* translators: 1: link to the changelog, 2: link to contact us */
				esc_html__( 'Make sure you are using the %1$s of Smart Manager. If the issue persists, temporarily deactivate all plugins except WooCommerce and Smart Manager and check again. If it goes away, reactivate the other plugins one by one to find the one that conflicts. Still stuck? %2$s.', 'smart-manager-for-wp-e-commerce' ),
				$link( 'https://www.storeapps.org/docs/smart-manager/changelog/?utm_source=sm&utm_medium=welcome_page&utm_campaign=sm_faqs', __( 'latest version', 'smart-manager-for-wp-e-commerce' ) ),
				$link( 'https://www.storeapps.org/support/contact-us/?utm_source=sm&utm_medium=welcome_page&utm_campaign=sm_faqs', __( 'Contact us', 'smart-manager-for-wp-e-commerce' ) )
			),
		);
		if ( $is_lite ) {
			$main[] = array(
				'que' => __( 'What does Pro add?', 'smart-manager-for-wp-e-commerce' ),
				'ans' => esc_html__( 'Unlimited bulk edit, edit history with undo, custom views, export to CSV and every post type, including subscriptions, bookings and memberships.', 'smart-manager-for-wp-e-commerce' ) . ' ' . $link( 'https://www.storeapps.org/docs/smart-manager/lite-vs-pro/?utm_source=sm&utm_medium=welcome_page&utm_campaign=sm_faqs', __( 'See all Pro features →', 'smart-manager-for-wp-e-commerce' ) ),
			);
		}
		$main[] = array(
			'que' => __( 'Is it safe? Can I undo a mistake?', 'smart-manager-for-wp-e-commerce' ),
			'ans' => ( $is_lite ) ? sprintf(
				/* translators: %s: link to the Go Pro page */
				esc_html__( 'Nothing changes until you click Save. Pro keeps an edit history, so you can undo a bulk edit in one click (%s). Before very large changes, we still recommend a backup.', 'smart-manager-for-wp-e-commerce' ),
				$link( add_query_arg( 'from', 'welcome_faq', $pricing_url ), __( 'see Pro', 'smart-manager-for-wp-e-commerce' ), false )
			) : esc_html__( 'Nothing changes until you click Save. Smart Manager keeps an edit history, so you can undo a bulk edit in one click. Before very large changes, we still recommend a backup.', 'smart-manager-for-wp-e-commerce' ),
		);
		$main[] = array(
			'que' => __( 'How to add columns to Smart Manager dashboard?', 'smart-manager-for-wp-e-commerce' ),
			'ans' => esc_html__( 'Use Manage Columns at the top of the grid to show, hide and sort columns.', 'smart-manager-for-wp-e-commerce' ) . ' ' . $link( 'https://www.storeapps.org/docs/smart-manager/how-to-show-hide-columns-in-dashboard/?utm_source=sm&utm_medium=welcome_page&utm_campaign=sm_faqs', __( 'See how', 'smart-manager-for-wp-e-commerce' ) ) . '.',
		);
		$main[] = array(
			'que' => __( 'How to manage any custom field of any custom plugin using Smart Manager?', 'smart-manager-for-wp-e-commerce' ),
			'ans' => esc_html__( 'Smart Manager finds custom fields from other plugins automatically, including ACF, Pods and Meta Box, and adds them as columns you can edit.', 'smart-manager-for-wp-e-commerce' ),
		);
		$main[] = array(
			'que' => __( 'Does it work with my other plugins?', 'smart-manager-for-wp-e-commerce' ),
			'ans' => esc_html__( 'Yes, with WooCommerce and popular add-ons such as Subscriptions, Bookings, Memberships, Product Add-Ons, Cost of Goods, Smart Coupons, Affiliate for WooCommerce, WPML, Yoast SEO, Rank Math, LifterLMS, Tutor LMS, Germanized, GiveWP and more. Fields from other plugins show up as columns too.', 'smart-manager-for-wp-e-commerce' ),
		);
		$main[] = array(
			'que' => __( 'Will it slow down my site? Does it handle large stores?', 'smart-manager-for-wp-e-commerce' ),
			'ans' => esc_html__( 'No. Smart Manager runs only in your admin area, and only when you open it. It never loads on your storefront, so your shoppers won’t notice a thing. Rows load a page at a time and search narrows things down first, so it stays fast even on stores with 10,000+ products.', 'smart-manager-for-wp-e-commerce' ),
		);

		$more = array();
		if ( $is_lite ) {
			$more[] = array(
				'que' => __( 'Is the renewal price the same? What if Pro isn’t right for me?', 'smart-manager-for-wp-e-commerce' ),
				'ans' => esc_html__( 'Yes, you renew at the price you paid. And if Pro isn’t right for you, you get a full refund within 30 days.', 'smart-manager-for-wp-e-commerce' ) . ' ' . $link( add_query_arg( 'from', 'welcome_faq', $pricing_url ), __( 'Get Pro →', 'smart-manager-for-wp-e-commerce' ), false ),
			);
			$more[] = array(
				'que' => __( 'What happens to my work when I upgrade?', 'smart-manager-for-wp-e-commerce' ),
				'ans' => esc_html__( 'Nothing changes. Pro adds its features on top of Lite, and your settings, columns and data stay as they are.', 'smart-manager-for-wp-e-commerce' ),
			);
			$more[] = array(
				'que' => __( 'How do I upgrade a Lite version to a Pro version?', 'smart-manager-for-wp-e-commerce' ),
				'ans' => sprintf(
					/* translators: %s: link to the Go Pro page */
					esc_html__( 'Pick a plan on the %s. Your discount is already applied there.', 'smart-manager-for-wp-e-commerce' ),
					$link( add_query_arg( 'from', 'welcome_faq_upgrade', $pricing_url ), __( 'Go Pro page', 'smart-manager-for-wp-e-commerce' ), false )
				),
			);
		}
		$more[] = array(
			'que' => __( 'Smart Manager search functionality not working', 'smart-manager-for-wp-e-commerce' ),
			'ans' => esc_html__( 'Deactivate and reactivate Smart Manager once, then try the search again.', 'smart-manager-for-wp-e-commerce' ),
		);
		$more[] = array(
			'que' => __( 'Updating variation parent price/sales price not working?', 'smart-manager-for-wp-e-commerce' ),
			'ans' => esc_html__( 'WooCommerce sets the price and sale price of a variation parent automatically, based on the prices of its variations. Edit the variations instead.', 'smart-manager-for-wp-e-commerce' ),
		);
		$more[] = array(
			'que' => __( 'I can’t find a way to do X...', 'smart-manager-for-wp-e-commerce' ),
			'ans' => sprintf(
				/* translators: %s: link to contact us */
				esc_html__( 'Smart Manager is actively developed. If you can’t find a feature or have a suggestion, %s. We’d love to hear from you.', 'smart-manager-for-wp-e-commerce' ),
				$link( 'https://www.storeapps.org/support/contact-us/?utm_source=sm&utm_medium=welcome_page&utm_campaign=sm_faqs', __( 'contact us', 'smart-manager-for-wp-e-commerce' ) )
			),
		);
		return array(
			'main' => $main,
			'more' => $more,
		);
	}

	/**
	 * Output one FAQ item.
	 *
	 * @param array $faq     Question and HTML answer.
	 * @param bool  $is_open True to show it open.
	 * @param bool  $is_last True to leave out the bottom border.
	 */
	private function render_faq( $faq = array(), $is_open = false, $is_last = false ) {
		if ( ( empty( $faq['que'] ) ) || ( empty( $faq['ans'] ) ) ) {
			return;
		}
		?>
		<details class="px-1 <?php echo ( $is_last ) ? '' : 'border-b border-gray-200'; ?>" <?php echo ( $is_open ) ? 'open' : ''; ?>>
			<summary class="py-4 text-base font-semibold text-gray-900 cursor-pointer"><?php echo esc_html( $faq['que'] ); ?></summary>
			<p class="m-0 mb-4 p-0 text-[15px] leading-relaxed text-gray-700 [&_a]:text-indigo-700 [&_a:hover]:text-indigo-900"><?php echo wp_kses_post( $faq['ans'] ); ?></p>
		</details>
		<?php
	}

	/**
	 * Output the About page: header, "Know Smart Manager" and "FAQs" tabs, the Pro offer (Lite) and the analytics opt-in.
	 *
	 * @param string $active_tab Tab to open: 'know' or 'faq'.
	 */
	private function render_welcome_page( $active_tab = 'know' ) {
		$is_lite      = ( ! ( ( defined( 'SMPRO' ) ) && ( true === SMPRO ) ) );
		$show_offer   = ( ( $is_lite ) && ( ! ( ( defined( 'SA_OFFER_VISIBLE' ) ) && ( true === SA_OFFER_VISIBLE ) ) ) && ( is_callable( array( 'Smart_Manager', 'get_lite_offer_params' ) ) ) );
		$offer_params = ( $show_offer ) ? Smart_Manager::get_lite_offer_params() : array();
		$is_live      = ( ! empty( $offer_params['is_sale_live'] ) );
		$is_know      = ( 'faq' !== $active_tab );
		$faqs         = $this->get_faqs( $is_lite );
		$show_optin   = ( ( is_callable( array( 'Smart_Manager', 'should_ask_analytics_optin' ) ) ) && ( Smart_Manager::should_ask_analytics_optin() ) );
		// Tab classes, swapped by the script below when a tab is clicked.
		$active_tab_classes   = 'bg-white text-gray-900 border-b-white -mb-px';
		$inactive_tab_classes = 'bg-gray-100 text-gray-600';
		$tab_classes          = 'min-h-11 px-5 py-3 border border-gray-200 rounded-t-[10px] text-base font-semibold cursor-pointer focus:shadow-none';
		$nav_link_classes     = 'inline-flex items-center gap-2 min-h-11 font-medium text-gray-800 no-underline hover:text-indigo-700 focus:shadow-none';
		$offer_button_classes = 'flex items-center justify-center gap-2 box-border px-[22px] py-3.5 rounded-[10px] bg-yellow-400 text-base font-bold text-gray-900 no-underline hover:bg-yellow-500 hover:text-gray-900 focus:text-gray-900 focus:shadow-none';
		$check_icon           = '<svg aria-hidden="true" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#4F46E5" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>';
		?>
		<div class="wrap m-0 -ml-5 bg-[linear-gradient(180deg,#F5F3FF_0,#FFFFFF_360px)] text-gray-900">
			<div class="flex flex-col gap-7 max-w-[1440px] min-h-[calc(100vh-var(--wp-admin--admin-bar--height,32px))] mx-auto px-6 pt-5 pb-6">

				<div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
					<div class="flex items-center gap-3.5">
						<svg role="img" aria-label="StoreApps" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 70" class="block h-[34px] w-auto"><path fill="#5950ec" d="M79.44 22.2L73 10.87v-.08A7.74 7.74 0 0 0 66.29 7H27.68A7.72 7.72 0 0 0 21 10.79l-.05.08-6.42 11.33c-3.25 5.8-1.09 13.6 4.21 16.08v23.51A1.22 1.22 0 0 0 20 63h54a1.22 1.22 0 0 0 1.22-1.21V38.28C80.54 35.8 82.71 28 79.44 22.2zM56 38.37a12.33 12.33 0 0 1 1.6 3.33 13 13 0 0 1 .47 3.51 10 10 0 0 1-.93 4.25 9.8 9.8 0 0 1-2.75 3.47 13.33 13.33 0 0 1-4.5 2.37 17.8 17.8 0 0 1-4 .78v-.11c3.07-.66 3.72-4.56 1.93-6.57a4.22 4.22 0 0 0-.65-.76 18.67 18.67 0 0 0-1.81-1.86c-.83-.77-2-1.73-3.37-2.88a85.22 85.22 0 0 1-6.7-5.85A36 36 0 0 1 32.47 35h8.36A21.7 21.7 0 0 1 38 31.53a12.54 12.54 0 0 1-1.57-3.33 13 13 0 0 1-.46-3.51 10.09 10.09 0 0 1 .92-4.25 9.91 9.91 0 0 1 2.7-3.44 13.52 13.52 0 0 1 4.5-2.37 16.12 16.12 0 0 1 3.11-.67h.92c-3.07.66-3.71 4.56-1.92 6.57a3.86 3.86 0 0 0 .65.76 10.58 10.58 0 0 0 .83.92c.29.29.61.61 1 .95.84.77 2 1.72 3.38 2.87a84.82 84.82 0 0 1 6.69 5.85 38 38 0 0 1 2.8 3.1h-8.39A21.7 21.7 0 0 1 56 38.37z"/><path fill="#161e2e" d="M116.64 33.92h-5.32c0-1.11-1.31-2.62-3.59-2.62-1.6 0-3.56.72-3.56 2 0 1.07 1.47 1.5 4.6 2.32 3.5.91 8.43 2.09 8.43 7 0 4.24-3.72 6.89-8.92 6.89-7 0-9.86-4.7-9.86-8.17h5.32s.43 3.53 4.84 3.53c2.38 0 3.26-1 3.26-2 0-1.4-1.86-1.89-3.92-2.38-3.33-.79-9.18-2-9.18-7 0-4.05 4-7.06 9.05-7.06 5.78.07 8.85 4.02 8.85 7.49zm23.03-2.06h-7.87v17.25h-5.42V31.86h-7.88v-5h21.17zM163.19 38a11.47 11.47 0 1 1-11.47-11.5A11.51 11.51 0 0 1 163.19 38zm-18 0a6.53 6.53 0 1 0 6.56-6.5 6.53 6.53 0 0 0-6.59 6.5zM185 35.22a8 8 0 0 1-3.95 7.19l4.57 6.7H179l-3.34-5.52h-3.92v5.52h-5.35V26.89h10.74c4.51 0 7.87 3.5 7.87 8.33zm-13.3-3.36v6.76h4.61a3.38 3.38 0 0 0 0-6.76zm34.47-4.97v5h-11.66v3.82h9.73v4.64h-9.73v3.82h11.66v5h-17V26.89zm27.99 18.75h-10.71L222 49.11h-5.7l9.5-22.22h6l9.54 22.22h-5.74zm-1.86-4.37L228.84 33l-3.53 8.3zm30.83-5.82c0 4.38-2.77 8.63-8.46 8.63h-4.83v5h-5.39V26.89h10.26c5.68 0 8.42 4.25 8.42 8.56zm-13.29-3.59v7.28h4.25a3.36 3.36 0 0 0 3.62-3.69 3.32 3.32 0 0 0-3.62-3.59zm35.6 3.59c0 4.38-2.77 8.63-8.46 8.63h-4.83v5h-5.39V26.89H277c5.7 0 8.44 4.25 8.44 8.56zm-13.29-3.59v7.28h4.24a3.36 3.36 0 0 0 3.61-3.69 3.32 3.32 0 0 0-3.63-3.59zm34.29 2.06h-5.32c0-1.11-1.31-2.62-3.59-2.62-1.6 0-3.56.72-3.56 2 0 1.07 1.47 1.5 4.6 2.32 3.5.91 8.43 2.09 8.43 7 0 4.24-3.72 6.89-8.92 6.89-6.95 0-9.86-4.7-9.86-8.17h5.32s.43 3.53 4.84 3.53c2.38 0 3.26-1 3.26-2 0-1.4-1.86-1.89-3.92-2.38-3.33-.79-9.17-2-9.17-7 0-4.05 4-7.06 9-7.06 5.82.07 8.89 4.02 8.89 7.49z"/></svg>
						<span class="w-px h-[26px] bg-gray-300" aria-hidden="true"></span>
						<span class="text-xl font-bold"><?php echo esc_html__( 'Smart Manager', 'smart-manager-for-wp-e-commerce' ); ?></span>
						<?php if ( $is_lite ) { ?>
							<span class="px-2 py-0.5 rounded-md bg-gray-100 border border-gray-200 text-xs font-bold tracking-[0.06em] text-gray-600"><?php echo esc_html_x( 'LITE', 'plugin edition', 'smart-manager-for-wp-e-commerce' ); ?></span>
						<?php } else { ?>
							<span class="px-2 py-0.5 rounded-md bg-violet-600 text-xs font-bold tracking-[0.06em] text-white"><?php echo esc_html_x( 'PRO', 'plugin edition', 'smart-manager-for-wp-e-commerce' ); ?></span>
						<?php } ?>
					</div>
					<nav class="flex flex-wrap gap-x-7 gap-y-1 text-[15px]" aria-label="<?php echo esc_attr__( 'Help', 'smart-manager-for-wp-e-commerce' ); ?>">
						<a class="<?php echo esc_attr( $nav_link_classes ); ?>" href="<?php echo esc_url( defined( 'SM_CALENDLY_URL' ) ? SM_CALENDLY_URL : 'https://calendly.com/storeapps/15min?utm_source=sm&utm_medium=in_app' ); ?>" target="_blank" rel="noopener"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18"/></svg><?php echo esc_html__( 'Book a call', 'smart-manager-for-wp-e-commerce' ); ?></a>
						<a class="<?php echo esc_attr( $nav_link_classes ); ?>" href="https://www.storeapps.org/docs/smart-manager/?utm_source=sm&amp;utm_medium=welcome_page&amp;utm_campaign=view_docs" target="_blank" rel="noopener"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 5h7a3 3 0 0 1 3 3v12a2 2 0 0 0-2-2H2zM22 5h-7a3 3 0 0 0-3 3v12a2 2 0 0 1 2-2h8z"/></svg><?php echo esc_html__( 'Docs', 'smart-manager-for-wp-e-commerce' ); ?></a>
						<?php if ( $is_lite ) { ?>
							<a class="<?php echo esc_attr( $nav_link_classes ); ?>" href="https://wordpress.org/support/plugin/smart-manager-for-wp-e-commerce/" target="_blank" rel="noopener"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 2.5-3 4M12 17h.01"/></svg><?php echo esc_html__( 'Support forum', 'smart-manager-for-wp-e-commerce' ); ?></a>
						<?php } else { ?>
							<a class="<?php echo esc_attr( $nav_link_classes ); ?>" href="https://www.storeapps.org/support/contact-us/?utm_source=sm&amp;utm_medium=welcome_page&amp;utm_campaign=view_docs" target="_blank" rel="noopener"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 2.5-3 4M12 17h.01"/></svg><?php echo esc_html__( 'Contact support', 'smart-manager-for-wp-e-commerce' ); ?></a>
						<?php } ?>
					</nav>
				</div>
				<?php // WordPress moves admin notices right after this, so they show below the header. Hidden, so it adds no gap. ?>
				<hr class="wp-header-end hidden">
				<?php
				// Feature notices are printed here, not on admin_notices, so they don't load above the header and then jump down.
				if ( $is_know ) {
					if ( is_callable( array( 'Smart_Manager', 'display_wsm_stock_log_import_notice' ) ) ) {
						Smart_Manager::display_wsm_stock_log_import_notice();
					}
					if ( is_callable( array( 'Smart_Manager', 'display_connect_ai_agents_notice' ) ) ) {
						Smart_Manager::display_connect_ai_agents_notice();
					}
				}
				?>

				<div class="flex flex-col gap-2">
					<span class="text-[15px] font-semibold text-indigo-700"><?php echo esc_html__( 'Thanks for installing Smart Manager!', 'smart-manager-for-wp-e-commerce' ); ?></span>
					<div class="flex flex-wrap items-center gap-x-6 gap-y-3">
						<h1 class="m-0 p-0 text-4xl leading-[1.15] font-extrabold tracking-tight text-gray-900"><?php echo esc_html__( 'Your whole store in one spreadsheet.', 'smart-manager-for-wp-e-commerce' ); ?></h1>
						<a class="inline-flex items-center gap-2 px-[22px] py-3.5 rounded-[10px] bg-indigo-600 text-base font-bold text-white no-underline whitespace-nowrap hover:bg-indigo-700 hover:text-white focus:text-white focus:shadow-none" href="<?php echo esc_url( $this->sm_redirect_url ); ?>"><?php echo esc_html__( 'Start editing your store →', 'smart-manager-for-wp-e-commerce' ); ?></a>
					</div>
					<p class="m-0 p-0 text-lg text-gray-600"><?php echo esc_html__( 'Make your first edit in under a minute.', 'smart-manager-for-wp-e-commerce' ); ?></p>
				</div>

				<div id="sm_welcome_tabs" class="flex flex-col">
					<div class="flex gap-1.5" role="tablist">
						<button type="button" role="tab" id="sm_welcome_tab_know" aria-controls="sm_welcome_panel_know" aria-selected="<?php echo ( $is_know ) ? 'true' : 'false'; ?>" class="<?php echo esc_attr( $tab_classes . ' ' . ( ( $is_know ) ? $active_tab_classes : $inactive_tab_classes ) ); ?>"><?php echo esc_html__( 'Know Smart Manager', 'smart-manager-for-wp-e-commerce' ); ?></button>
						<button type="button" role="tab" id="sm_welcome_tab_faq" aria-controls="sm_welcome_panel_faq" aria-selected="<?php echo ( $is_know ) ? 'false' : 'true'; ?>" class="<?php echo esc_attr( $tab_classes . ' ' . ( ( $is_know ) ? $inactive_tab_classes : $active_tab_classes ) ); ?>"><?php echo esc_html__( 'FAQs', 'smart-manager-for-wp-e-commerce' ); ?></button>
					</div>
					<div class="p-6 bg-white border border-gray-200 rounded-[0_14px_14px_14px]">
						<div id="sm_welcome_panel_know" role="tabpanel" aria-labelledby="sm_welcome_tab_know" <?php echo ( $is_know ) ? '' : 'hidden'; ?>>
							<p class="m-0 mb-5 p-0 text-base leading-relaxed text-gray-700">
								<?php
								echo wp_kses_post(
									sprintf(
										/* translators: %s: name of the first video to watch */
										esc_html__( 'Short videos, a couple of minutes each. Start with %s.', 'smart-manager-for-wp-e-commerce' ),
										'<strong class="text-gray-900">' . esc_html__( 'Edit in the grid', 'smart-manager-for-wp-e-commerce' ) . '</strong>'
									)
								);
								?>
							</p>
							<div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
								<?php foreach ( $this->get_feature_cards() as $card ) { ?>
									<?php $is_pro_card = ( ( $is_lite ) && ( ! empty( $card['pro'] ) ) ); ?>
									<div class="flex items-start gap-3 p-4 bg-white border rounded-[14px] <?php echo ( $is_pro_card ) ? 'border-violet-300' : 'border-gray-200'; ?>">
										<span class="flex flex-none items-center justify-center w-[38px] h-[38px] rounded-[10px] bg-violet-100 text-violet-700"><svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?php echo $card['icon']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG paths defined above. ?></svg></span>
										<div class="flex flex-col gap-1 grow min-w-0">
											<h3 class="flex flex-wrap items-center gap-x-2 gap-y-1 m-0 p-0 text-base font-bold leading-snug text-gray-900">
												<?php echo esc_html( $card['title'] ); ?>
												<?php if ( $is_pro_card ) { ?>
													<span class="px-2 py-0.5 rounded-full bg-violet-600 text-[11px] font-bold text-white whitespace-nowrap"><?php echo esc_html_x( 'PRO', 'feature badge', 'smart-manager-for-wp-e-commerce' ); ?></span>
												<?php } ?>
											</h3>
											<p class="m-0 p-0 text-sm leading-normal text-gray-600"><?php echo esc_html( $card['text'] ); ?></p>
										</div>
										<button type="button" class="relative flex-none w-26 aspect-video p-0 border-0 rounded-lg bg-violet-100 overflow-hidden cursor-pointer focus:shadow-none focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600" data-sm-video="<?php echo esc_attr( $card['video'] ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: video title */ __( 'Play video: %s', 'smart-manager-for-wp-e-commerce' ), $card['title'] ) ); ?>">
											<img class="block w-full h-full object-cover" src="<?php echo esc_url( 'https://i.ytimg.com/vi/' . $card['video'] . '/mqdefault.jpg' ); ?>" alt="" loading="lazy">
											<span class="absolute inset-0 flex items-center justify-center"><span class="flex items-center justify-center w-7 h-7 rounded-full bg-indigo-600/90"><svg aria-hidden="true" width="12" height="12" viewBox="0 0 24 24" fill="#fff"><path d="M8 5v14l11-7z"/></svg></span></span>
										</button>
									</div>
								<?php } ?>
							</div>
						</div>
						<div id="sm_welcome_panel_faq" role="tabpanel" aria-labelledby="sm_welcome_tab_faq" <?php echo ( $is_know ) ? 'hidden' : ''; ?>>
							<div class="max-w-[860px]">
								<?php
								foreach ( $faqs['main'] as $index => $faq ) {
									$this->render_faq( $faq, ( 0 === $index ) );
								}
								?>
								<?php if ( ! empty( $faqs['more'] ) ) { ?>
									<details class="px-1">
										<summary class="py-4 text-[15px] font-bold text-indigo-700 cursor-pointer"><?php echo esc_html( sprintf( /* translators: %d: number of questions */ __( 'More questions (%d) →', 'smart-manager-for-wp-e-commerce' ), count( $faqs['more'] ) ) ); ?></summary>
										<div class="pl-3 border-l-2 border-violet-100">
											<?php
											foreach ( $faqs['more'] as $index => $faq ) {
												$this->render_faq( $faq, false, ( ( count( $faqs['more'] ) - 1 ) === $index ) );
											}
											?>
										</div>
									</details>
								<?php } ?>
							</div>
						</div>
					</div>
				</div>

				<?php if ( $show_offer ) { ?>
					<section id="pro-offer" class="relative flex flex-wrap items-stretch gap-x-7 bg-violet-50 border border-violet-200 rounded-2xl overflow-hidden" aria-label="<?php echo esc_attr__( 'Smart Manager Pro offer', 'smart-manager-for-wp-e-commerce' ); ?>">
						<div class="flex flex-none flex-col items-center justify-center gap-2 w-65 box-border px-3.5 py-5 border-r border-indigo-100 text-center">
							<?php if ( $is_live ) { ?>
								<span class="flex flex-col items-center gap-2" data-sm-offer-state="live">
									<span class="text-[26px] font-extrabold leading-none text-indigo-600"><?php echo esc_html_x( '50% OFF', 'offer banner', 'smart-manager-for-wp-e-commerce' ); ?></span>
									<span class="text-[11px] font-bold tracking-[0.06em] uppercase text-gray-600"><?php echo esc_html_x( 'Offer ends in', 'offer banner', 'smart-manager-for-wp-e-commerce' ); ?></span>
									<?php echo Smart_Manager::get_lite_offer_timer_html( $offer_params['sale_seconds_left'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the method. ?>
								</span>
							<?php } ?>
							<span class="flex flex-col items-center gap-2" data-sm-offer-state="ended" <?php echo ( $is_live ) ? 'hidden' : ''; ?>>
								<span class="text-[26px] font-extrabold leading-none text-indigo-600"><?php echo esc_html_x( '25% OFF', 'offer banner', 'smart-manager-for-wp-e-commerce' ); ?></span>
								<span class="text-[13px] font-semibold leading-snug text-gray-700">
									<?php if ( ! empty( $offer_params['timer_started'] ) ) { ?>
										<?php echo esc_html_x( 'You missed the 50% OFF?', 'offer banner', 'smart-manager-for-wp-e-commerce' ); ?><br>
									<?php } ?>
									<?php echo esc_html_x( 'Don’t pay full price.', 'offer banner', 'smart-manager-for-wp-e-commerce' ); ?>
								</span>
							</span>
						</div>
						<div class="flex flex-col gap-2.5 grow shrink basis-[400px] min-w-0 self-center py-[22px]">
							<h2 class="m-0 p-0 text-[28px] font-extrabold leading-tight tracking-tight text-gray-900"><?php echo esc_html_x( 'Bulk edit anything, in one go.', 'offer banner', 'smart-manager-for-wp-e-commerce' ); ?></h2>
							<p class="m-0 p-0 text-[15px] leading-normal text-gray-700"><?php echo esc_html__( 'Products, orders, coupons, users, even custom fields.', 'smart-manager-for-wp-e-commerce' ); ?></p>
							<div class="grid grid-cols-[repeat(2,max-content)] gap-x-7 gap-y-1.5 text-sm font-semibold text-gray-800">
								<span class="inline-flex items-center gap-1.5"><?php echo $check_icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?><?php echo esc_html__( 'Unlimited bulk edit', 'smart-manager-for-wp-e-commerce' ); ?></span>
								<span class="inline-flex items-center gap-1.5"><?php echo $check_icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?><?php echo esc_html__( 'Edit history and undo', 'smart-manager-for-wp-e-commerce' ); ?></span>
								<span class="inline-flex items-center gap-1.5"><?php echo $check_icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?><?php echo esc_html__( 'Export to CSV', 'smart-manager-for-wp-e-commerce' ); ?></span>
								<span class="inline-flex items-center gap-1.5"><?php echo $check_icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?><?php echo esc_html__( 'Custom views', 'smart-manager-for-wp-e-commerce' ); ?></span>
							</div>
						</div>
						<div class="flex flex-none flex-col w-75 box-border self-center py-[22px] pr-6 text-center">
							<?php if ( $is_live ) { ?>
								<span class="flex flex-col gap-2" data-sm-offer-state="live">
									<a class="<?php echo esc_attr( $offer_button_classes ); ?>" href="<?php echo esc_url( Smart_Manager::get_lite_offer_checkout_url( $offer_params, true, 'welcome' ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( sprintf( /* translators: %s: price */ _x( 'Get Pro for %s/yr', 'offer banner', 'smart-manager-for-wp-e-commerce' ), '$99' ) ); ?></a>
									<span class="text-[13px] text-gray-600"><s class="text-gray-500">$199</s> &middot; <?php echo esc_html( sprintf( /* translators: %s: price after the offer */ _x( 'then %s/yr after the timer', 'offer banner', 'smart-manager-for-wp-e-commerce' ), '$149' ) ); ?></span>
									<span class="text-xs text-gray-500"><?php echo esc_html__( 'Same price at renewal · 30-day refund', 'smart-manager-for-wp-e-commerce' ); ?></span>
								</span>
							<?php } ?>
							<span class="flex flex-col gap-2" data-sm-offer-state="ended" <?php echo ( $is_live ) ? 'hidden' : ''; ?>>
								<a class="<?php echo esc_attr( $offer_button_classes ); ?>" href="<?php echo esc_url( Smart_Manager::get_lite_offer_checkout_url( $offer_params, false, 'welcome' ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( sprintf( /* translators: %s: price */ _x( 'Get Pro for %s/yr', 'offer banner', 'smart-manager-for-wp-e-commerce' ), '$149' ) ); ?></a>
								<span class="text-sm text-gray-600"><s class="text-gray-500">$199</s> <strong class="text-gray-900">$149</strong><?php echo esc_html_x( '/yr', 'offer banner price', 'smart-manager-for-wp-e-commerce' ); ?></span>
								<span class="text-xs text-gray-500"><?php echo esc_html__( 'Same price at renewal · 30-day refund', 'smart-manager-for-wp-e-commerce' ); ?></span>
							</span>
						</div>
					</section>
				<?php } ?>

				<div class="flex flex-wrap items-center gap-x-6 gap-y-2 mt-auto pt-[18px] border-t border-gray-200 text-[13px] text-gray-500">
					<?php if ( $show_optin ) { ?>
						<span id="sm_welcome_optin">
							<?php echo esc_html__( 'Share anonymous usage data?', 'smart-manager-for-wp-e-commerce' ); ?>
							<a href="#" class="text-indigo-700 hover:text-indigo-900 focus:shadow-none" data-sm-optin="enable"><?php echo esc_html__( 'Yes, I’m in', 'smart-manager-for-wp-e-commerce' ); ?></a>
							&middot;
							<a href="#" class="text-gray-500 hover:text-gray-700 focus:shadow-none" data-sm-optin="dismiss"><?php echo esc_html__( 'No thanks', 'smart-manager-for-wp-e-commerce' ); ?></a>
							&middot;
							<a href="https://www.storeapps.org/docs/smart-manager/telemetry-privacy/?utm_source=sm&amp;utm_medium=welcome_page&amp;utm_campaign=telemetry_privacy" class="text-gray-500 hover:text-gray-700 focus:shadow-none" target="_blank" rel="noopener"><?php echo esc_html__( 'What’s shared', 'smart-manager-for-wp-e-commerce' ); ?></a>
						</span>
					<?php } ?>
					<a href="<?php echo esc_url( ( defined( 'SM_REVIEW_URL' ) ) ? SM_REVIEW_URL : 'https://wordpress.org/support/plugin/smart-manager-for-wp-e-commerce/reviews/?filter=5#new-post' ); ?>" class="group inline-flex items-center gap-2 ml-auto text-gray-500 no-underline hover:text-gray-800 focus:shadow-none" target="_blank" rel="noopener">
						<?php echo esc_html__( 'Enjoying Smart Manager?', 'smart-manager-for-wp-e-commerce' ); ?>
						<span class="inline-flex gap-0.5 text-amber-400" aria-hidden="true"><?php echo str_repeat( '<svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01z"/></svg>', 5 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?></span>
						<span class="font-semibold text-indigo-700 underline group-hover:text-indigo-900"><?php echo esc_html__( 'Rate us', 'smart-manager-for-wp-e-commerce' ); ?></span>
					</a>
				</div>

			</div>
		</div>
		<script type="text/javascript">
			(function() {
				// Tabs.
				let activeClasses = <?php echo wp_json_encode( explode( ' ', $active_tab_classes ) ); ?>;
				let inactiveClasses = <?php echo wp_json_encode( explode( ' ', $inactive_tab_classes ) ); ?>;
				let tabs = document.querySelectorAll('#sm_welcome_tabs [role="tab"]');
				tabs.forEach(function(tab) {
					tab.addEventListener('click', function() {
						tabs.forEach(function(item) {
							let isActive = (item === tab);
							item.setAttribute('aria-selected', isActive ? 'true' : 'false');
							item.classList.remove.apply(item.classList, isActive ? inactiveClasses : activeClasses);
							item.classList.add.apply(item.classList, isActive ? activeClasses : inactiveClasses);
							document.getElementById(item.getAttribute('aria-controls')).hidden = !isActive;
						});
					});
				});
				// Analytics opt-in: same AJAX action as the opt-in notice.
				document.querySelectorAll('[data-sm-optin]').forEach(function(link) {
					link.addEventListener('click', function(e) {
						e.preventDefault();
						let optin = document.getElementById('sm_welcome_optin');
						if (optin) {
							optin.remove();
						}
						let data = new URLSearchParams({ action: 'sa_sm_analytics_optin_action', choice: link.getAttribute('data-sm-optin'), security: '<?php echo esc_js( wp_create_nonce( 'sa_sm_analytics_optin_nonce' ) ); ?>' });
						fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: data });
					});
				});
			})();
		</script>
		<?php
		if ( is_callable( array( 'Smart_Manager', 'get_video_overlay_html' ) ) ) {
			echo Smart_Manager::get_video_overlay_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the method.
		}
		if ( ( $is_live ) && ( is_callable( array( 'Smart_Manager', 'get_lite_offer_timer_script' ) ) ) ) {
			echo Smart_Manager::get_lite_offer_timer_script(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static script.
		}
	}

	/**
	 * Sends user to the welcome page on first activation.
	 */
	public function smart_manager_welcome() {

		if ( ! get_transient( '_sm_activation_redirect' ) ) {
			return;
		}
		
		// Delete the redirect transient
		delete_transient( '_sm_activation_redirect' );

		wp_redirect( admin_url( 'admin.php?page=smart-manager&landing-page=sm-about' ) );
		
		exit;

	}
}

$GLOBALS['smart_manager_admin_welcome'] = new Smart_Manager_Admin_Welcome();
