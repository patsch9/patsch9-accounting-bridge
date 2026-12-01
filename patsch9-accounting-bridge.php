<?php
/**
 * Plugin Name: Patsch9 Accounting Bridge for WooCommerce
 * Plugin URI: https://github.com/patsch9/patsch9-accounting-bridge
 * Description: Automatic Lexware Office invoices from WooCommerce orders with synchronization and customer account integration.
 * Version: 2026.12.1
 * Author: Patrick Schmidt
 * Author URI: https://github.com/patsch9
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: patsch9-accounting-bridge
 * Domain Path: /languages
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * WC requires at least: 10.9.4
 * WC tested up to: 11.3.1
 * Requires Plugins: woocommerce
 */
/*
 * Hinweis: Dies ist ein inoffizielles Plugin und steht in keiner Verbindung zur Haufe-Lexware GmbH & Co. KG. Lexware® ist eine eingetragene Marke der Haufe-Lexware GmbH & Co. KG.
 */

// Verhindere direkten Zugriff
if (!defined('ABSPATH')) {
    exit;
}

// Plugin-Konstanten definieren
define('PATSACBR_VERSION', '2026.12.1');
define('PATSACBR_DB_VERSION', '1.4.1');
define('PATSACBR_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('PATSACBR_PLUGIN_URL', plugin_dir_url(__FILE__));
define('PATSACBR_PLUGIN_BASENAME', plugin_basename(__FILE__));

require_once PATSACBR_PLUGIN_DIR . 'includes/class-legacy-migration.php';
require_once PATSACBR_PLUGIN_DIR . 'includes/class-secrets.php';
add_action( 'init', static function () { PATSACBR_Secrets::migrate( 'patsacbr_api_key' ); }, 1 );

/**
 * Hauptklasse des Plugins
 */
class PATSACBR_Connector {

    /**
     * Singleton-Instanz
     */
    private static $instance = null;

    /**
     * Singleton-Pattern
     */
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Konstruktor
     */
    private function __construct() {
        // Register bundled translations before any init handlers use them.
        add_action('init', array($this, 'load_translations'), 0);

        // WooCommerce-Abhängigkeit prüfen
        add_action('plugins_loaded', array($this, 'init'));

        // Aktivierungs-Hook
        register_activation_hook(__FILE__, array($this, 'activate'));

        // Deaktivierungs-Hook
        register_deactivation_hook(__FILE__, array($this, 'deactivate'));

        // HPOS-Kompatibilität deklarieren
        add_action('before_woocommerce_init', array($this, 'declare_hpos_compatibility'));
    }

    /**
     * Deklariere HPOS (High-Performance Order Storage) Kompatibilität
     * Behebt die WooCommerce Inkompatibilitäts-Warnung
     */
    public function declare_hpos_compatibility() {
        if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                'custom_order_tables',
                __FILE__,
                true
            );
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
        }
    }

    /**
     * Plugin initialisieren
     */
    public function init() {
        // Prüfe ob WooCommerce aktiv ist
        if (!class_exists('WooCommerce')) {
            add_action('admin_notices', array($this, 'woocommerce_missing_notice'));
            return;
        }
        if (!defined('WC_VERSION') || version_compare(WC_VERSION, '10.9.4', '<')) {
            add_action('admin_notices', array($this, 'woocommerce_version_notice'));
            return;
        }

        // Migrate identifiers from pre-directory builds before settings are read.
        if (!PATSACBR_Legacy_Migration::run()) {
            add_action('admin_notices', array($this, 'migration_notice'));
            return;
        }

        // Datenbankschema bei Updates sicher migrieren.
        if (get_option('patsacbr_db_version') !== PATSACBR_DB_VERSION) {
            if (!$this->create_database_tables()) {
                add_action('admin_notices', array($this, 'migration_notice'));
                return;
            }
            $this->cleanup_legacy_pdf_cache();
            // 1.3.1: print layouts do not control Lexware's invoice payment QR.
            // Remove the obsolete rental-only layout setting from previous builds.
            delete_option('patsacbr_rental_print_layout_id');
        }

        // Lade Plugin-Klassen
        $this->load_dependencies();

        // Registriere E-Mail-Klasse in WooCommerce
        add_filter('woocommerce_email_classes', array($this, 'register_invoice_email'));

        // Initialisiere Komponenten
        $this->init_components();
        add_action('admin_init', array($this, 'add_privacy_policy_content'));
    }

/**
 * Lade alle Abhängigkeiten
 */
