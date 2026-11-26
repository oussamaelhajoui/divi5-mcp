<?php
namespace Divi5Mcp\Wp;

/**
 * The PageSpeed Insights API key field on Settings > Divi 5 MCP, so the owner can store the key without pasting it in
 * a chat. The key is never printed back: the field is a password input that stays empty, with "stored" or "not set".
 *
 * Wiring: AdminPage::boot() calls PsiKeyField::boot(); AdminPage::render() calls PsiKeyField::render().
 */
final class PsiKeyField
{
    const ACTION = 'divi5_mcp_save_psi_key';

    public static function boot(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'save']);
    }

    public static function render(): void
    {
        $has = PerformanceService::hasKey();
        echo '<h2>PageSpeed Insights API key</h2>';
        echo '<p>Used by measure_performance and get_lighthouse_report. Without a key the small quota shared by every site applies and Google may answer 429. Create a key in the Google Cloud console with the PageSpeed Insights API enabled. The key is stored on this site only (not autoloaded) and is never shown to the AI or on this page.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        wp_nonce_field(self::ACTION);
        echo '<p>Status: <strong>' . ($has ? 'a key is stored' : 'no key stored') . '</strong></p>';
        echo '<p><label>New key <input type="password" name="psi_api_key" value="" autocomplete="off" class="regular-text"></label></p>';
        if ($has) {
            echo '<p><label><input type="checkbox" name="psi_api_key_remove" value="1"> Remove the stored key</label></p>';
        }
        submit_button('Save key', 'secondary');
        echo '</form>';
    }

    public static function save(): void
    {
        if (!current_user_can(AdminPage::CAPABILITY)) {
            wp_die(esc_html__('You are not allowed to change the Divi 5 MCP settings.'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $remove = !empty($_POST['psi_api_key_remove']);
        $key = isset($_POST['psi_api_key']) && is_string($_POST['psi_api_key']) ? trim((string) wp_unslash($_POST['psi_api_key'])) : '';
        $result = 'unchanged';
        if ($remove) {
            PerformanceService::storeKey('');
            $result = 'removed';
        } elseif ($key !== '') {
            if (PerformanceService::keyLooksValid($key)) {
                PerformanceService::storeKey($key);
                $result = 'saved';
            } else {
                $result = 'invalid';
            }
        }
        wp_safe_redirect(add_query_arg(['page' => AdminPage::SLUG, 'divi5_mcp_psi' => $result], admin_url('options-general.php')));
        exit;
    }

    public static function notice(): void
    {
        $state = isset($_GET['divi5_mcp_psi']) && is_string($_GET['divi5_mcp_psi']) ? sanitize_key(wp_unslash($_GET['divi5_mcp_psi'])) : '';
        $messages = ['saved' => ['success', 'PageSpeed Insights API key saved.'], 'removed' => ['success', 'PageSpeed Insights API key removed.'], 'invalid' => ['error', 'That does not look like a Google API key (20-100 letters, digits, - and _). Nothing was stored.'], 'unchanged' => ['info', 'No key entered; nothing changed.']];
        if (isset($messages[$state])) {
            echo '<div class="notice notice-' . esc_attr($messages[$state][0]) . '"><p>' . esc_html($messages[$state][1]) . '</p></div>';
        }
    }
}
