<?php
namespace Divi5Mcp\Wp;

/** Brand, main keyword and service area of this site, kept in one option. */
final class SiteProfile
{
    const OPTION = 'divi5_mcp_site_profile';
    const FIELDS = ['brand', 'primary_keyword', 'location'];
    const MAX_LENGTH = 80;
    const BRAND_SLUG_MAX = 40;
    const FILENAME_MAX = 80;
    const FLAG = 'brand_in_filenames';

    /** @return array{brand: string, primary_keyword: string, location: string, brand_in_filenames: bool} as stored */
    public static function stored(): array
    {
        $option = get_option(self::OPTION, []);
        $option = is_array($option) ? $option : [];
        $out = [];
        foreach (self::FIELDS as $field) {
            $out[$field] = isset($option[$field]) && is_string($option[$field]) ? $option[$field] : '';
        }
        $out[self::FLAG] = !empty($option[self::FLAG]);
        return $out;
    }

    /**
     * The profile with the brand falling back to the site name.
     *
     * @return array{brand: string, brand_slug: string, primary_keyword: string, location: string, defaults_used: string[]}
     */
    public static function resolved(): array
    {
        $profile = self::stored();
        $defaults = [];
        if (trim($profile['brand']) === '') {
            $profile['brand'] = (string) get_bloginfo('name');
            $defaults[] = 'brand';
        }
        return [
            'brand' => $profile['brand'],
            'brand_slug' => sanitize_title($profile['brand']),
            'primary_keyword' => $profile['primary_keyword'],
            'location' => $profile['location'],
            'brand_in_filenames' => $profile[self::FLAG],
            'defaults_used' => $defaults,
        ];
    }

    /**
     * @param array<string, string|bool> $values only the given fields change
     * @return array{brand: string, primary_keyword: string, location: string, brand_in_filenames: bool}
     */
    public static function save(array $values): array
    {
        $profile = self::stored();
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $values)) {
                $profile[$field] = sanitize_text_field((string) $values[$field]);
            }
        }
        if (array_key_exists(self::FLAG, $values)) {
            $profile[self::FLAG] = (bool) $values[self::FLAG];
        }
        update_option(self::OPTION, $profile, false);
        return self::stored();
    }

    /**
     * Appends the brand slug to a file name unless it is already part of it.
     * The brand slug is capped at 40 characters, the result at 80. When the suffix does not fit,
     * the descriptive part is shortened, never the brand. An empty brand slug only caps.
     */
    public static function withBrand(string $slug, string $brandSlug): string
    {
        $brand = trim(substr($brandSlug, 0, self::BRAND_SLUG_MAX), '-');
        if ($brand === '' || strpos($slug, $brand) !== false) {
            return trim(substr($slug, 0, self::FILENAME_MAX), '-');
        }
        $suffix = '-' . $brand;
        $base = trim(substr($slug, 0, max(0, self::FILENAME_MAX - strlen($suffix))), '-');
        return $base === '' ? $brand : $base . $suffix;
    }
}
