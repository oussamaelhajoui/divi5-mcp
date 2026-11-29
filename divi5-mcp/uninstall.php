<?php
// Runs when the plugin is deleted in wp-admin. Removes secrets and pending codes; design data, histories and the audit log stay
// so a reinstall keeps working and the record of changes is not lost. Remove those by hand if wanted (options divi5_mcp_*, tables *_divi5_mcp_log and *_divi5_mcp_rate).
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
global $wpdb;
delete_option('divi5_mcp_performance');
delete_option('divi5_mcp_app_password_clients'); // which application passwords called the endpoint
delete_option('divi5_mcp_app_password_lockdown');
delete_option('divi5_mcp_ffmpeg_lock');
delete_option('divi5_mcp_hardening'); // the switches are not enforced once the plugin is gone
// Per-page structured data is output by this plugin only; without it the meta is dead weight.
delete_post_meta_by_key('_divi5_mcp_structured_data');
delete_post_meta_by_key('_divi5_mcp_structured_data_history');
delete_option('divi5_mcp_site_code'); // site code snippets (set_site_code) and their snapshots
delete_option('divi5_mcp_site_code_snapshots');
delete_option('divi5_mcp_site_files'); // root text files (set_site_file): index, texts and versions
delete_option('divi5_mcp_site_files_history');
// Kept copies of the child theme's functions.php/style.css (often holding API keys) and their index.
delete_option('divi5_mcp_theme_file_versions');
delete_option('divi5_mcp_theme_file_lock');
$divi5McpVersions = WP_CONTENT_DIR . '/divi5-mcp-rollback/theme-files';
foreach (is_dir($divi5McpVersions) ? (glob($divi5McpVersions . '/*') ?: []) : [] as $divi5McpFile) {
    if (is_file($divi5McpFile) && !is_link($divi5McpFile)) {
        @unlink($divi5McpFile);
    }
}
@rmdir($divi5McpVersions);
// Snapshots of Gravity Forms forms (with their notification recipients), settings and Analytics feeds.
delete_option('divi5_mcp_gf_form_snapshots');
delete_option('divi5_mcp_gf_settings_snapshots');
delete_option('divi5_mcp_gf_feed_snapshots');
delete_option('divi5_mcp_offerte_snapshots'); // earlier Offerte Wizard settings, with the recipient address
// Previous custom field values of posts (set_field_values) can hold personal data; the field group snapshots go with them.
delete_option('divi5_mcp_acf_value_snapshots');
delete_option('divi5_mcp_acf_group_snapshots');
delete_option('divi5_mcp_trp_alt_and_meta'); // translate_alt_and_meta switch (the accessors are this plugin's)
// Connected apps (OAuth): clients, connections, hashed codes and tokens, and the two access switches.
foreach (['divi5_mcp_oauth_tokens', 'divi5_mcp_oauth_grants', 'divi5_mcp_oauth_clients'] as $divi5McpTable) {
    $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . $divi5McpTable);
}
delete_option('divi5_mcp_oauth_schema');
delete_option('divi5_mcp_oauth_pruned');
delete_option('divi5_mcp_access');
delete_option('divi5_mcp_oauth');
delete_option('divi5_mcp_oauth_documents');
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'divi5\_mcp\_site\_file\_%'");
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'divi5\_mcp\_cc\_%' OR option_name LIKE 'divi5\_mcp\_tmp\_%' OR option_name LIKE '\_transient\_divi5\_mcp\_%' OR option_name LIKE '\_transient\_timeout\_divi5\_mcp\_%'");
