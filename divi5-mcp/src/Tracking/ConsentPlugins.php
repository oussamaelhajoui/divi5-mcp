<?php
namespace Divi5Mcp\Tracking;

/** The common consent / cookie plugins and how to recognise an active one (pure). */
final class ConsentPlugins
{
    /** name => [plugin folders, constants, classes, functions] */
    const KNOWN = [
        'Complianz' => [['complianz-gdpr', 'complianz-gdpr-premium'], ['cmplz_version', 'CMPLZ_VERSION'], ['COMPLIANZ'], []],
        'CookieYes' => [['cookie-law-info', 'cookieyes'], ['CKY_VERSION', 'CLI_VERSION'], ['Cookie_Law_Info'], []],
        'Cookiebot' => [['cookiebot'], ['CYBOT_COOKIEBOT_VERSION'], ['cybot\\cookiebot\\lib\\Cookiebot_WP'], ['cookiebot_active']],
        'Borlabs Cookie' => [['borlabs-cookie'], ['BORLABS_COOKIE_VERSION'], [], []],
        'Real Cookie Banner' => [['real-cookie-banner', 'real-cookie-banner-pro'], ['RCB_VERSION', 'RCB_FILE'], [], []],
        'Cookie Notice' => [['cookie-notice'], [], ['Cookie_Notice'], []],
        'GDPR Cookie Compliance' => [['gdpr-cookie-compliance'], ['MOOVE_GDPR_VERSION'], [], []],
        'iubenda' => [['iubenda-cookie-law-solution'], ['IUBENDA_PLUGIN_URL'], ['iubenda'], []],
        'Termly' => [['uk-cookie-consent'], ['TERMLY_VERSION'], [], []],
        'Usercentrics' => [['usercentrics-consent-management-platform'], [], [], []],
        'WP Consent API' => [['wp-consent-api'], ['WP_CONSENT_API_VERSION'], [], ['wp_has_consent']],
    ];

    /**
     * @param string[] $activeFolders plugin folder names of the active plugins
     * @param callable $defined fn(string): bool
     * @param callable $classExists fn(string): bool
     * @param callable $functionExists fn(string): bool
     * @return string[] names
     */
    public static function detect(array $activeFolders, callable $defined, callable $classExists, callable $functionExists): array
    {
        $out = [];
        foreach (self::KNOWN as $name => $def) {
            $hit = array_intersect($def[0], $activeFolders) !== [];
            foreach ($def[1] as $constant) {
                $hit = $hit || $defined($constant);
            }
            foreach ($def[2] as $class) {
                $hit = $hit || $classExists($class);
            }
            foreach ($def[3] as $function) {
                $hit = $hit || $functionExists($function);
            }
            if ($hit) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /** Folder names from WordPress' active plugin list ("folder/file.php"). @param mixed $active @return string[] */
    public static function folders($active): array
    {
        $out = [];
        foreach (is_array($active) ? $active : [] as $key => $file) {
            $file = is_string($file) ? $file : (is_string($key) ? $key : ''); // network-active plugins are keyed by file
            if (strpos($file, '/') !== false) {
                $out[] = substr($file, 0, strpos($file, '/'));
            }
        }
        return array_values(array_unique($out));
    }
}
