<?php
namespace Divi5Mcp\Wp\Offerte;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Offerte\MappingRules;
use Divi5Mcp\Offerte\SettingsRules;

/**
 * The only place that calls into the Offerte Wizard plugin (namespace OfferteWizard): its settings, its own
 * sanitizer, its tracking payload builder and its request storage. Everything else in this folder goes through here,
 * so a missing class or method of another plugin version gives a clear answer instead of a fatal.
 */
final class Wizard
{
    const SETTINGS = 'OfferteWizard\\Settings';
    const ADMIN = 'OfferteWizard\\Admin';
    const PAYLOAD = 'OfferteWizard\\TrackingPayload';
    const PRICING = 'OfferteWizard\\Pricing';
    const STORAGE = 'OfferteWizard\\Storage';
    const RELEASES = 'https://github.com/oussamaelhajoui/wp-offerte-wizard/releases/latest';

    /** The plugin's version, or null when it is not active (or too old to have the settings class these tools use). */
    public static function version(): ?string
    {
        if (!defined('OW_VERSION') || !class_exists(self::SETTINGS)) {
            return null;
        }
        foreach (['get', 'defaults', 'sanitize'] as $method) {
            if (!method_exists(self::SETTINGS, $method)) {
                return null;
            }
        }
        return (string) constant('OW_VERSION');
    }

    public static function missingNote(): string
    {
        return 'Offerte Wizard is not active on this site, so there is nothing to read or change. It is not on wordpress.org: the owner downloads offerte-wizard.zip from ' . self::RELEASES . ' and uploads it in wp-admin > Plugins > Add New Plugin > Upload Plugin, then activates it.';
    }

    /** @throws ToolException */
    public static function requireActive(): void
    {
        if (self::version() === null) {
            throw new ToolException(self::missingNote());
        }
    }

    /** @return mixed|null a class constant of the plugin, or null */
    private static function constantOf(string $class, string $name)
    {
        return defined($class . '::' . $name) ? constant($class . '::' . $name) : null;
    }

    public static function optionName(): string
    {
        $name = self::constantOf(self::SETTINGS, 'OPTION');
        return is_string($name) && $name !== '' ? $name : 'ow_settings';
    }

    /** @return array<string, mixed> the plugin's current settings (its defaults filled in) */
    public static function settings(): array
    {
        $settings = call_user_func([self::SETTINGS, 'get']);
        return is_array($settings) ? $settings : [];
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        $defaults = call_user_func([self::SETTINGS, 'defaults']);
        return is_array($defaults) ? $defaults : [];
    }

    public static function defaultUpdateUrl(): string
    {
        $url = self::constantOf(self::SETTINGS, 'DEFAULT_UPDATE_URL');
        return is_string($url) ? $url : '';
    }

    /** The plugin's own lists of choices. @return array<string, string[]> */
    public static function live(): array
    {
        $out = [];
        foreach (['customer_mail' => [self::SETTINGS, 'CUSTOMER_MAIL'], 'mode' => [self::SETTINGS, 'MODES'], 'ai_provider' => [self::SETTINGS, 'PROVIDERS'], 'tracking' => [self::SETTINGS, 'TRACKING'], 'tracking_payload' => [self::PAYLOAD, 'PRESETS']] as $key => $source) {
            $list = class_exists($source[0]) ? self::constantOf($source[0], $source[1]) : null;
            if (is_array($list) && $list !== []) {
                $out[$key] = array_values(array_map('strval', $list));
            }
        }
        return $out;
    }

    /** Whether the installed version has the payload presets and the own mapping (1.10+). */
    public static function hasPayload(): bool
    {
        return class_exists(self::PAYLOAD) && method_exists(self::PAYLOAD, 'build') && method_exists(self::PAYLOAD, 'parseMapping') && method_exists(self::PAYLOAD, 'normalizeMapping');
    }

    /** @return array<string, array{0: string, 1: bool}> the plugin's TrackingPayload::SOURCES */
    public static function sources(): array
    {
        $sources = self::hasPayload() ? self::constantOf(self::PAYLOAD, 'SOURCES') : null;
        return is_array($sources) ? $sources : [];
    }

    public static function maxMappingLines(): int
    {
        $max = self::hasPayload() ? self::constantOf(self::PAYLOAD, 'MAX_LINES') : null;
        return is_int($max) && $max > 0 ? $max : MappingRules::MAX_LINES;
    }

    /** The plugin's own parser applied to one mapping line. */
    public static function acceptsMappingLine(string $line): bool
    {
        $parsed = call_user_func([self::PAYLOAD, 'parseMapping'], $line);
        return is_array($parsed) && count($parsed) === 1;
    }

    public static function normalizeMapping(string $text): string
    {
        return (string) call_user_func([self::PAYLOAD, 'normalizeMapping'], $text);
    }

    /**
     * What the plugin would store for a posted settings form, without storing it: its own Settings::sanitize().
     *
     * @param array<string, string> $form
     * @return array<string, mixed>
     */
    public static function sanitize(array $form): array
    {
        $out = call_user_func([self::SETTINGS, 'sanitize'], $form, self::settings());
        return is_array($out) ? $out : [];
    }

    /**
     * Saves a posted settings form the way the settings screen does: through the sanitize callback the plugin
     * registers for its option (Admin::sanitize, which calls Settings::sanitize and clears the update check).
     *
     * @param array<string, string> $form
     */
    public static function store(array $form): void
    {
        $option = self::optionName();
        if (has_filter('sanitize_option_' . $option)) {
            update_option($option, $form); // WordPress runs the registered callback itself
            return;
        }
        $clean = method_exists(self::ADMIN, 'sanitize') ? call_user_func([self::ADMIN, 'sanitize'], $form) : self::sanitize($form);
        if (!is_array($clean) || $clean === []) {
            throw new ToolException('Offerte Wizard returned no settings from its own save code; nothing was stored.');
        }
        update_option($option, $clean);
    }

    /**
     * The parameters of the tracking event for a request, from the plugin's own TrackingPayload::build().
     *
     * @param array<string, mixed> $request @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function payload(array $request, int $requestId, array $settings): array
    {
        $out = call_user_func([self::PAYLOAD, 'build'], $request, $requestId, $settings);
        return is_array($out) ? $out : [];
    }

    /** The plugin's price indication for a number of square metres, or null when it cannot be computed. */
    public static function pricing(float $walls, float $ceilings, bool $painting, array $settings): ?array
    {
        if (!class_exists(self::PRICING) || !method_exists(self::PRICING, 'compute')) {
            return null;
        }
        try {
            $out = call_user_func([self::PRICING, 'compute'], $walls, $ceilings, $painting, $settings);
            return is_array($out) ? $out : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ---------------------------------------------------------------------------------------------------- requests

    public static function hasStorage(): bool
    {
        return class_exists(self::STORAGE) && method_exists(self::STORAGE, 'data') && method_exists(self::STORAGE, 'status');
    }

    public static function requestPostType(): string
    {
        $type = class_exists(self::STORAGE) ? self::constantOf(self::STORAGE, 'POST_TYPE') : null;
        return is_string($type) && $type !== '' ? $type : 'ow_aanvraag';
    }

    /** @return array|null the stored request */
    public static function requestData(int $id): ?array
    {
        $data = call_user_func([self::STORAGE, 'data'], $id);
        return is_array($data) ? $data : null;
    }

    public static function requestStatus(int $id): string
    {
        return (string) call_user_func([self::STORAGE, 'status'], $id);
    }

    /** The typed state of the current settings. @return array<string, mixed> */
    public static function state(): array
    {
        return SettingsRules::state(self::settings());
    }
}
