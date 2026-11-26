<?php
namespace Divi5Mcp\Wp;

/** Whether this site runs a Divi 5 recent enough for the page tools. */
final class DiviSupport
{
    const MINIMUM = '5.1';

    /**
     * @param string|null $version ET_BUILDER_VERSION, null when Divi is not active
     * @return array{available: bool, reason: string}
     */
    public static function evaluate(?string $version): array
    {
        if ($version === null || $version === '') {
            return ['available' => false, 'reason' => 'Divi is not active on this site (ET_BUILDER_VERSION is not defined), so the page tools are switched off.'];
        }
        if (!version_compare($version, self::MINIMUM, '>=')) {
            return ['available' => false, 'reason' => sprintf('Divi %s is active, but the page tools need Divi %s or newer.', $version, self::MINIMUM)];
        }
        return ['available' => true, 'reason' => sprintf('Divi %s is active.', $version)];
    }

    /** @return array{available: bool, reason: string} */
    public static function status(): array
    {
        return self::evaluate(defined('ET_BUILDER_VERSION') ? (string) constant('ET_BUILDER_VERSION') : null);
    }
}
