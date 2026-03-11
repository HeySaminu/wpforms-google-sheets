<?php
/**
 * Plugin Name: WPForms Google Sheets Integration
 * Description: Send WPForms submissions to Google Sheets via Apps Script webhook
 * Plugin URI: https://github.com/HeySaminu/wpforms-google-sheets
 * Version: 1.0.0
 * Author: Saminu Eedris
 * Author URI: https://saminu.me
 * Text Domain: wpforms-google-sheets
 * Domain Path: /languages
 * Requires at least: 5.0
 * Requires PHP: 7.4
 * Requires Plugins: wpforms
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

define('WFGS_VERSION', '1.0.0');
define('WFGS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WFGS_PLUGIN_URL', plugin_dir_url(__FILE__));

/**
 * Main Plugin Class
 */
final class WPForms_Google_Sheets {
    
    private static $_instance = null;
    private $provider = null;
    private const DEBUG_LOG_READ_LIMIT = 262144;
    
    public static function instance() {
        if (is_null(self::$_instance)) {
            self::$_instance = new self();
        }
        return self::$_instance;
    }
    
    public function __construct() {
        register_activation_hook(__FILE__, array($this, 'on_activation'));
        add_action('wpforms_loaded', array($this, 'load_integration'));
        add_action('plugins_loaded', array($this, 'init'));
    }
    
    /**
     * On plugin activation
     */
    public function on_activation() {
        add_option('wfgs_default_webhook_url', '');
        add_option('wfgs_enable_logging', 0);
    }
    
    /**
     * Initialize plugin
     */
    public function init() {
        load_plugin_textdomain(
            'wpforms-google-sheets',
            false,
            dirname(plugin_basename(__FILE__)) . '/languages'
        );

        // Check if WPForms is active
        if (!function_exists('wpforms')) {
            add_action('admin_notices', array($this, 'admin_notice_missing_wpforms'));
            return;
        }
        
        // Load admin settings
        if (is_admin()) {
            add_action('admin_menu', array($this, 'add_admin_menu'));
            add_action('admin_init', array($this, 'register_settings'));
            add_action('admin_head', array($this, 'render_admin_icon_styles'));
            add_action('admin_footer', array($this, 'render_entry_resend_link'));
        }
    }
    
    /**
     * Load WPForms integration
     */
    public function load_integration() {
        $this->get_provider();
    }

    /**
     * Get the provider instance.
     *
     * @return WPForms_Google_Sheets_Provider|null
     */
    private function get_provider() {
        if (class_exists('WPForms_Google_Sheets_Provider', false) && $this->provider instanceof WPForms_Google_Sheets_Provider) {
            return $this->provider;
        }

        $provider_file = WFGS_PLUGIN_DIR . 'includes/class-google-sheets-provider.php';

        if (!file_exists($provider_file)) {
            return null;
        }

        require_once $provider_file;

        if (!class_exists('WPForms_Google_Sheets_Provider')) {
            return null;
        }

        $this->provider = WPForms_Google_Sheets_Provider::instance();

        return $this->provider;
    }

    /**
     * Get a WPForms service object across old and new WPForms APIs.
     */
    private function get_wpforms_object($name) {
        if (!function_exists('wpforms')) {
            return null;
        }

        $wpforms = wpforms();

        if (is_object($wpforms) && method_exists($wpforms, 'obj')) {
            return $wpforms->obj($name);
        }

        if (is_object($wpforms) && isset($wpforms->{$name})) {
            return $wpforms->{$name};
        }

        return null;
    }

