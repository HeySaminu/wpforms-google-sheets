<?php
/**
 * Uninstall WPForms Google Sheets Integration.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('wfgs_default_webhook_url');
delete_option('wfgs_enable_logging');
delete_option('wfgs_logs');