private function load_dependencies() {
    require_once PATSACBR_PLUGIN_DIR . 'includes/class-payment-policy.php';
    require_once PATSACBR_PLUGIN_DIR . 'includes/class-lexware-api-client.php';
    require_once PATSACBR_PLUGIN_DIR . 'includes/class-invoice-reconciler.php';
    require_once PATSACBR_PLUGIN_DIR . 'includes/class-woo-lexware-integration.php';
    require_once PATSACBR_PLUGIN_DIR . 'includes/class-admin-settings.php';
    require_once PATSACBR_PLUGIN_DIR . 'includes/class-customer-area.php';
    require_once PATSACBR_PLUGIN_DIR . 'includes/class-queue-handler.php';
    // WICHTIG: class-invoice-email.php NICHT hier laden!
}

/**
 * Registriere E-Mail-Klasse in WooCommerce
 */
public function register_invoice_email($email_classes) {
    // Lade E-Mail-Klasse erst hier (lazy loading)
    if (!class_exists('PATSACBR_Invoice_Email')) {
        require_once PATSACBR_PLUGIN_DIR . 'includes/class-invoice-email.php';
    }
    $email_classes['PATSACBR_Invoice_Email'] = new PATSACBR_Invoice_Email();
    return $email_classes;
}

    /**
     * Initialisiere Komponenten
     */
    private function init_components() {
        // Admin-Settings
        if (is_admin()) {
            PATSACBR_Admin_Settings::get_instance();
        }

        // Historische Rechnungen im Hintergrund read-only zuordnen.
        PATSACBR_Invoice_Reconciler::get_instance();

        // WooCommerce-Integration
        PATSACBR_WooCommerce_Integration::get_instance();

        // Kundenbereich
        PATSACBR_Customer_Area::get_instance();

        // Queue-Handler
        PATSACBR_Queue_Handler::get_instance();
    }

    public function migration_notice() {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        echo '<div class="notice notice-error"><p>' . esc_html__('Accounting Bridge is paused because its data migration could not complete. Legacy data has been preserved. Resolve conflicting settings or queue tables and database errors, then reload this page to retry.', 'patsch9-accounting-bridge') . '</p></div>';
    }

    private function should_show_dependency_notice() {
        if (!is_admin() || !function_exists('get_current_screen')) {
            return false;
        }
        $screen = get_current_screen();
        return $screen && 'plugins' === $screen->id;
    }

    public function woocommerce_version_notice() {
        if (!$this->should_show_dependency_notice()) {
            return;
        }
        echo '<div class="notice notice-error"><p>' . esc_html__('Patsch9 Accounting Bridge requires WooCommerce 10.9.4 or later.', 'patsch9-accounting-bridge') . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
    }

    /**
     * Plugin-Aktivierung
     */
    public function activate() {
        // Activation can load the plugin after init has already fired.
        $this->load_translations();

        // Prüfe Mindestanforderungen
        if (!$this->check_requirements()) {
            deactivate_plugins(plugin_basename(__FILE__));
            wp_die(
                esc_html__('Patsch9 Accounting Bridge requires WordPress 6.9 or later, WooCommerce 10.9.4 or later, and PHP 8.2 or later.', 'patsch9-accounting-bridge'),
                esc_html__('Plugin activation failed', 'patsch9-accounting-bridge'),
                array('back_link' => true)
            );
        }

        // Preserve settings from pre-directory builds before defaults are created.
        if (!PATSACBR_Legacy_Migration::run()) {
            add_action('admin_notices', array($this, 'migration_notice'));
            return;
        }

        // Erstelle Datenbank-Tabelle für Queue
        if (!$this->create_database_tables()) {
            add_action('admin_notices', array($this, 'migration_notice'));
            return;
        }

        // Entferne ggf. alte öffentlich erreichbare PDF-Cache-Dateien früherer Versionen.
        $this->cleanup_legacy_pdf_cache();

        // Setze Standard-Einstellungen
        $this->set_default_options();

        // Orders existing before this feature becomes active form the immutable
        // historical reconciliation set. New orders are handled normally.
        if (!get_option('patsacbr_invoice_reconciliation_cutoff', 0)) {
            add_option('patsacbr_invoice_reconciliation_cutoff', time(), '', false);
        }

    }

    /**
     * Prüfe Systemanforderungen
     */
    private function check_requirements() {
        // PHP-Version prüfen
        if (version_compare(PHP_VERSION, '8.2', '<')) {
            return false;
        }

        // Niedrigste unterstützte WordPress-Hauptversion prüfen.
        global $wp_version;
        if (!isset($wp_version) || version_compare((string) $wp_version, '6.9', '<')) {
            return false;
        }

        // WooCommerce-Version prüfen
        if (!class_exists('WooCommerce')) {
            return false;
        }

        if (!defined('WC_VERSION') || version_compare(WC_VERSION, '10.9.4', '<')) {
            return false;
        }

        return true;
    }

    /**
     * Entfernt den veralteten persistenten PDF-Cache aus uploads/. Seit 1.1.0
     * werden Rechnungsdateien nur noch temporär für den jeweiligen Download
     * oder E-Mail-Versand abgelegt und sofort danach gelöscht.
     */
    private function cleanup_legacy_pdf_cache() {
        $upload_dir = wp_upload_dir();
        if (!empty($upload_dir['error'])) {
            return;
        }
        $pdf_dir = trailingslashit($upload_dir['basedir']) . 'lexware-invoices';
        if (!is_dir($pdf_dir)) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        global $wp_filesystem;
        if (empty($wp_filesystem) && !WP_Filesystem()) {
            return;
        }
        $files = $wp_filesystem->dirlist($pdf_dir);
        if (is_array($files)) {
            foreach ($files as $file => $info) {
                if (!empty($info['type']) && 'f' === $info['type']) {
                    $wp_filesystem->delete(trailingslashit($pdf_dir) . wp_basename($file));
                }
            }
        }
        $wp_filesystem->rmdir($pdf_dir);
    }

    /**
     * Erstelle Datenbank-Tabellen mit verbesserter Sicherheit
     */
    private function create_database_tables() {
        global $wpdb;
        $lock = 'patsacbr_schema_' . substr(hash('sha256', DB_NAME . '|' . $wpdb->prefix), 0, 40);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize the complete table move/schema upgrade/verification sequence.
        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) {
            return false;
        }
        try {
            return $this->upgrade_database_tables();
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the schema advisory lock even after upgrade failure.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private function upgrade_database_tables() {
        global $wpdb;

        if (!PATSACBR_Legacy_Migration::migrate_queue_table()) {
            return false;
        }
        $charset_collate = $wpdb->get_charset_collate();
        $table_name = $wpdb->prefix . 'patsacbr_queue';

        $sql = "CREATE TABLE $table_name (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id bigint(20) UNSIGNED NOT NULL,
            action varchar(50) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            dedupe_key varchar(191) DEFAULT NULL,
            lexware_invoice_id varchar(100) DEFAULT NULL,
            lexware_contact_id varchar(100) DEFAULT NULL,
            attempts int(11) UNSIGNED NOT NULL DEFAULT 0,
            error_message text DEFAULT NULL,
            locked_at datetime DEFAULT NULL,
            next_attempt_at datetime DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY dedupe_key (dedupe_key),
            KEY order_id (order_id),
            KEY status_next (status,next_attempt_at),
            KEY created_at (created_at)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
        // Verify the schema before marking the migration complete. dbDelta may
        // execute several statements and does not expose a single success flag.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify required columns after a plugin-owned schema upgrade.
        $columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $table_name));
        $required = array('id', 'order_id', 'action', 'status', 'dedupe_key', 'lexware_invoice_id', 'lexware_contact_id', 'attempts', 'error_message', 'locked_at', 'next_attempt_at', 'created_at', 'updated_at');
        if ('' !== $wpdb->last_error || !is_array($columns) || array_diff($required, $columns)) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the unique deduplication index, including failures adding it to old data.
        $indexes = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i', $table_name), ARRAY_A);
        $dedupe = false;
        foreach (is_array($indexes) ? $indexes : array() as $index) {
            if ('dedupe_key' === $index['Key_name'] && 'dedupe_key' === $index['Column_name'] && 0 === (int) $index['Non_unique']) {
                $dedupe = true;
            }
        }
        if ('' !== $wpdb->last_error || !$dedupe) {
            return false;
        }
        // Old workers without a recorded lease may already have written to
        // Lexware. Preserve the row but require review rather than replaying it.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Repair incomplete legacy processing state without replaying a remote write.
        if (false === $wpdb->query($wpdb->prepare("UPDATE %i SET status='manual_check', dedupe_key=NULL WHERE status='processing' AND locked_at IS NULL", $table_name))) {
            return false;
        }
        update_option('patsacbr_db_version', PATSACBR_DB_VERSION, false);
        if (PATSACBR_DB_VERSION !== get_option('patsacbr_db_version')) {
            return false;
        }
        delete_option('wl' . 'c_db_version');
        return true;
    }

    /**
     * Setze Standard-Einstellungen
     */
    private function set_default_options() {
        $defaults = array(
            'patsacbr_api_key' => '',
            'patsacbr_order_statuses' => array('wc-completed', 'wc-processing'),
            'patsacbr_invoice_title' => __('Invoice', 'patsch9-accounting-bridge'),
            'patsacbr_invoice_introduction' => __('Thank you for your order [order_number] dated [order_date].', 'patsch9-accounting-bridge'),
            'patsacbr_payment_terms' => __('Payable within 14 days without deduction.', 'patsch9-accounting-bridge'),
            'patsacbr_payment_due_days' => '14',
            'patsacbr_closing_text' => __('Thank you for your trust.', 'patsch9-accounting-bridge'),
            'patsacbr_finalize_immediately' => 'yes',
            'patsacbr_auto_sync_contacts' => 'yes',
            'patsacbr_show_in_customer_area' => 'yes',
            'patsacbr_enable_logging' => 'no',
            'patsacbr_email_on_error' => 'yes',
            'patsacbr_retry_attempts' => '3',
            'patsacbr_shipping_as_line_item' => 'yes',
            'patsacbr_auto_send_email' => 'no'
        );

        foreach ($defaults as $key => $value) {
            if (get_option($key) === false) {
                add_option($key, $value);
            }
        }
    }

	/**
	* Plugin-Deaktivierung
	*/
	public function deactivate() {
		// Cleanup Action Scheduler / WP Cron
		do_action('patsacbr_cleanup_scheduler');

		// Hinweis: Daten werden NICHT gelöscht bei Deaktivierung
		// Nur bei Deinstallation (siehe uninstall.php)
	}

    public function load_translations() {
        // WordPress.org language packs take precedence; this path enables the
        // bundled German catalog for installations without a language pack.
        load_plugin_textdomain('patsch9-accounting-bridge', false, dirname(PATSACBR_PLUGIN_BASENAME) . '/languages'); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Registers the bundled de_DE catalog for installations without an approved WordPress.org language pack.
    }

    public function add_privacy_policy_content() {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }
        $content = '<p>' . esc_html__('When the Lexware integration is enabled and an invoice is created, the plugin transfers invoice and contact data from the respective WooCommerce order to the Lexware Public API to fulfill the contract. Invoice PDFs are not stored permanently in the WordPress uploads directory; they are processed temporarily for a requested download or email delivery.', 'patsch9-accounting-bridge') . '</p>';
        wp_add_privacy_policy_content(esc_html__('Patsch9 Accounting Bridge', 'patsch9-accounting-bridge'), wp_kses_post(wpautop($content)));
    }

    /**
     * WooCommerce-Fehler-Hinweis
     */
    public function woocommerce_missing_notice() {
        if (!$this->should_show_dependency_notice()) {
            return;
        }
        ?>
        <div class="error">
            <p>
                <strong><?php esc_html_e('Patsch9 Accounting Bridge', 'patsch9-accounting-bridge'); ?></strong>
                <?php esc_html_e('requires WooCommerce 10.9.4 or later. Please install and activate WooCommerce.', 'patsch9-accounting-bridge'); ?>
            </p>
        </div>
        <?php
    }
}

