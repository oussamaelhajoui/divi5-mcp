<?php
namespace Divi5Mcp\Seo;

/** Validates a business profile and builds ONE schema.org LocalBusiness JSON-LD node from it. Pure. */
final class LocalBusinessSchema
{
    const TYPES = [
        'LocalBusiness', 'HomeAndConstructionBusiness', 'GeneralContractor', 'Plumber', 'Electrician', 'RoofingContractor',
        'HousePainter', 'Locksmith', 'MovingCompany', 'Store', 'Restaurant', 'ProfessionalService',
    ];
    const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
    const PAGES = ['front', 'all'];
    const FIELDS = ['name', 'type', 'street', 'postal_code', 'city', 'region', 'country', 'phone', 'email', 'url', 'geo', 'opening_hours', 'area_served', 'price_range', 'same_as', 'image_id', 'pages'];
    /** Needed for a complete profile (audit_site_seo). */
    const REQUIRED_FOR_COMPLETE = ['name', 'type', 'street', 'postal_code', 'city', 'country', 'phone'];

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> only the fields that were given, cleaned
     * @throws \InvalidArgumentException with a message that says what is wrong and what is valid
     */
    public static function validate(array $input): array
    {
        $unknown = array_diff(array_map('strval', array_keys($input)), self::FIELDS);
        if (count($unknown) > 0) {
            throw new \InvalidArgumentException('Unknown field(s): ' . implode(', ', $unknown) . '. Valid: ' . implode(', ', self::FIELDS) . '.');
        }
        $out = [];
        if (array_key_exists('name', $input)) {
            $out['name'] = self::text($input['name'], 'name', 120, true);
        }
        if (array_key_exists('type', $input)) {
            if (!is_string($input['type']) || !in_array($input['type'], self::TYPES, true)) {
                throw new \InvalidArgumentException('"type" must be one of: ' . implode(', ', self::TYPES) . '.');
            }
            $out['type'] = $input['type'];
        }
        foreach (['street' => 200, 'city' => 100, 'region' => 100, 'price_range' => 20] as $key => $max) {
            if (array_key_exists($key, $input)) {
                $out[$key] = self::text($input[$key], $key, $max, false);
            }
        }
        if (array_key_exists('postal_code', $input)) {
            $out['postal_code'] = self::text($input['postal_code'], 'postal_code', 20, false);
        }
        if (array_key_exists('country', $input)) {
            $c = is_string($input['country']) ? strtoupper(trim($input['country'])) : '';
            if ($c !== '' && preg_match('/^[A-Z]{2}$/', $c) !== 1) {
                throw new \InvalidArgumentException('"country" must be an ISO 3166-1 alpha-2 code such as NL, BE or DE.');
            }
            $out['country'] = $c;
        }
        if (array_key_exists('phone', $input)) {
            $p = is_string($input['phone']) ? trim($input['phone']) : '';
            if ($p !== '' && (preg_match('/^[0-9 +().\-]{6,30}$/', $p) !== 1 || strlen(preg_replace('/\D/', '', $p)) < 6)) {
                throw new \InvalidArgumentException('"phone" must be a phone number such as +31 40 123 45 67 (digits, spaces and + - ( ) . only).');
            }
            $out['phone'] = $p;
        }
        if (array_key_exists('email', $input)) {
            $e = is_string($input['email']) ? trim($input['email']) : '';
            if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) === false) {
                throw new \InvalidArgumentException('"email" must be a valid e-mail address.');
            }
            $out['email'] = $e;
        }
        if (array_key_exists('url', $input)) {
            $out['url'] = self::url($input['url'], 'url');
        }
        if (array_key_exists('geo', $input)) {
            $out['geo'] = self::geo($input['geo']);
        }
        if (array_key_exists('opening_hours', $input)) {
            $out['opening_hours'] = self::hours($input['opening_hours']);
        }
        if (array_key_exists('area_served', $input)) {
            $out['area_served'] = self::list($input['area_served'], 'area_served', 20, false);
        }
        if (array_key_exists('same_as', $input)) {
            $out['same_as'] = self::list($input['same_as'], 'same_as', 20, true);
        }
        if (array_key_exists('image_id', $input)) {
            if (!is_numeric($input['image_id']) || (int) $input['image_id'] < 0) {
                throw new \InvalidArgumentException('"image_id" must be the ID of an image in the media library (0 clears it).');
            }
            $out['image_id'] = (int) $input['image_id'];
        }
        if (array_key_exists('pages', $input)) {
            if (!is_string($input['pages']) || !in_array($input['pages'], self::PAGES, true)) {
                throw new \InvalidArgumentException('"pages" must be "front" (front page only, default) or "all".');
            }
            $out['pages'] = $input['pages'];
        }
        return $out;
    }

    /** @return string[] required fields that are empty */
    public static function missing(array $profile): array
    {
        $missing = [];
        foreach (self::REQUIRED_FOR_COMPLETE as $key) {
            if (!isset($profile[$key]) || (is_string($profile[$key]) && trim($profile[$key]) === '')) {
                $missing[] = $key;
            }
        }
        return $missing;
    }

    /**
     * @param array<string, mixed> $profile validated profile; optional context keys: site_url, organization_id,
     *        website_id, image_url (the image_id resolved to a URL by the caller)
     * @return array<string, mixed> the node (no @context)
     */
    public static function build(array $profile): array
    {
        $site = isset($profile['site_url']) && is_string($profile['site_url']) ? rtrim($profile['site_url'], '/') . '/' : '';
        $node = [
            '@type' => isset($profile['type']) && is_string($profile['type']) && $profile['type'] !== '' ? $profile['type'] : 'LocalBusiness',
            '@id' => $site . '#localbusiness',
            'name' => self::s($profile, 'name'),
            'url' => self::s($profile, 'url') !== '' ? self::s($profile, 'url') : $site,
            'telephone' => self::s($profile, 'phone'),
            'email' => self::s($profile, 'email'),
            'priceRange' => self::s($profile, 'price_range'),
            'image' => self::s($profile, 'image_url'),
        ];
        $address = [
            '@type' => 'PostalAddress',
            'streetAddress' => self::s($profile, 'street'),
            'postalCode' => self::s($profile, 'postal_code'),
            'addressLocality' => self::s($profile, 'city'),
            'addressRegion' => self::s($profile, 'region'),
            'addressCountry' => self::s($profile, 'country'),
        ];
        if (count($address) > 1 && self::hasValue($address)) {
            $node['address'] = $address;
        }
        if (isset($profile['geo']) && is_array($profile['geo']) && isset($profile['geo']['lat'], $profile['geo']['lng'])) {
            $node['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float) $profile['geo']['lat'], 'longitude' => (float) $profile['geo']['lng']];
        }
        $specs = [];
        foreach (isset($profile['opening_hours']) && is_array($profile['opening_hours']) ? $profile['opening_hours'] : [] as $row) {
            if (is_array($row) && isset($row['days'], $row['opens'], $row['closes'])) {
                $specs[] = ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => array_values((array) $row['days']), 'opens' => (string) $row['opens'], 'closes' => (string) $row['closes']];
            }
        }
        if (count($specs) > 0) {
            $node['openingHoursSpecification'] = $specs;
        }
        if (!empty($profile['area_served']) && is_array($profile['area_served'])) {
            $node['areaServed'] = array_values($profile['area_served']);
        }
        if (!empty($profile['same_as']) && is_array($profile['same_as'])) {
            $node['sameAs'] = array_values($profile['same_as']);
        }
        if (!empty($profile['organization_id']) && is_string($profile['organization_id'])) {
            $node['parentOrganization'] = ['@id' => $profile['organization_id']];
        }
        if (!empty($profile['website_id']) && is_string($profile['website_id'])) {
            $node['isPartOf'] = ['@id' => $profile['website_id']];
        }
        return self::clean($node);
    }

    // ---------------------------------------------------------------- helpers

    /** @param array<string, mixed> $a */
    private static function s(array $a, string $k): string
    {
        return isset($a[$k]) && is_string($a[$k]) ? trim($a[$k]) : '';
    }

    /** @param array<string, mixed> $a */
    private static function hasValue(array $a): bool
    {
        foreach ($a as $k => $v) {
            if ($k !== '@type' && $v !== '' && $v !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private static function clean(array $node): array
    {
        foreach ($node as $k => $v) {
            if (is_array($v)) {
                $isList = array_keys($v) === range(0, count($v) - 1);
                $v = $isList ? $v : self::clean($v);
                $node[$k] = $v;
                if (count($v) === 0 || (!$isList && count($v) === 1 && isset($v['@type']))) {
                    unset($node[$k]);
                }
            } elseif ($v === '' || $v === null) {
                unset($node[$k]);
            }
        }
        return $node;
    }

    /** @param mixed $v */
    private static function text($v, string $name, int $max, bool $required): string
    {
        if (!is_string($v)) {
            throw new \InvalidArgumentException(sprintf('"%s" must be text.', $name));
        }
        $t = trim(preg_replace('/\s+/u', ' ', strip_tags($v)) ?? '');
        if ($required && $t === '') {
            throw new \InvalidArgumentException(sprintf('"%s" is required.', $name));
        }
        if (mb_strlen($t, 'UTF-8') > $max) {
            throw new \InvalidArgumentException(sprintf('"%s" is too long (%d characters; maximum %d).', $name, mb_strlen($t, 'UTF-8'), $max));
        }
        if (strpos($t, '#') !== false) {
            throw new \InvalidArgumentException(sprintf('"%s" may not contain "#": All in One SEO would treat it as a smart tag.', $name));
        }
        return $t;
    }

    /**
     * A profile with its keys sorted at every level (list order kept), so two profiles can be compared with === and
     * only differences in content count, not in key order after an option round trip. Pure.
     *
     * @param array<string, mixed> $profile
     * @return array<string, mixed>
     */
    public static function canonical(array $profile): array
    {
        $isList = $profile === [] || array_keys($profile) === range(0, count($profile) - 1);
        foreach ($profile as $k => $v) {
            if (is_array($v)) {
                $profile[$k] = self::canonical($v);
            }
        }
        if (!$isList) {
            ksort($profile);
        }
        return $profile;
    }

    /** @param mixed $v */
    private static function url($v, string $name): string
    {
        $u = is_string($v) ? trim($v) : '';
        if ($u === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $u) !== 1 || filter_var($u, FILTER_VALIDATE_URL) === false || strpbrk($u, '<>"\'') !== false) {
            throw new \InvalidArgumentException(sprintf('"%s" must be a full http(s) URL such as https://example.com/ (without the characters < > " or \').', $name));
        }
        return $u;
    }

    /**
     * @param mixed $v
     * @return string[]
     */
    private static function list($v, string $name, int $max, bool $urls): array
    {
        if (!is_array($v) || (count($v) > 0 && array_keys($v) !== range(0, count($v) - 1))) {
            throw new \InvalidArgumentException(sprintf('"%s" must be a list of text values.', $name));
        }
        if (count($v) > $max) {
            throw new \InvalidArgumentException(sprintf('"%s" has %d entries; the maximum is %d.', $name, count($v), $max));
        }
        $out = [];
        foreach ($v as $item) {
            $clean = $urls ? self::url($item, $name) : self::text($item, $name, 100, false);
            if ($clean !== '') {
                $out[] = $clean;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * @param mixed $v
     * @return array{lat: float, lng: float}|array{}
     */
    private static function geo($v): array
    {
        if ($v === null || $v === [] || $v === '') {
            return [];
        }
        if (!is_array($v) || !isset($v['lat'], $v['lng']) || !is_numeric($v['lat']) || !is_numeric($v['lng'])) {
            throw new \InvalidArgumentException('"geo" must be {lat, lng} with numbers (for example {"lat": 51.44, "lng": 5.47}), or {} to clear it.');
        }
        $lat = (float) $v['lat'];
        $lng = (float) $v['lng'];
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            throw new \InvalidArgumentException('"geo" is out of range: lat must be -90 to 90 and lng -180 to 180.');
        }
        return ['lat' => $lat, 'lng' => $lng];
    }

    /**
     * @param mixed $v
     * @return array<int, array{days: string[], opens: string, closes: string}>
     */
    private static function hours($v): array
    {
        if (!is_array($v) || (count($v) > 0 && array_keys($v) !== range(0, count($v) - 1))) {
            throw new \InvalidArgumentException('"opening_hours" must be a list of {days, opens, closes}, for example [{"days": ["Monday","Tuesday"], "opens": "08:00", "closes": "17:00"}].');
        }
        $out = [];
        foreach ($v as $row) {
            if (!is_array($row) || !isset($row['days'], $row['opens'], $row['closes'])) {
                throw new \InvalidArgumentException('Every "opening_hours" entry needs days, opens and closes.');
            }
            $days = [];
            foreach (is_array($row['days']) ? $row['days'] : preg_split('/\s*,\s*/', (string) $row['days']) as $day) {
                $days[] = self::day($day);
            }
            if (count($days) === 0) {
                throw new \InvalidArgumentException('"opening_hours" days may not be empty.');
            }
            foreach (['opens', 'closes'] as $k) {
                if (!is_string($row[$k]) || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$|^24:00$/', $row[$k]) !== 1 || ($k === 'opens' && $row[$k] === '24:00')) {
                    throw new \InvalidArgumentException(sprintf('"opening_hours" %s must be a time such as 08:00 (24-hour, HH:MM).', $k));
                }
            }
            if (strcmp($row['opens'], $row['closes']) >= 0) {
                throw new \InvalidArgumentException(sprintf('"opening_hours": opens (%s) must be earlier than closes (%s). Use 24:00 for midnight; overnight hours or a lunch break need two entries.', $row['opens'], $row['closes']));
            }
            $out[] = ['days' => array_values(array_unique($days)), 'opens' => $row['opens'], 'closes' => $row['closes']];
        }
        return $out;
    }

    /** @param mixed $day */
    private static function day($day): string
    {
        $d = strtolower(trim(is_string($day) ? $day : ''));
        foreach (self::DAYS as $full) {
            if ($d !== '' && (strtolower($full) === $d || substr(strtolower($full), 0, 3) === $d)) {
                return $full;
            }
        }
        throw new \InvalidArgumentException('"opening_hours" days must be English day names (' . implode(', ', self::DAYS) . '), three-letter forms such as Mon allowed.');
    }
}