    /**
     * Get a saved WPForms entry directly from the database.
     */
    private function get_entry_record($entry_id) {
        global $wpdb;

        $table_name = $wpdb->prefix . 'wpforms_entries';
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT entry_id, form_id FROM {$table_name} WHERE entry_id = %d LIMIT 1",
                $entry_id
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Get the decoded form configuration from the WPForms form post.
     */
    private function get_form_data($form_id) {
        $post = get_post($form_id);

        if (!$post || $post->post_type !== 'wpforms') {
            return array();
        }

        if (function_exists('wpforms_decode')) {
            $decoded = wpforms_decode($post->post_content);
        } else {
            $decoded = json_decode(wp_unslash((string) $post->post_content), true);
        }

        $decoded = is_array($decoded) ? $decoded : array();

        if (empty($decoded['id'])) {
            $decoded['id'] = $form_id;
        }

        if (empty($decoded['settings']['form_title']) && !empty($post->post_title)) {
            $decoded['settings']['form_title'] = $post->post_title;
        }

        return $decoded;
    }
    
    /**
     * Admin notice for missing WPForms
     */
    public function admin_notice_missing_wpforms() {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        
        $message = sprintf(
            esc_html__('"%1$s" requires "%2$s" to be installed and activated.', 'wpforms-google-sheets'),
            '<strong>' . esc_html__('WPForms Google Sheets', 'wpforms-google-sheets') . '</strong>',
            '<strong>' . esc_html__('WPForms', 'wpforms-google-sheets') . '</strong>'
        );
        
        printf('<div class="notice notice-warning is-dismissible"><p>%1$s</p></div>', $message);
    }
    
    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_menu_page(
            __('WPForms Google Sheets', 'wpforms-google-sheets'),
            __('WPForms Google Sheets', 'wpforms-google-sheets'),
            'manage_options',
            'wpforms-google-sheets',
            array($this, 'render_settings_page'),
            WFGS_PLUGIN_URL . 'assets/icon-google-sheets.svg',
            56
        );

        add_submenu_page(
            'wpforms-google-sheets',
            __('Settings', 'wpforms-google-sheets'),
            __('Settings', 'wpforms-google-sheets'),
            'manage_options',
            'wpforms-google-sheets',
            array($this, 'render_settings_page')
        );

        add_submenu_page(
            'wpforms-google-sheets',
            __('Resend Entry to Google Sheets', 'wpforms-google-sheets'),
            __('Resend Entry', 'wpforms-google-sheets'),
            'manage_options',
            'wpforms-google-sheets-resend',
            array($this, 'render_resend_page')
        );
    }

