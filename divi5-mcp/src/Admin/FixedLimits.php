<?php
namespace Divi5Mcp\Admin;

use Divi5Mcp\Mcp\ToolException;

/**
 * Limits that no setting switches off. Every user, plugin and settings tool goes through here. Pure: the WordPress
 * facts (who is connected, how many administrators exist, which plugins are protected) are passed in.
 */
final class FixedLimits
{
    const ADMIN_ROLE = 'administrator';

    /**
     * A role holding any of these can manage the site ("privileged"). The MCP gives such a role through the two-step
     * confirmation with a capitals warning in the preview, never sets a password for it, and never gives network
     * (manage_network*) capabilities or super-admin rights.
     */
    const MANAGER_CAPS = [
        'manage_options', 'promote_users', 'edit_users', 'create_users', 'install_plugins', 'activate_plugins',
        'edit_plugins', 'unfiltered_html', 'edit_theme_options', 'delete_users', 'remove_users', 'list_users',
        'edit_files', 'edit_themes', 'install_themes', 'switch_themes', 'delete_themes', 'update_core', 'update_plugins',
        'update_themes', 'delete_plugins', 'unfiltered_upload', 'export', 'import',
    ];

    /** The first site-manager capability a role holds (MANAGER_CAPS or any manage_network*), or null. */
    public static function managerCapability(array $roleCaps): ?string
    {
        foreach (self::MANAGER_CAPS as $cap) {
            if (!empty($roleCaps[$cap])) {
                return $cap;
            }
        }
        foreach ($roleCaps as $cap => $granted) {
            if ($granted && strpos((string) $cap, 'manage_network') === 0) {
                return (string) $cap;
            }
        }
        return null;
    }

    /** True when a role can manage the site (holds any MANAGER_CAPS or manage_network* capability). */
    public static function privilegedRole(array $roleCaps): bool
    {
        return self::managerCapability($roleCaps) !== null;
    }

    /** A new user with a privileged role always gets WordPress's set-password e-mail (the MCP never sets a password). */
    public static function forcedNotification(bool $privileged, bool $requested): bool
    {
        return $privileged || $requested;
    }

    /** The first granted manage_network* capability, or null. Such roles are never given through the MCP. */
    public static function networkCapability(array $roleCaps): ?string
    {
        foreach ($roleCaps as $cap => $granted) {
            if ($granted && strpos((string) $cap, 'manage_network') === 0) {
                return (string) $cap;
            }
        }
        return null;
    }

    /**
     * Why a user is a protected account, or null. Protected accounts are never deleted, demoted or edited (role,
     * e-mail, login, password, names) through the MCP:
     * 1. the connected account itself;
     * 2. the user whose e-mail equals the site's admin_email setting;
     * 3. users listed under "Protected accounts" in Settings > Divi 5 MCP (or added with the divi5_mcp_protected_users filter).
     *
     * @param int[] $listedIds
     */
    public static function protectedReason(int $actorId, int $targetId, string $targetEmail, string $adminEmail, array $listedIds): ?string
    {
        if ($targetId === $actorId) {
            return 'it is the connected account itself (that could lock you out)';
        }
        if ($adminEmail !== '' && strtolower(trim($targetEmail)) === strtolower(trim($adminEmail))) {
            return 'its e-mail address is the site\'s administration e-mail (Settings > General)';
        }
        if (in_array($targetId, array_map('intval', $listedIds), true)) {
            return 'it is listed under "Protected accounts" in Settings > Divi 5 MCP';
        }
        return null;
    }

    /** @param int[] $listedIds */
    public static function notProtected(int $actorId, int $targetId, string $targetEmail, string $adminEmail, array $listedIds, string $action): void
    {
        $reason = self::protectedReason($actorId, $targetId, $targetEmail, $adminEmail, $listedIds);
        if ($reason !== null) {
            throw new ToolException(sprintf(
                'Refused (fixed limit): user %d is a protected account because %s. The MCP cannot %s it (no deleting, demoting, or changing role, e-mail, login, password or names). Change it in wp-admin.',
                $targetId,
                $reason,
                $action
            ));
        }
    }

    /** Super admins (multisite) are never changed through the MCP, and super-admin rights are never granted. */
    public static function notSuperAdmin(bool $superAdmin, string $action): void
    {
        if ($superAdmin) {
            throw new ToolException(sprintf('Refused (fixed limit): this user is a network super admin; the MCP cannot %s them. Super-admin rights are only managed in the network admin.', $action));
        }
    }

    /** Deleting a user who owns content needs reassign_to, which must be another existing user. */
    public static function reassignment(int $targetId, ?int $reassignId, bool $reassignExists, int $ownedItems): void
    {
        if ($reassignId === null) {
            if ($ownedItems > 0) {
                throw new ToolException(sprintf('"reassign_to" is required: this user owns %d item(s) of content. Pass the ID of the user who receives it (content is never deleted with the user here).', $ownedItems));
            }
            return;
        }
        if ($reassignId === $targetId) {
            throw new ToolException('"reassign_to" must be another user than the one being deleted.');
        }
        if (!$reassignExists) {
            throw new ToolException(sprintf('"reassign_to": no user with ID %d.', $reassignId));
        }
    }

