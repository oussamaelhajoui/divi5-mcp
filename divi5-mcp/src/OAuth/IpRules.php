<?php
namespace Divi5Mcp\OAuth;

/** Which addresses the server may fetch a client metadata document from. Pure. */
final class IpRules
{
    /** Special-use IPv4 blocks (RFC 6890) that PHP's own private/reserved filters do not cover. */
    const EXTRA_BLOCKS = [
        ['100.64.0.0', 10],   // carrier-grade NAT
        ['192.0.0.0', 24],    // IETF protocol assignments
        ['192.0.2.0', 24],    // documentation
        ['192.88.99.0', 24],  // 6to4 relay
        ['198.18.0.0', 15],   // benchmarking
        ['198.51.100.0', 24], // documentation
        ['203.0.113.0', 24],  // documentation
        ['224.0.0.0', 4],     // multicast
        ['240.0.0.0', 4],     // reserved, broadcast
    ];

    /** A public, routable IPv4 address: not private, loopback, link-local, shared, multicast or reserved. */
    public static function isPublicV4(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $long = ip2long($ip);
        if ($long === false) {
            return false;
        }
        // Checked by hand as well: older PHP versions leave gaps in the reserved-range filter.
        $blocks = array_merge(self::EXTRA_BLOCKS, [['0.0.0.0', 8], ['10.0.0.0', 8], ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.168.0.0', 16]]);
        foreach ($blocks as $block) {
            $mask = -1 << (32 - $block[1]);
            if (($long & $mask) === (ip2long($block[0]) & $mask)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The address to connect to: the first one, provided EVERY resolved address is public (a name that also resolves
     * to an internal address is refused). Null when there is none.
     *
     * @param mixed $addresses list of IPv4 strings from the resolver
     */
    public static function pick($addresses): ?string
    {
        if (!is_array($addresses) || $addresses === []) {
            return null;
        }
        foreach ($addresses as $ip) {
            if (!is_string($ip) || !self::isPublicV4($ip)) {
                return null;
            }
        }
        return (string) reset($addresses);
    }
}