    /**
     * Keep the custom menu SVG sized like a native WP admin icon.
     */
    public function render_admin_icon_styles() {
        ?>
        <style>
        #toplevel_page_wpforms-google-sheets .wp-menu-image img {
            width: 20px;
            height: 20px;
            padding-top: 7px;
        }
        </style>
        <?php
    }
    
    /**
     * Register settings
     */
    public function register_settings() {
        register_setting(
            'wfgs_settings',
            'wfgs_default_webhook_url',
            array(
                'sanitize_callback' => array($this, 'sanitize_default_webhook_url'),
                'default'           => '',
            )
        );

        register_setting(
            'wfgs_settings',
            'wfgs_enable_logging',
            array(
                'sanitize_callback' => array($this, 'sanitize_logging_flag'),
                'default'           => 0,
            )
        );
    }

    /**
     * Sanitize the default webhook URL.
     */
    public function sanitize_default_webhook_url($value) {
        $value = is_string($value) ? trim($value) : '';

        if ($value === '') {
            return '';
        }

        if (!$this->is_allowed_webhook_url($value)) {
            add_settings_error(
                'wfgs_default_webhook_url',
                'wfgs_invalid_webhook_url',
                __('Webhook URL must use HTTPS and point to an allowed Google Apps Script domain.', 'wpforms-google-sheets')
            );

            return '';
        }

        return esc_url_raw($value);
    }

    /**
     * Sanitize the logging flag.
     */
    public function sanitize_logging_flag($value) {
        return empty($value) ? 0 : 1;
    }

    /**
     * Restrict webhook destinations to Google Apps Script endpoints.
     */
    private function is_allowed_webhook_url($url) {
        $url = esc_url_raw($url);

        if (empty($url) || !wp_http_validate_url($url)) {
            return false;
        }

        $parts = wp_parse_url($url);

        if (empty($parts['scheme']) || strtolower($parts['scheme']) !== 'https' || empty($parts['host'])) {
            return false;
        }

        $allowed_hosts = array(
            'script.google.com',
            'script.googleusercontent.com',
        );

        return in_array(strtolower($parts['host']), $allowed_hosts, true);
    }
    
    /**
     * Render settings page
     */
    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        ?>
        <div class="wrap">
            <h1><?php _e('WPForms Google Sheets - Global Settings', 'wpforms-google-sheets'); ?></h1>
            
            <div class="notice notice-info">
                <h3>🔍 Debug Information</h3>
                <table class="widefat" style="max-width: 600px;">
                    <tr>
                        <td><strong>WPForms Installed:</strong></td>
                        <td><?php echo function_exists('wpforms') ? '✅ Yes (v' . WPFORMS_VERSION . ')' : '❌ No'; ?></td>
                    </tr>
                    <tr>
                        <td><strong>Plugin Active:</strong></td>
                        <td><?php echo is_plugin_active(plugin_basename(__FILE__)) ? '✅ Yes' : '❌ No'; ?></td>
                    </tr>
                    <tr>
                        <td><strong>Provider Class Loaded:</strong></td>
                        <td><?php echo class_exists('WPForms_Google_Sheets_Provider') ? '✅ Yes' : '❌ No'; ?></td>
                    </tr>
                    <tr>
                        <td><strong>Provider File Exists:</strong></td>
                        <td><?php echo file_exists(WFGS_PLUGIN_DIR . 'includes/class-google-sheets-provider.php') ? '✅ Yes' : '❌ No'; ?></td>
                    </tr>
                </table>
                
                <?php
                // Show recent debug logs
                if (defined('WP_DEBUG') && WP_DEBUG && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
                    $log_file = WP_CONTENT_DIR . '/debug.log';
                    if (file_exists($log_file)) {
                        $logs = $this->get_debug_log_tail($log_file);
                        $wfgs_logs = array();
                        foreach (explode("\n", $logs) as $line) {
                            if (strpos($line, 'WFGS') !== false) {
                                $wfgs_logs[] = $line;
                            }
                        }
                        if (!empty($wfgs_logs)) {
                            $recent_logs = array_slice($wfgs_logs, -20);
                            echo '<div style="margin-top: 15px; padding: 10px; background: #f9f9f9; border: 1px solid #ddd; max-height: 300px; overflow-y: auto;">';
                            echo '<strong>📋 Recent Debug Logs (last 20):</strong><br>';
                            echo '<pre style="font-size: 11px; margin: 5px 0 0 0;">' . esc_html(implode("\n", $recent_logs)) . '</pre>';
                            echo '</div>';
                        }
                    }
                }
                ?>
                
                <?php if (!defined('WP_DEBUG') || !WP_DEBUG): ?>
                <div style="margin-top: 10px; padding: 10px; background: #fff3cd; border-left: 4px solid #ffc107;">
                    <strong>⚠️ Debug logging is not enabled</strong><br>
                    To see detailed logs, add this to your wp-config.php:<br>
                    <code style="background: #f5f5f5; padding: 2px 6px; display: inline-block; margin-top: 5px;">
                        define('WP_DEBUG', true);<br>
                        define('WP_DEBUG_LOG', true);<br>
                        define('WP_DEBUG_DISPLAY', false);
                    </code>
                </div>
                <?php endif; ?>
            </div>
            
            <div class="notice notice-info">
                <p>
                    <strong><?php _e('How to use:', 'wpforms-google-sheets'); ?></strong><br>
                    1. <?php _e('Set a default webhook URL below (optional)', 'wpforms-google-sheets'); ?><br>
                    2. <?php _e('Edit any WPForms form', 'wpforms-google-sheets'); ?><br>
                    3. <?php _e('Go to Marketing tab', 'wpforms-google-sheets'); ?><br>
                    4. <?php _e('Click "Add New Connection" → Select "Google Sheets"', 'wpforms-google-sheets'); ?><br>
                    5. <?php _e('Configure webhook URL and sheet name per form', 'wpforms-google-sheets'); ?>
                </p>
            </div>
            
            <form method="post" action="options.php">
                <?php settings_fields('wfgs_settings'); ?>
                
                <table class="form-table">
                    <tr>
                        <th scope="row">
                            <label for="wfgs_default_webhook_url"><?php _e('Default Webhook URL', 'wpforms-google-sheets'); ?></label>
                        </th>
                        <td>
                            <input 
                                type="url" 
                                name="wfgs_default_webhook_url" 
                                id="wfgs_default_webhook_url" 
                                value="<?php echo esc_attr(get_option('wfgs_default_webhook_url')); ?>" 
                                class="large-text"
                                placeholder="https://script.google.com/macros/s/YOUR_SCRIPT_ID/exec"
                            />
                            <p class="description">
                                <?php _e('Forms without a specific webhook URL will use this default.', 'wpforms-google-sheets'); ?>
                                <br>
                                <a href="#" onclick="jQuery('#webhook-setup-guide').slideToggle(); return false;">
                                    <?php _e('📖 Show Setup Guide', 'wpforms-google-sheets'); ?>
                                </a>
                            </p>
                            
                            <div id="webhook-setup-guide" style="display: none; margin-top: 15px; padding: 15px; background: #f0f0f1; border-left: 4px solid #2271b1;">
                                <h3 style="margin-top: 0;"><?php _e('Google Apps Script Setup', 'wpforms-google-sheets'); ?></h3>
                                <ol style="line-height: 1.8;">
                                    <li><?php _e('Open your Google Spreadsheet', 'wpforms-google-sheets'); ?></li>
                                    <li><?php _e('Click Extensions → Apps Script', 'wpforms-google-sheets'); ?></li>
                                    <li><?php _e('Delete default code and paste the code below', 'wpforms-google-sheets'); ?></li>
                                    <li><?php _e('Click Deploy → New deployment', 'wpforms-google-sheets'); ?></li>
                                    <li><?php _e('Type: Web app, Execute as: Me, Access: Anyone', 'wpforms-google-sheets'); ?></li>
                                    <li><?php _e('Click Deploy and authorize', 'wpforms-google-sheets'); ?></li>
                                    <li><?php _e('Copy the webhook URL and paste here', 'wpforms-google-sheets'); ?></li>
                                </ol>
                                
                                <h4><?php _e('Apps Script Code:', 'wpforms-google-sheets'); ?></h4>
                                <textarea readonly style="width: 100%; height: 300px; font-family: monospace; font-size: 12px; padding: 10px; background: #282c34; color: #abb2bf;">
