<?php
namespace Divi5Mcp\Tracking;

/** Formats of the public Google tag IDs (pure). None of these is a secret: they are printed in every page source. */
final class TagIds
{
    /** Google Tag Manager container, the rule GTM4WP itself uses. */
    const GTM = '/^GTM-[A-Z0-9]+$/D';
    /** Google Analytics 4 measurement ID. */
    const GA4 = '/^G-[A-Z0-9]{4,}$/D';

    public static function isGtm($id): bool
    {
        return is_string($id) && preg_match(self::GTM, $id) === 1;
    }

    public static function isGa4($id): bool
    {
        return is_string($id) && preg_match(self::GA4, $id) === 1;
    }

    /** gtm | ga4 | google_tag | ads | floodlight | adsense | null */
    public static function kind($id): ?string
    {
        if (!is_string($id) || $id === '') {
            return null;
        }
        if (self::isGtm($id)) {
            return 'gtm';
        }
        if (self::isGa4($id)) {
            return 'ga4';
        }
        if (preg_match('/^GT-[A-Z0-9]+$/D', $id)) {
            return 'google_tag';
        }
        if (preg_match('/^AW-[0-9]+$/D', $id)) {
            return 'ads';
        }
        if (preg_match('/^DC-[0-9]+$/D', $id)) {
            return 'floodlight';
        }
        if (preg_match('/^ca-pub-[0-9]+$/D', $id)) {
            return 'adsense';
        }
        return null;
    }
}