/**
 * Sicherheits-Helper-Funktionen
 */
class PATSACBR_Security {

    /**
     * Validiere und sanitize API-Key
     */
    public static function sanitize_api_key($key) {
        $key = is_scalar($key) ? trim((string)$key) : '';

        // Lexware documents this as an access token/API key, but does not guarantee
        // a UUID-only format. Accept RFC 6750 bearer-token characters while
        // rejecting whitespace/control characters and header injection.
        if ($key === '' || strlen($key) < 16 || strlen($key) > 512 ||
            !preg_match('/^[A-Za-z0-9\-._~+\/]+={0,2}$/', $key)) {
            return '';
        }

        return $key;
    }

    /**
     * Verhindere Path Traversal bei PDF-Downloads
     */
    public static function sanitize_file_path($path, $allowed_dir) {
        $real_path = realpath($path);
        $allowed_path = realpath($allowed_dir);

        if ($real_path === false || $allowed_path === false) {
            return false;
        }

        // Require a real directory boundary. A simple prefix comparison would
        // also accept a sibling such as /lexware-invoices-malicious.
        $allowed_prefix = rtrim($allowed_path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (0 !== strpos($real_path, $allowed_prefix)) {
            return false;
        }

        return $real_path;
    }

    /**
     * Rate Limiting für manuelle Aktionen
     */
    public static function check_rate_limit($action, $user_id, $limit = 10, $period = 60) {
        $transient_key = 'patsacbr_rate_limit_' . $user_id . '_' . $action;
        $count = get_transient($transient_key);

        if ($count === false) {
            set_transient($transient_key, 1, $period);
            return true;
        }

        if ($count >= $limit) {
            return false;
        }

        set_transient($transient_key, $count + 1, $period);
        return true;
    }
}

// Plugin initialisieren
function patsacbr_connector() {
    return PATSACBR_Connector::get_instance();
}

// Starte Plugin
patsacbr_connector();