function doPost(e) {
  try {
    var data = JSON.parse(e.postData.contents);
    var ss = SpreadsheetApp.getActiveSpreadsheet();
    var sheetName = data.sheetName || 'Sheet1';
    var sheet = ss.getSheetByName(sheetName);
    
    if (!sheet) {
      sheet = ss.insertSheet(sheetName);
    }
    
    var lastRow = sheet.getLastRow();
    if (lastRow === 0 && data.headers) {
      sheet.appendRow(data.headers);
    }
    
    if (data.values) {
      sheet.appendRow(data.values);
    }
    
    return ContentService.createTextOutput(JSON.stringify({
      'status': 'success',
      'message': 'Data added successfully',
      'row': sheet.getLastRow()
    })).setMimeType(ContentService.MimeType.JSON);
    
  } catch (error) {
    return ContentService.createTextOutput(JSON.stringify({
      'status': 'error',
      'message': error.toString()
    })).setMimeType(ContentService.MimeType.JSON);
  }
}
                                </textarea>
                            </div>
                        </td>
                    </tr>
                    
                    <tr>
                        <th scope="row">
                            <label for="wfgs_enable_logging"><?php _e('Enable Activity Logging', 'wpforms-google-sheets'); ?></label>
                        </th>
                        <td>
                            <label>
                                <input 
                                    type="checkbox" 
                                    name="wfgs_enable_logging" 
                                    id="wfgs_enable_logging" 
                                    value="1"
                                    <?php checked(get_option('wfgs_enable_logging'), 1); ?>
                                />
                                <?php _e('Log all form submissions to Google Sheets', 'wpforms-google-sheets'); ?>
                            </label>
                            <p class="description">
                                <?php _e('Logs will be stored for debugging purposes.', 'wpforms-google-sheets'); ?>
                            </p>
                        </td>
                    </tr>
                </table>
                
                <?php submit_button(); ?>
            </form>
            
            <hr>
            
            <h2><?php _e('Per-Form Configuration', 'wpforms-google-sheets'); ?></h2>
            <p><?php _e('Each form can have its own Google Sheet destination:', 'wpforms-google-sheets'); ?></p>
            <ol>
                <li><?php _e('Edit your form in WPForms', 'wpforms-google-sheets'); ?></li>
                <li><?php _e('Go to Marketing tab', 'wpforms-google-sheets'); ?></li>
                <li><?php _e('Click "Add New Connection"', 'wpforms-google-sheets'); ?></li>
                <li><?php _e('Select "Google Sheets" from the list', 'wpforms-google-sheets'); ?></li>
                <li><?php _e('Configure webhook URL and sheet name for that specific form', 'wpforms-google-sheets'); ?></li>
            </ol>
            
            <div style="margin-top: 30px; padding: 20px; background: #fff; border: 1px solid #ddd;">
                <h3><?php _e('Benefits of WPForms Integration:', 'wpforms-google-sheets'); ?></h3>
                <ul style="line-height: 2;">
                    <li>✅ <?php _e('Configure per form in WPForms builder', 'wpforms-google-sheets'); ?></li>
                    <li>✅ <?php _e('Native Marketing integration', 'wpforms-google-sheets'); ?></li>
                    <li>✅ <?php _e('Conditional logic support', 'wpforms-google-sheets'); ?></li>
                    <li>✅ <?php _e('Different spreadsheets for different forms', 'wpforms-google-sheets'); ?></li>
                    <li>✅ <?php _e('Works alongside other marketing integrations', 'wpforms-google-sheets'); ?></li>
                </ul>
            </div>
        </div>
        
        <script>
        jQuery(document).ready(function($) {
            if (!$('#wfgs_default_webhook_url').val()) {
                $('#webhook-setup-guide').slideDown();
            }
        });
        </script>
        <?php
    }

    /**
     * Read only the tail of the debug log to avoid loading large files into memory.
     */
    private function get_debug_log_tail($log_file) {
        $size = @filesize($log_file);

        if ($size === false || $size <= self::DEBUG_LOG_READ_LIMIT) {
            $contents = @file_get_contents($log_file);

            return is_string($contents) ? $contents : '';
        }

        $handle = @fopen($log_file, 'rb');

        if (!$handle) {
            return '';
        }

        $offset = max(0, $size - self::DEBUG_LOG_READ_LIMIT);
        fseek($handle, $offset);
        $contents = fread($handle, self::DEBUG_LOG_READ_LIMIT);
        fclose($handle);

        return is_string($contents) ? $contents : '';
    }

    /**
     * Render the manual resend page.
     */
    public function render_resend_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $entry_id  = isset($_POST['wfgs_entry_id'])
            ? absint(wp_unslash($_POST['wfgs_entry_id']))
            : (isset($_GET['entry_id']) ? absint(wp_unslash($_GET['entry_id'])) : 0);
        $result    = null;
        $entry     = null;
        $form_data = array();

        if (isset($_POST['wfgs_resend_submit'])) {
            check_admin_referer('wfgs_manual_resend');

            if (empty($entry_id)) {
                $result = new WP_Error('wfgs_missing_entry', __('Enter a valid entry ID.', 'wpforms-google-sheets'));
            } else {
                try {
                    $entry = $this->get_entry_record($entry_id);

                    if (!empty($entry['form_id'])) {
                        $form_data = $this->get_form_data((int) $entry['form_id']);
                    }
                } catch (Throwable $e) {
                    $result = new WP_Error('wfgs_lookup_failed', sprintf(__('Entry lookup failed: %s', 'wpforms-google-sheets'), $e->getMessage()));
                }

                if (!$result instanceof WP_Error) {
                    $provider = $this->get_provider();
                    $result   = $provider
                        ? $provider->resend_entry($entry_id)
                        : new WP_Error('wfgs_provider_missing', __('Google Sheets provider is not available.', 'wpforms-google-sheets'));
                }
            }
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Resend Entry to Google Sheets', 'wpforms-google-sheets'); ?></h1>
            <p><?php esc_html_e('Manually resend a saved WPForms entry to its configured Google Sheets connection.', 'wpforms-google-sheets'); ?></p>

            <?php if ($result instanceof WP_Error): ?>
                <div class="notice notice-error"><p><?php echo esc_html($result->get_error_message()); ?></p></div>
            <?php elseif ($result === true): ?>
                <div class="notice notice-success"><p><?php esc_html_e('Entry sent to Google Sheets.', 'wpforms-google-sheets'); ?></p></div>
            <?php endif; ?>

            <form method="post">
                <?php wp_nonce_field('wfgs_manual_resend'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">
                            <label for="wfgs_entry_id"><?php esc_html_e('Entry ID', 'wpforms-google-sheets'); ?></label>
                        </th>
                        <td>
                            <input
                                type="number"
                                min="1"
                                step="1"
                                class="regular-text"
                                id="wfgs_entry_id"
                                name="wfgs_entry_id"
                                value="<?php echo esc_attr($entry_id ?: ''); ?>"
                                required
                            />
                            <p class="description"><?php esc_html_e('Paste the numeric WPForms entry ID you want to resend.', 'wpforms-google-sheets'); ?></p>
                        </td>
                    </tr>
                </table>

                <?php submit_button(__('Send to Google Sheet', 'wpforms-google-sheets'), 'primary', 'wfgs_resend_submit'); ?>
            </form>

            <?php if (!empty($entry_id) && !empty($entry) && !empty($entry['form_id'])): ?>
                <hr>
                <h2><?php esc_html_e('Entry Details', 'wpforms-google-sheets'); ?></h2>
                <table class="widefat striped" style="max-width: 760px;">
                    <tbody>
                        <tr>
                            <td><strong><?php esc_html_e('Entry ID', 'wpforms-google-sheets'); ?></strong></td>
                            <td><?php echo esc_html((string) $entry_id); ?></td>
                        </tr>
                        <tr>
                            <td><strong><?php esc_html_e('Form ID', 'wpforms-google-sheets'); ?></strong></td>
                            <td><?php echo esc_html((string) $entry['form_id']); ?></td>
                        </tr>
                        <tr>
                            <td><strong><?php esc_html_e('Form Name', 'wpforms-google-sheets'); ?></strong></td>
                            <td><?php echo esc_html(!empty($form_data['settings']['form_title']) ? $form_data['settings']['form_title'] : __('Unknown form', 'wpforms-google-sheets')); ?></td>
                        </tr>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Render a low-risk link into the entry actions card that opens the resend page.
     */
    public function render_entry_resend_link() {
        if (!is_admin()) {
            return;
        }

        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : '';
        $entry_id = isset($_GET['entry_id']) ? absint(wp_unslash($_GET['entry_id'])) : 0;

        if ($page !== 'wpforms-entries' || empty($entry_id) || !in_array($view, array('', 'details', 'view'), true)) {
            return;
        }

        $url = add_query_arg(
            array(
                'page'     => 'wpforms-google-sheets-resend',
                'entry_id' => $entry_id,
            ),
            admin_url('admin.php')
        );
        ?>
        <script>
        (function() {
            var linkUrl = <?php echo wp_json_encode(esc_url($url)); ?>;
            var linkText = <?php echo wp_json_encode(__('Resend to Google Sheets', 'wpforms-google-sheets')); ?>;

            function findActionsContainer() {
                var selectors = [
                    '.wpforms-entry-actions-meta',
                    '#wpforms-entry-actions .inside',
                    '#wpforms-entry-actions .inside ul',
                    '#wpforms-entry-actions .inside div',
                    '.postbox[id*="entry-actions"] .inside'
                ];

                for (var i = 0; i < selectors.length; i++) {
                    var found = document.querySelector(selectors[i]);
                    if (found) {
                        return found;
                    }
                }

                return null;
            }

            var container = findActionsContainer();
            if (!container || container.querySelector('.wfgs-open-resend-page')) {
                return;
            }

            var row = document.createElement('p');
            row.className = 'wfgs-open-resend-page';

            var anchor = document.createElement('a');
            anchor.href = linkUrl;
            anchor.textContent = linkText;

            row.appendChild(anchor);
            container.appendChild(row);
        }());
        </script>
        <?php
    }

}

// Initialize plugin
WPForms_Google_Sheets::instance();
