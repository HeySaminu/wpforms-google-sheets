<?php
/**
 * WPForms Google Sheets Provider
 * 
 * Integrates Google Sheets as a marketing provider in WPForms
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPForms_Google_Sheets_Provider extends WPForms_Provider {

    /**
     * Singleton instance.
     *
     * @var self|null
     */
    private static $instance = null;

    /**
     * Get the provider instance.
     *
     * @return self
     */
    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }
    
    /**
     * Provider name
     */
    const NAME = 'Google Sheets';
    
    /**
     * Provider slug
     */
    const SLUG = 'google-sheets';
    
    /**
     * Initialize
     */
    public function init() {
        $this->version  = WFGS_VERSION;
        $this->name     = self::NAME;
        $this->slug     = self::SLUG;
        $this->priority = 10;
        $this->icon     = WFGS_PLUGIN_URL . 'assets/icon-google-sheets.svg';
    }
    
    /**
     * Process submission - send to Google Sheets
     */
    public function process_entry($fields, $entry, $form_data, $entry_id = 0) {
        $this->send_to_configured_connections($fields, $form_data, $entry_id, (array) $entry);
    }

    /**
     * Determine whether a form has at least one enabled Google Sheets connection.
     */
    public function has_enabled_connection($form_data) {
        if (empty($form_data['providers'][self::SLUG]) || !is_array($form_data['providers'][self::SLUG])) {
            return false;
        }

        foreach ($form_data['providers'][self::SLUG] as $connection_data) {
            if (!empty($connection_data['connection_enabled'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Manually resend a saved entry to Google Sheets.
     *
     * @return true|\WP_Error
     */
    public function resend_entry($entry_id) {
        try {
            $entry_id = absint($entry_id);

            if (empty($entry_id)) {
                return new WP_Error('wfgs_invalid_entry', __('Invalid entry ID.', 'wpforms-google-sheets'));
            }

            if (!function_exists('wpforms')) {
                return new WP_Error('wfgs_wpforms_missing', __('WPForms is not available.', 'wpforms-google-sheets'));
            }

            $entry = $this->get_entry_record($entry_id);

            if (empty($entry) || empty($entry['form_id'])) {
                return new WP_Error('wfgs_entry_not_found', __('Entry not found.', 'wpforms-google-sheets'));
            }

            $form_data = $this->get_form_data((int) $entry['form_id']);

            if (empty($form_data) || !is_array($form_data)) {
                return new WP_Error('wfgs_form_not_found', __('Form configuration could not be loaded.', 'wpforms-google-sheets'));
            }

            if (!$this->has_enabled_connection($form_data)) {
                return new WP_Error('wfgs_connection_disabled', __('This form does not have an enabled Google Sheets connection.', 'wpforms-google-sheets'));
            }

            $fields = array();

            if (!empty($entry['fields'])) {
                $fields = $this->decode_json_value($entry['fields']);
            }

            $result = $this->send_to_configured_connections($fields, $form_data, $entry_id);

            if (empty($result['attempted'])) {
                return new WP_Error('wfgs_no_connections', __('No enabled Google Sheets connections were available for this form.', 'wpforms-google-sheets'));
            }

            if (empty($result['succeeded'])) {
                return new WP_Error('wfgs_send_failed', __('The entry could not be sent to Google Sheets.', 'wpforms-google-sheets'));
            }

            return true;
        } catch (Throwable $e) {
            return new WP_Error('wfgs_resend_exception', sprintf(__('Manual resend failed: %s', 'wpforms-google-sheets'), $e->getMessage()));
        }
    }

    /**
     * Get a saved WPForms entry directly from the database.
     */
    private function get_entry_record($entry_id) {
        global $wpdb;

        $table_name = $wpdb->prefix . 'wpforms_entries';
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT entry_id, form_id, fields FROM {$table_name} WHERE entry_id = %d LIMIT 1",
                $entry_id
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Get decoded form configuration from the WPForms post.
     */
    private function get_form_data($form_id) {
        $post = get_post($form_id);

        if (!$post || $post->post_type !== 'wpforms') {
            return array();
        }

        $decoded = $this->decode_json_value($post->post_content);

        if (!is_array($decoded)) {
            return array();
        }

        if (empty($decoded['id'])) {
            $decoded['id'] = $form_id;
        }

        if (empty($decoded['settings']['form_title']) && !empty($post->post_title)) {
            $decoded['settings']['form_title'] = $post->post_title;
        }

        return $decoded;
    }

    /**
     * Decode a stored JSON-like value from WPForms.
     */
    private function decode_json_value($value) {
        if (function_exists('wpforms_decode')) {
            $decoded = wpforms_decode($value);
        } else {
            $decoded = json_decode(wp_unslash((string) $value), true);
        }

        return is_array($decoded) ? $decoded : array();
    }

    /**
     * Send a processed entry to all enabled Google Sheets connections.
     */
    private function send_to_configured_connections($fields, $form_data, $entry_id = 0, $entry = array()) {
        $result = array(
            'attempted' => 0,
            'succeeded' => 0,
            'failed'    => 0,
        );
        
        // Check if this form has Google Sheets connection
        if (empty($form_data['providers'][self::SLUG])) {
            return $result;
        }
        
        $connection = $form_data['providers'][self::SLUG];
        
        // Skip if connection is not properly configured
        if (empty($connection) || !is_array($connection)) {
            return $result;
        }
        
        // Process each connection (forms can have multiple)
        foreach ($connection as $connection_id => $connection_data) {
            
            // Skip if not enabled
            if (empty($connection_data['connection_enabled'])) {
                continue;
            }

            $result['attempted']++;
            
            // Get webhook URL
            $webhook_url = !empty($connection_data['webhook_url']) 
                ? $connection_data['webhook_url'] 
                : get_option('wfgs_default_webhook_url');
            
            $webhook_url = $this->sanitize_webhook_url($webhook_url);

            if (empty($webhook_url)) {
                $this->log_error('Webhook URL is missing or invalid', $form_data, $entry);
                $result['failed']++;
                continue;
            }
            
            // Get sheet name
            $sheet_name = !empty($connection_data['sheet_name']) 
                ? $connection_data['sheet_name'] 
                : 'Sheet1';
            $sheet_name = $this->sanitize_sheet_name($sheet_name);
            
            // Check if metadata should be included
            $include_metadata = !empty($connection_data['include_metadata']);
            
            // Prepare headers and values
            $headers = array();
            $values = array();
            
            // Add metadata if enabled
            if ($include_metadata) {
                $headers[] = 'Timestamp';
                $headers[] = 'Form Name';
                $headers[] = 'Entry ID';
                
                $values[] = current_time('Y-m-d H:i:s');
                $values[] = !empty($form_data['settings']['form_title']) ? $form_data['settings']['form_title'] : 'Form';
                $values[] = $entry_id;
            }
            
            // Add form fields
            foreach ($fields as $field_id => $field) {
                
                // Skip certain field types
                if (in_array($field['type'], array('pagebreak', 'divider', 'html', 'content'))) {
                    continue;
                }
                
                // Get field label
                $label = !empty($field['name']) ? $field['name'] : 'Field ' . $field_id;
                $headers[] = $label;
                
                // Get field value
                $value = '';
                
                if (!empty($field['value'])) {
                    if (is_array($field['value'])) {
                        // Handle arrays (checkboxes, multiple choice)
                        $value = implode(', ', array_filter($field['value']));
                    } else {
                        $value = $field['value'];
                    }
                }
                
                $values[] = $value;
            }
            
            // Prepare payload
            $payload = array(
                'sheetName' => $sheet_name,
                'headers' => $headers,
                'values' => $values,
            );
            
            // Send to Google Sheets
            $response = wp_remote_post($webhook_url, array(
                'body' => wp_json_encode($payload),
                'headers' => array(
                    'Content-Type' => 'application/json',
                ),
                'timeout' => 15,
                'sslverify' => true,
            ));
            
            // Handle response
            if (is_wp_error($response)) {
                $this->log_error('HTTP Error: ' . $response->get_error_message(), $form_data, $entry);
                $result['failed']++;
                continue;
            }
            
            $status_code = wp_remote_retrieve_response_code($response);
            $was_success = in_array($status_code, array(200, 302, 400), true);
            
            if ($was_success) {
                $result['succeeded']++;
            } else {
                $result['failed']++;
            }
            
            // Log if enabled
            if (get_option('wfgs_enable_logging')) {
                $log_entry = array(
                    'timestamp' => current_time('mysql'),
                    'form_id' => $form_data['id'],
                    'form_name' => !empty($form_data['settings']['form_title']) ? $form_data['settings']['form_title'] : 'Form',
                    'entry_id' => $entry_id,
                    'sheet_name' => $sheet_name,
                    'status_code' => $status_code,
                    'status' => $was_success ? 'success' : 'error',
                );
                
                $logs = get_option('wfgs_logs', array());
                array_unshift($logs, $log_entry);
                $logs = array_slice($logs, 0, 100);
                update_option('wfgs_logs', $logs);
            }
        }

        return $result;
    }
    
    /**
     * Log error
     */
    private function log_error($message, $form_data, $entry) {
        if (get_option('wfgs_enable_logging')) {
            error_log('WPForms Google Sheets Error: ' . $message);
        }
    }

    /**
     * Sanitize the outbound webhook URL and enforce allowed hosts.
     */
    private function sanitize_webhook_url($url) {
        $url = esc_url_raw(trim((string) $url));

        if (empty($url) || !wp_http_validate_url($url)) {
            return '';
        }

        $parts = wp_parse_url($url);

        if (empty($parts['scheme']) || strtolower($parts['scheme']) !== 'https' || empty($parts['host'])) {
            return '';
        }

        $allowed_hosts = array(
            'script.google.com',
            'script.googleusercontent.com',
        );

        if (!in_array(strtolower($parts['host']), $allowed_hosts, true)) {
            return '';
        }

        return $url;
    }

    /**
     * Keep sheet names predictable for the receiving Apps Script.
     */
    private function sanitize_sheet_name($sheet_name) {
        $sheet_name = sanitize_text_field((string) $sheet_name);
        $sheet_name = preg_replace('/[\r\n\t]+/', ' ', $sheet_name);
        $sheet_name = trim($sheet_name);

        if ($sheet_name === '') {
            return 'Sheet1';
        }

        return substr($sheet_name, 0, 100);
    }
    
    /**
     * Output provider connection settings
     */
    public function output_options($connection_id = '', $connection = array(), $form_id = '') {
        
        // Get default webhook URL
        $default_webhook = get_option('wfgs_default_webhook_url');
        $has_default = !empty($default_webhook);
        
        ob_start();
        ?>
        <div class="wpforms-provider-connections-group">
            
            <!-- Connection Name -->
            <div class="wpforms-provider-connections-group-name">
                <input type="text" 
                       name="providers[<?php echo esc_attr(self::SLUG); ?>][<?php echo esc_attr($connection_id); ?>][connection_name]"
                       value="<?php echo !empty($connection['connection_name']) ? esc_attr($connection['connection_name']) : 'Google Sheets Connection'; ?>"
                       placeholder="<?php esc_attr_e('Connection Name', 'wpforms-google-sheets'); ?>"
                       class="wpforms-connection-name">
            </div>
            
            <!-- Enable/Disable -->
            <div class="wpforms-provider-connections-group-toggle">
                <input type="checkbox" 
                       name="providers[<?php echo esc_attr(self::SLUG); ?>][<?php echo esc_attr($connection_id); ?>][connection_enabled]"
                       value="1"
                       <?php checked(!empty($connection['connection_enabled']), true); ?>
                       id="wpforms-provider-<?php echo esc_attr(self::SLUG); ?>-<?php echo esc_attr($connection_id); ?>-enabled">
                <label for="wpforms-provider-<?php echo esc_attr(self::SLUG); ?>-<?php echo esc_attr($connection_id); ?>-enabled">
                    <?php esc_html_e('Enable Connection', 'wpforms-google-sheets'); ?>
                </label>
            </div>
            
            <!-- Webhook URL -->
            <div class="wpforms-provider-connections-group-field">
                <label>
                    <?php esc_html_e('Webhook URL', 'wpforms-google-sheets'); ?>
                    <?php if ($has_default): ?>
                        <span style="color: #666; font-weight: normal; font-size: 12px;">
                            (<?php esc_html_e('Leave empty to use default', 'wpforms-google-sheets'); ?>)
                        </span>
                    <?php endif; ?>
                </label>
                <input type="url" 
                       name="providers[<?php echo esc_attr(self::SLUG); ?>][<?php echo esc_attr($connection_id); ?>][webhook_url]"
                       value="<?php echo !empty($connection['webhook_url']) ? esc_url($connection['webhook_url']) : ''; ?>"
                       placeholder="https://script.google.com/macros/s/YOUR_SCRIPT_ID/exec"
                       class="wpforms-provider-webhook-url">
                
                <?php if ($has_default): ?>
                    <p class="note" style="margin: 5px 0 0 0; color: #666; font-size: 12px;">
                        ✅ <?php esc_html_e('Default webhook is configured in plugin settings', 'wpforms-google-sheets'); ?>
                    </p>
                <?php else: ?>
                    <p class="note" style="margin: 5px 0 0 0; color: #d63638; font-size: 12px;">
                        ⚠️ <?php _e('No default webhook configured. Please enter a URL or set default in <a href="' . admin_url('options-general.php?page=wpforms-google-sheets') . '" target="_blank">plugin settings</a>.', 'wpforms-google-sheets'); ?>
                    </p>
                <?php endif; ?>
            </div>
            
            <!-- Sheet Name -->
            <div class="wpforms-provider-connections-group-field">
                <label>
                    <?php esc_html_e('Sheet Tab Name', 'wpforms-google-sheets'); ?>
                </label>
                <input type="text" 
                       name="providers[<?php echo esc_attr(self::SLUG); ?>][<?php echo esc_attr($connection_id); ?>][sheet_name]"
                       value="<?php echo !empty($connection['sheet_name']) ? esc_attr($connection['sheet_name']) : 'Sheet1'; ?>"
                       placeholder="Sheet1"
                       class="wpforms-provider-sheet-name">
                <p class="note" style="margin: 5px 0 0 0; color: #666; font-size: 12px;">
                    <?php esc_html_e('Name of the sheet tab. Will be created if it doesn\'t exist.', 'wpforms-google-sheets'); ?>
                </p>
            </div>
            
            <!-- Include Metadata -->
            <div class="wpforms-provider-connections-group-field">
                <label>
                    <input type="checkbox" 
                           name="providers[<?php echo esc_attr(self::SLUG); ?>][<?php echo esc_attr($connection_id); ?>][include_metadata]"
                           value="1"
                           <?php checked(!empty($connection['include_metadata']), true); ?>>
                    <?php esc_html_e('Include metadata (timestamp, form name, entry ID)', 'wpforms-google-sheets'); ?>
                </label>
            </div>
            
            <!-- Help Text -->
            <div class="wpforms-provider-connections-group-field" style="background: #f0f6fc; padding: 15px; border-left: 3px solid #0073aa; margin-top: 15px;">
                <h4 style="margin-top: 0;"><?php esc_html_e('How it works:', 'wpforms-google-sheets'); ?></h4>
                <ol style="margin: 0; padding-left: 20px; line-height: 1.8;">
                    <li><?php esc_html_e('User submits this form', 'wpforms-google-sheets'); ?></li>
                    <li><?php esc_html_e('Data is sent to your Google Sheet', 'wpforms-google-sheets'); ?></li>
                    <li><?php esc_html_e('Headers are added automatically (first submission)', 'wpforms-google-sheets'); ?></li>
                    <li><?php esc_html_e('Each submission creates a new row', 'wpforms-google-sheets'); ?></li>
                </ol>
            </div>
            
        </div>
        <?php
        
        return ob_get_clean();
    }
    
    /**
     * Provider connection conditional options HTML.
     */
    public function output_conditionals($connection_id = '', $connection = array(), $form = '') {
        if (!function_exists('wpforms_conditional_logic')) {
            return '';
        }

        return wpforms_conditional_logic()->builder_block(
            array(
                'form'       => $this->form_data,
                'type'       => 'panel',
                'panel'      => $this->slug,
                'parent'     => 'providers',
                'subsection' => $connection_id,
            ),
            false
        );
    }
    
    /**
     * Builder output (shown in form builder)
     */
    public function builder_output() {
        
        $form_id = absint($_GET['form_id']);
        
        if (empty($form_id)) {
            return;
        }
        
        ?>
        <div class="wpforms-panel-content-section wpforms-panel-content-section-<?php echo esc_attr(self::SLUG); ?>" id="<?php echo esc_attr(self::SLUG); ?>-provider" data-provider-name="<?php echo esc_attr(self::NAME); ?>">
            
            <div class="wpforms-panel-content-section-title">
                <?php echo esc_html(self::NAME); ?>
                <button class="wpforms-provider-connections-add" data-form_id="<?php echo absint($form_id); ?>" data-provider="<?php echo esc_attr(self::SLUG); ?>" data-type="<?php echo esc_attr(strtolower($this->type)); ?>">
                    <?php esc_html_e('Add New Connection', 'wpforms-google-sheets'); ?>
                </button>
            </div>
            
            <div class="wpforms-provider-connections-wrap wpforms-clear">
                <div class="wpforms-provider-connections">
                    <?php 
                    // Loop over existing connections for this form and output them
                    $form_data = $this->form_data;
                    if (!empty($form_data['providers'][self::SLUG])) {
                        foreach ($form_data['providers'][self::SLUG] as $connection_id => $connection) {
                            echo $this->output_connection($connection_id, $connection, $form_data);
                        }
                    }
                    ?>
                </div>
            </div>
            
        </div>
        <?php
    }
}