    /**
     * Capabilities worth showing the site owner in a preview: granted ones without the legacy level_N entries, sorted.
     *
     * @return string[]
     */
    public static function notableCaps(array $roleCaps, int $max = 20): array
    {
        $out = [];
        foreach ($roleCaps as $cap => $granted) {
            if ($granted && preg_match('/^level_\d+$/', (string) $cap) !== 1) {
                $out[] = (string) $cap;
            }
        }
        sort($out, SORT_STRING);
        // Site-manager capabilities first: they are what the owner must see.
        $manager = array_values(array_filter($out, function ($cap) {
            return in_array($cap, self::MANAGER_CAPS, true) || strpos($cap, 'manage_network') === 0;
        }));
        $out = array_merge($manager, array_values(array_diff($out, $manager)));
        return count($out) > $max ? array_merge(array_slice($out, 0, $max), ['... ' . (count($out) - $max) . ' more']) : $out;
    }

    /** Defence in depth behind the protected accounts: the last administrator is never deleted. */
    public static function userDeletion(int $actorId, int $targetId, bool $targetIsAdmin, int $adminCount): void
    {
        if ($targetId === $actorId) {
            throw new ToolException('Refused (fixed limit): the connected account cannot delete itself through the MCP.');
        }
        if ($targetIsAdmin && $adminCount <= 1) {
            throw new ToolException('Refused (fixed limit): this is the last administrator of the site and cannot be deleted.');
        }
    }

    /** A role change of $targetId to $newRole. */
    public static function roleChange(int $actorId, int $targetId, bool $targetIsAdmin, string $newRole, int $adminCount): void
    {
        if ($targetId === $actorId) {
            throw new ToolException('Refused (fixed limit): the connected account cannot change its own role through the MCP (that could lock you out).');
        }
        if ($targetIsAdmin && $newRole !== self::ADMIN_ROLE && $adminCount <= 1) {
            throw new ToolException('Refused (fixed limit): this is the last administrator of the site and cannot be demoted.');
        }
    }

    /**
     * The role must be one the caller may assign (get_editable_roles), may not grant any capability the caller lacks,
     * and may not hold network capabilities. A privileged role (privilegedRole()) passes here; its preview warns
     * in capitals.
     *
     * @param string[] $editableRoles role names the caller may assign
     * @param array<string, bool> $roleCaps capabilities of the role
     * @param array<string, bool> $actorCaps all capabilities of the caller
     */
    public static function assignableRole(string $role, array $editableRoles, array $roleCaps, array $actorCaps): void
    {
        if (!in_array($role, $editableRoles, true)) {
            throw new ToolException(sprintf('Role "%s" is unknown or not assignable by you. Assignable roles: %s.', $role, implode(', ', $editableRoles)));
        }
        $network = self::networkCapability($roleCaps);
        if ($network !== null) {
            throw new ToolException(sprintf(
                'Refused (fixed limit): role "%s" has the network capability "%s". Network roles and super-admin rights are never given through the MCP.',
                $role,
                $network
            ));
        }
        $missing = [];
        foreach ($roleCaps as $cap => $granted) {
            if ($granted && empty($actorCaps[$cap])) {
                $missing[] = (string) $cap;
            }
        }
        if ($missing !== []) {
            throw new ToolException(sprintf(
                'Refused (fixed limit): role "%s" has capabilities you do not have (%s%s); a user cannot be given more rights than the connected account.',
                $role,
                implode(', ', array_slice($missing, 0, 5)),
                count($missing) > 5 ? ', ...' : ''
            ));
        }
    }

    /**
     * A user with capabilities the caller lacks may not be deleted or have their role changed by that caller.
     *
     * @param array<string, bool> $targetCaps
     * @param array<string, bool> $actorCaps
     */
    public static function targetWithinActor(array $targetCaps, array $actorCaps, string $action): void
    {
        foreach ($targetCaps as $cap => $granted) {
            if ($granted && empty($actorCaps[$cap])) {
                throw new ToolException(sprintf('Refused (fixed limit): this user has capabilities you do not have ("%s"), so you cannot %s them.', (string) $cap, $action));
            }
        }
    }

    /**
     * @param array<string, string> $protected plugin file => why it is protected
     */
    public static function pluginChange(string $pluginFile, string $action, array $protected): void
    {
        if (isset($protected[$pluginFile])) {
            throw new ToolException(sprintf('Refused (fixed limit): %s cannot be %s through the MCP.', $protected[$pluginFile], $action));
        }
    }

    /** Option names that are never read or written (passwords, keys, salts, tokens). */
    public static function isSecretName(string $name): bool
    {
        return preg_match('/pass|secret|key|salt|token|auth|nonce|session|credential/i', $name) === 1;
    }
}
