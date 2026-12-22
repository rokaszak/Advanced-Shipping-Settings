<?php
namespace ASS;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core initialization class (Singleton).
 */
class Plugin_Core {

	private static $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->define_constants();
		$this->includes();
		$this->init_hooks();
	}

	private function define_constants(): void {
		if ( ! defined( 'ASS_VERSION' ) ) {
			define( 'ASS_VERSION', '1.7.26' );
		}	
		if ( ! defined( 'ASS_PATH' ) ) {
			define( 'ASS_PATH', plugin_dir_path( dirname( __FILE__ ) ) );
		}
		if ( ! defined( 'ASS_URL' ) ) {
			define( 'ASS_URL', plugin_dir_url( dirname( __FILE__ ) ) );
		}
	}

	private function includes(): void {
		require_once ASS_PATH . 'includes/helper-functions.php';
		require_once ASS_PATH . 'includes/class-hooks.php';
		require_once ASS_PATH . 'includes/class-settings-manager.php';
		require_once ASS_PATH . 'includes/class-date-calculator.php';
		require_once ASS_PATH . 'includes/class-shipping-filter.php';
		require_once ASS_PATH . 'includes/class-checkout-handler.php';
		require_once ASS_PATH . 'includes/class-order-meta-handler.php';
		require_once ASS_PATH . 'includes/class-order-display-handler.php';
		require_once ASS_PATH . 'includes/class-shortcode-handler.php';
		require_once ASS_PATH . 'includes/class-pickup-shipping-method.php';
		require_once ASS_PATH . 'includes/class-widget-handler.php';
		require_once ASS_PATH . 'includes/class-pickup-helper.php';
		require_once ASS_PATH . 'includes/class-bus-stations.php';
		require_once ASS_PATH . 'includes/class-qr-encoder.php';
		require_once ASS_PATH . 'includes/class-pickup-code.php';
		require_once ASS_PATH . 'includes/class-sms-text.php';
		require_once ASS_PATH . 'includes/class-bulkgate-client.php';
		require_once ASS_PATH . 'includes/class-pickup-sms.php';
		require_once ASS_PATH . 'includes/class-pickup-rest-api.php';
		require_once ASS_PATH . 'includes/emails/class-email-ready-for-pickup-texts.php';
		require_once ASS_PATH . 'includes/class-ready-for-pickup.php';
		require_once ASS_PATH . 'includes/class-missed-pickup.php';
		require_once ASS_PATH . 'includes/class-email-shipping-card.php';

		if ( is_admin() ) {
			require_once ASS_PATH . 'admin/class-admin-menu.php';
			require_once ASS_PATH . 'admin/class-shipping-rules-page.php';
			require_once ASS_PATH . 'admin/class-plugin-settings-page.php';
			require_once ASS_PATH . 'admin/class-pickup-locations-page.php';
			require_once ASS_PATH . 'admin/class-widgets-page.php';
			require_once ASS_PATH . 'admin/class-pickup-settings-page.php';
			require_once ASS_PATH . 'admin/class-pickup-orders-page.php';
			require_once ASS_PATH . 'admin/class-pickup-dialog.php';
			require_once ASS_PATH . 'admin/class-missed-pickup-admin.php';
		}
	}

	private function init_hooks(): void {
		add_action( 'init', [ $this, 'register_shortcodes' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_frontend_assets' ] );
		
		if ( is_admin() ) {
			add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );
		}

		// Initialize components
		Hooks::instance(); // Handles shipping filtering and checkout validation
		Settings_Manager::instance();
		Date_Calculator::instance();
		Checkout_Handler::instance();
		Order_Meta_Handler::instance();
		Order_Display_Handler::instance();
		Shortcode_Handler::instance();
		Widget_Handler::instance();
		Ready_For_Pickup::instance();
		Pickup_Code::instance();
		Pickup_Rest_Api::instance();
		Missed_Pickup::instance();
		Email_Shipping_Card::instance();

		if ( is_admin() ) {
			Admin_Menu::instance();
			Shipping_Rules_Page::instance();
			Plugin_Settings_Page::instance();
			Pickup_Locations_Page::instance();
			Widgets_Page::instance();
			Pickup_Settings_Page::instance();
			Pickup_Orders_Page::instance();
			Pickup_Dialog::instance();
			Missed_Pickup_Admin::instance();
		}
	}

	public function register_shortcodes(): void {
		add_shortcode( 'advanced_shipping_info', [ Shortcode_Handler::instance(), 'render_shortcode' ] );
		add_shortcode( 'ass_free_shipping_widget', [ Shortcode_Handler::instance(), 'render_free_shipping_widget' ] );
	}

	public function enqueue_frontend_assets(): void {
		wp_enqueue_style( 'ass-frontend-styles', ASS_URL . 'assets/css/frontend-styles.css', [], ASS_VERSION );

		$widget_settings = Settings_Manager::instance()->get_widget_settings();
		$is_product = function_exists( 'is_product' ) && is_product();
		$is_checkout = function_exists( 'is_checkout' ) && is_checkout();

		if (
			( ! empty( $widget_settings['shortcode_countdown_enabled'] ) && $is_product ) ||
			( ! empty( $widget_settings['checkout_countdown_enabled'] ) && $is_checkout )
		) {
			wp_enqueue_script( 'ass-countdown', ASS_URL . 'assets/js/ass-countdown.js', [], ASS_VERSION, true );
		}
		
		if ( $is_checkout ) {
			wp_enqueue_script( 'ass-checkout-date-selector', ASS_URL . 'assets/js/checkout-date-selector.js', [ 'jquery', 'wc-checkout' ], ASS_VERSION, true );
			wp_enqueue_script( 'ass-checkout-update', ASS_URL . 'assets/js/checkout-update.js', [ 'jquery', 'wc-checkout' ], ASS_VERSION, true );
		}
	}

	public function enqueue_admin_assets(): void {
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		
		// Enqueue admin styles on plugin pages
		if ( 'advanced-shipping-settings' === $page || 'advanced-shipping-settings-config' === $page || 'advanced-shipping-settings-widgets' === $page ) {
			wp_enqueue_style( 'ass-admin-styles', ASS_URL . 'admin/css/admin-styles.css', [ 'woocommerce_admin_styles' ], ASS_VERSION );
		}
		
		// Enqueue sortable, flatpickr, and JS on rules page
		if ( 'advanced-shipping-settings' === $page ) {
			wp_enqueue_style( 'flatpickr', 'https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css', [], '4.6.13' );
			wp_enqueue_script( 'sortable', 'https://cdn.jsdelivr.net/npm/sortablejs@latest/Sortable.min.js', [], '1.15.0', true );
			wp_enqueue_script( 'flatpickr', 'https://cdn.jsdelivr.net/npm/flatpickr', [], '4.6.13', true );
			wp_enqueue_script( 'ass-shipping-rules-admin', ASS_URL . 'admin/js/shipping-rules-admin.js', [ 'sortable', 'flatpickr', 'jquery' ], ASS_VERSION, true );
			wp_localize_script( 'ass-shipping-rules-admin', 'assSavedStatusTips', [
				'saved'    => __( 'Saved', 'advanced-shipping-settings' ),
				'unsaved'  => __( 'Unsaved', 'advanced-shipping-settings' ),
				'modified' => __( 'Unsaved changes', 'advanced-shipping-settings' ),
			] );
			wp_localize_script( 'ass-shipping-rules-admin', 'assVisibilityLabels', [
				'not_shown'  => __( 'This date is not shown to clients.', 'advanced-shipping-settings' ),
				'shown_until' => __( 'This date is shown to clients until: %s', 'advanced-shipping-settings' ),
			] );
		}
		
		// Enqueue media and JS on settings and pickup pages
		if ( 'advanced-shipping-settings-config' === $page || 'advanced-shipping-settings-pickup' === $page ) {
			wp_enqueue_media();
			wp_enqueue_script( 'ass-settings-admin', ASS_URL . 'admin/js/shipping-rules-admin.js', [ 'jquery' ], ASS_VERSION, true );
		}
	}
}

