<?php
namespace Divi5Mcp\Design;

/**
 * Reads design system values for the examples. A value that is not set is replaced by a neutral stand-in
 * (and reported in $defaults); opt() never substitutes. Pure.
 */
final class ExampleValues
{
    /** Neutral stand-ins, used (and reported) only for design system values that are not set. */
    const FALLBACK = [
        'colors.primary' => '#1f3a5f',
        'colors.accent' => '#d9731a',
        'colors.dark' => '#14213d',
        'colors.light' => '#f4f6f8',
        'colors.text' => '#222222',
        'fonts.heading' => 'Rubik',
        'fonts.body' => 'Lato',
        'fonts.heading_weight' => '700',
        'fonts.body_weight' => '400',
        'section_padding.desktop' => '80px',
        'section_padding.tablet' => '60px',
        'section_padding.phone' => '40px',
        'content_width' => '1200px',
        'radius' => '8px',
    ];

    /** @var array<string, mixed> */
    private $ds;
    /** @var array<string, bool> */
    public $defaults = [];
    /** @var string[] */
    public $warnings = [];
    /** @var array<string, string> brand, location of the site profile (empty strings when unknown) */
    public $profile;

    /**
     * @param array<string, mixed> $ds
     * @param array<string, string> $profile
     */
    public function __construct(array $ds, array $profile = [])
    {
        $this->ds = $ds;
        $this->profile = $profile + ['brand' => '', 'location' => ''];
    }

    /** A stored value (booleans as "1"/"0"), or null when it is not set; never recorded as a default. */
    public function opt(string $path): ?string
    {
        $cur = $this->ds;
        foreach (explode('.', $path) as $part) {
            if (!is_array($cur) || !isset($cur[$part]) || $cur[$part] === '') {
                return null;
            }
            $cur = $cur[$part];
        }
        if (is_array($cur)) {
            return null;
        }
        return is_bool($cur) ? ($cur ? '1' : '0') : (string) $cur;
    }

    public function get(string $path): string
    {
        $stored = $this->opt($path);
        if ($stored !== null) {
            return $stored;
        }
        $parts = explode('.', $path);
        if ($parts[0] === 'type_scale' && count($parts) === 3 && isset(DesignValues::TYPE_SCALE_DEFAULT[$parts[1]][$parts[2]])) {
            $this->defaults['type_scale.' . $parts[1]] = true;
            return DesignValues::TYPE_SCALE_DEFAULT[$parts[1]][$parts[2]];
        }
        $this->defaults[$path] = true;
        return (string) self::FALLBACK[$path];
    }

    /** Size of a type scale level ("h1", "h2", "h3", "body") on a device ("desktop", "tablet", "phone"). */
    public function size(string $level, string $device): string
    {
        return $this->get('type_scale.' . $level . '.' . $device);
    }
}
