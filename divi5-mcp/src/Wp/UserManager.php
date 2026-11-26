<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Admin\FixedLimits;
use Divi5Mcp\Admin\PasswordRules;
use Divi5Mcp\Admin\Previews;
use Divi5Mcp\Mcp\ToolException;

/**
 * User administration through WordPress APIs, behind the fixed limits. Passwords are never read or shown; they are set
 * only by set_user_password or create_user on the user's explicit request (a generated one is returned once).
 * Sensitive changes are e-mailed to the site's administration address (Notifier).
 */
final class UserManager
{
    const UPDATE_FIELDS = ['user_id', 'role', 'display_name', 'first_name', 'last_name'];

    private static function loadAdminIncludes(): void
    {
        if (!function_exists('get_editable_roles') || !function_exists('wp_delete_user')) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
        }
    }

    private static function actor(): \WP_User
    {
        return wp_get_current_user();
    }

    /** Granted capabilities without the role-name entries WordPress mixes into allcaps. */
    private static function caps(\WP_User $user): array
    {
        $roles = function_exists('wp_roles') ? array_keys((array) wp_roles()->roles) : [];
        return array_diff_key(array_filter((array) $user->allcaps), array_flip($roles));
    }

    private static function isAdmin(\WP_User $user): bool
    {
        return in_array(FixedLimits::ADMIN_ROLE, (array) $user->roles, true);
    }

    private static function adminCount(): int
    {
        return count(get_users(['role' => FixedLimits::ADMIN_ROLE, 'fields' => 'ID', 'number' => 2]));
    }

    /** Option with the user IDs chosen under "Protected accounts" (written only by the wp-admin settings screen). */
    const PROTECTED_OPTION = 'divi5_mcp_protected_users';

    /** @return int[] user IDs listed in the setting plus the divi5_mcp_protected_users filter */
    public static function listedProtectedIds(): array
    {
        $ids = (array) get_option(self::PROTECTED_OPTION, []);
        try {
            $ids = (array) apply_filters('divi5_mcp_protected_users', $ids);
        } catch (\Throwable $e) {
            // keep the stored list
        }
        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    private static function adminEmail(): string
    {
        return (string) get_option('admin_email', '');
    }

    public static function isProtected(\WP_User $user): bool
    {
        return FixedLimits::protectedReason((int) get_current_user_id(), (int) $user->ID, (string) $user->user_email, self::adminEmail(), self::listedProtectedIds()) !== null;
    }

    private static function refuseProtected(\WP_User $user, string $action): void
    {
        FixedLimits::notProtected((int) self::actor()->ID, (int) $user->ID, (string) $user->user_email, self::adminEmail(), self::listedProtectedIds(), $action);
        FixedLimits::notSuperAdmin(is_multisite() && is_super_admin((int) $user->ID), $action);
    }

    /**
     * Protected accounts by ID and login (no e-mail), for site_info.
     *
     * @return array<int, array{id: int, login: string}>
     */
    public static function protectedList(): array
    {
        $ids = self::listedProtectedIds();
        $ids[] = (int) get_current_user_id();
        $byEmail = get_user_by('email', self::adminEmail());
        if ($byEmail instanceof \WP_User) {
            $ids[] = (int) $byEmail->ID;
        }
        $out = [];
        foreach (array_unique($ids) as $id) {
            $user = $id > 0 ? get_userdata($id) : false;
            if ($user instanceof \WP_User) {
                $out[] = ['id' => (int) $user->ID, 'login' => (string) $user->user_login];
            }
        }
        return $out;
    }

    private static function user($id, string $field = 'user_id'): \WP_User
    {
        if (!is_int($id) || $id <= 0) {
            throw new ToolException(sprintf('"%s" must be a user ID (list_users shows them).', $field));
        }
        $user = get_userdata($id);
        if (!$user instanceof \WP_User) {
            throw new ToolException(sprintf('No user with ID %d (%s).', $id, $field));
        }
        return $user;
    }

    /** @param mixed $value */
    private static function text(array $args, string $key, int $max): ?string
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            return null;
        }
        if (!is_string($args[$key])) {
            throw new ToolException(sprintf('"%s" must be text.', $key));
        }
        $clean = sanitize_text_field($args[$key]);
        if (strlen($clean) > $max) {
            throw new ToolException(sprintf('"%s" is too long (max %d characters).', $key, $max));
        }
        return $clean;
    }

    /** Refuses a role the caller may not give; returns true when the role can manage the site (privileged). */
    private static function checkRole(string $role): bool
    {
        self::loadAdminIncludes();
        $roleObject = get_role($role);
        $caps = $roleObject ? (array) $roleObject->capabilities : [];
        FixedLimits::assignableRole($role, array_keys((array) get_editable_roles()), $caps, (array) self::actor()->allcaps);
        return FixedLimits::privilegedRole($caps);
    }

    public static function listUsers(array $args): array
    {
        $perPage = isset($args['per_page']) ? (int) $args['per_page'] : 50;
        if ($perPage < 1 || $perPage > 100) {
            throw new ToolException('"per_page" must be between 1 and 100.');
        }
        $page = isset($args['page']) ? max(1, (int) $args['page']) : 1;
        $query = ['number' => $perPage, 'paged' => $page, 'orderby' => 'ID', 'order' => 'ASC', 'count_total' => true];
        if (isset($args['role']) && is_string($args['role']) && $args['role'] !== '') {
            $query['role'] = $args['role'];
        }
        if (isset($args['search']) && is_string($args['search']) && $args['search'] !== '') {
            $query['search'] = '*' . sanitize_text_field($args['search']) . '*';
            $query['search_columns'] = !empty($args['include_email']) && current_user_can('edit_users') ? ['user_login', 'display_name', 'user_email'] : ['user_login', 'display_name'];
        }
        $result = new \WP_User_Query($query);
        $wantEmail = !empty($args['include_email']);
        if ($wantEmail && !current_user_can('edit_users')) {
            throw new ToolException('"include_email" needs the edit_users capability.');
        }
        $withEmail = $wantEmail;
        $users = [];
        foreach ((array) $result->get_results() as $user) {
            if (!$user instanceof \WP_User) {
                continue;
            }
            $row = [
                'id' => (int) $user->ID,
                'login' => (string) $user->user_login,
                'display_name' => (string) $user->display_name,
                'roles' => array_values((array) $user->roles),
                'registered' => (string) $user->user_registered,
                'protected' => self::isProtected($user),
            ];
            if ($withEmail) {
                $row['email'] = (string) $user->user_email;
            }
            $users[] = $row;
        }
        return [
            'total' => (int) $result->get_total(),
            'page' => $page,
            'per_page' => $perPage,
            'users' => $users,
            'emails_shown' => $withEmail,
        ];
    }

    /** @return array{login: string, email: string, role: string, display_name: string, notify: bool, privileged: bool, notify_forced: bool, password: ?string, generate: bool} */
    public static function planCreate(array $args): array
    {
        foreach (['user_pass', 'pass'] as $key) {
            if (array_key_exists($key, $args)) {
                throw new ToolException('Use "password" (given by the user in the chat) or "generate_password": true; by default the user sets their own password through WordPress\'s e-mail link.');
            }
        }
        $login = isset($args['login']) && is_string($args['login']) ? $args['login'] : '';
        if ($login === '' || sanitize_user($login, true) !== $login || strlen($login) > 60) {
            throw new ToolException('"login" must be a user name of up to 60 characters using letters, digits, spaces and _ . - @ only.');
        }
        if (username_exists($login)) {
            throw new ToolException(sprintf('The user name "%s" is already taken.', $login));
        }
        $email = isset($args['email']) && is_string($args['email']) ? trim($args['email']) : '';
        if (!is_email($email)) {
            throw new ToolException('"email" must be a valid e-mail address.');
        }
        if (email_exists($email)) {
            throw new ToolException('That e-mail address already belongs to another user.');
        }
        $role = isset($args['role']) && is_string($args['role']) ? $args['role'] : '';
        $privileged = self::checkRole($role);
        $display = self::text($args, 'display_name', 250);
        $requested = $args['send_notification'] ?? false;
        if (!is_bool($requested)) {
            throw new ToolException('"send_notification" must be true or false.');
        }
        list($password, $generate) = self::passwordChoice($args, 'generate_password', $login, $email, false);
        $notify = FixedLimits::forcedNotification($privileged && $password === null && !$generate, $requested);
        return [
            'password' => $password,
            'generate' => $generate,
            'login' => $login,
            'email' => $email,
            'role' => $role,
            'display_name' => (string) $display,
            'notify' => $notify,
            'privileged' => $privileged,
            'notify_forced' => $notify && !$requested,
        ];
    }

    public static function previewCreate(array $args): array
    {
        $plan = self::planCreate($args);
        $preview = Previews::userCreate($plan['login'], $plan['email'], $plan['role'], $plan['display_name'], $plan['notify'], self::roleCaps($plan['role']), $plan['privileged']);
        if ($plan['password'] !== null) {
            $preview['details']['password'] = 'Set to the password the user gave ' . PasswordRules::masked() . '.';
        } elseif ($plan['generate']) {
            $preview['details']['password'] = 'Generated by the server and shown ONCE in the result of the confirmed call.';
        }
        return $preview;
    }

    public static function create(array $args): array
    {
        $plan = self::planCreate($args);
        $data = [
            'user_login' => $plan['login'],
            'user_email' => $plan['email'],
            'role' => $plan['role'],
            'user_pass' => $plan['password'] !== null ? $plan['password'] : wp_generate_password(24, true, true),
        ];
        $shown = $plan['generate'] ? (string) $data['user_pass'] : null;
        if ($plan['display_name'] !== '') {
            $data['display_name'] = $plan['display_name'];
        }
        $id = wp_insert_user(wp_slash($data));
        if (is_wp_error($id)) {
            throw new ToolException('WordPress refused to create the user: ' . $id->get_error_message());
        }
        $sent = false;
        if ($plan['notify']) {
            try {
                wp_new_user_notification((int) $id, null, 'user');
                $sent = true;
            } catch (\Throwable $e) {
                $sent = false;
            }
        }
        $out = [
            'user_id' => (int) $id,
            'login' => $plan['login'],
            'role' => $plan['role'],
            'password' => $shown !== null ? $shown : ($plan['password'] !== null ? 'set to the password the user gave (not shown)' : 'not shown: WordPress generated one that nobody knows'),
            'next_step' => $sent
                ? 'WordPress sent the user its e-mail with a link to set a password.'
                : ($plan['password'] !== null || $plan['generate'] ? 'The user can log in with the password.' : 'No e-mail was sent. An administrator must send a password reset link (Users > All Users > Send password reset) before the user can log in.'),
        ];
        if ($shown !== null) {
            $out['password_note'] = 'Show it to the user once; it is not stored anywhere readable and not logged.';
        }
        $out['notified'] = in_array(FixedLimits::ADMIN_ROLE, [$plan['role']], true) ? Notifier::admin('administrator created', $plan['login']) : false;
        if ($plan['privileged']) {
            $out['privileged'] = true;
            if ($plan['password'] === null && !$plan['generate']) {
                $out['notification'] = 'A role that can manage the site without a given password always gets WordPress\'s set-password e-mail: it was '
                    . ($sent ? 'sent' : 'attempted but failed') . ($plan['notify_forced'] ? ' (send_notification is always true for such a role)' : '') . '.';
            }
        }
        return $out;
    }

    /** @return array{user: \WP_User, data: array, changes: array} */
    public static function planUpdate(array $args): array
    {
        foreach (array_keys($args) as $key) {
            if (!in_array($key, self::UPDATE_FIELDS, true)) {
                throw new ToolException(sprintf(
                    'Field "%s" cannot be changed through the MCP (e-mail addresses and passwords are never changed here). Allowed: role, display_name, first_name, last_name.',
                    (string) $key
                ));
            }
        }
        $user = self::user($args['user_id'] ?? null);
        if (!current_user_can('edit_user', $user->ID)) {
            throw new ToolException(sprintf('You may not edit user %d.', $user->ID));
        }
        $actor = self::actor();
        self::refuseProtected($user, 'edit');
        $data = ['ID' => (int) $user->ID];
        $changes = [];
        $privileged = false;
        $demotesAdmin = false;
        foreach (['display_name' => 250, 'first_name' => 100, 'last_name' => 100] as $field => $max) {
            $value = self::text($args, $field, $max);
            if ($value !== null && $value !== (string) $user->{$field}) {
                $data[$field] = $value;
                $changes[$field] = ['old' => (string) $user->{$field}, 'new' => $value];
            }
        }
        if (isset($args['role'])) {
            $role = is_string($args['role']) ? $args['role'] : '';
            $current = array_values((array) $user->roles);
            if ($current !== [$role]) {
                if (!current_user_can('promote_user', $user->ID)) {
                    throw new ToolException('Changing roles needs the promote_users capability.');
                }
                FixedLimits::roleChange((int) $actor->ID, (int) $user->ID, self::isAdmin($user), $role, self::adminCount());
                $privileged = self::checkRole($role);
                $demotesAdmin = self::isAdmin($user) && $role !== FixedLimits::ADMIN_ROLE;
                FixedLimits::targetWithinActor(self::caps($user), self::caps($actor), 'change the role of');
                $data['role'] = $role;
                $changes['role'] = ['old' => implode(', ', $current), 'new' => $role];
            }
        }
        if ($changes === []) {
            throw new ToolException('Nothing to change: pass role, display_name, first_name or last_name with a new value.');
        }
        return ['user' => $user, 'data' => $data, 'changes' => $changes, 'privileged' => $privileged, 'demotes_admin' => $demotesAdmin];
    }

    public static function previewUpdate(array $args): array
    {
        $plan = self::planUpdate($args);
        $caps = isset($plan['changes']['role']) ? self::roleCaps((string) $plan['changes']['role']['new']) : [];
        return Previews::userUpdate((int) $plan['user']->ID, (string) $plan['user']->user_login, $plan['changes'], $caps, $plan['privileged'], $plan['demotes_admin']);
    }

    /** @return string[] */
    private static function roleCaps(string $role): array
    {
        $object = get_role($role);
        return FixedLimits::notableCaps($object ? (array) $object->capabilities : []);
    }

    public static function update(array $args): array
    {
        $plan = self::planUpdate($args);
        $result = wp_update_user(wp_slash($plan['data']));
        if (is_wp_error($result)) {
            throw new ToolException('WordPress refused the update: ' . $result->get_error_message());
        }
        $fresh = get_userdata((int) $plan['user']->ID);
        return [
            'user_id' => (int) $plan['user']->ID,
            'changed' => $plan['changes'],
            'roles' => $fresh ? array_values((array) $fresh->roles) : [],
            'display_name' => $fresh ? (string) $fresh->display_name : '',
            'notified' => isset($plan['changes']['role']) && ($plan['demotes_admin'] || $plan['changes']['role']['new'] === FixedLimits::ADMIN_ROLE)
                ? Notifier::admin($plan['demotes_admin'] ? 'demoted from administrator to ' . $plan['changes']['role']['new'] : 'promoted to administrator', (string) $plan['user']->user_login)
                : false,
        ];
    }

    /** @return array{user: \WP_User, reassign: ?\WP_User, content: array<string, int>} */
    public static function planDelete(array $args): array
    {
        if (is_multisite()) {
            throw new ToolException('Deleting users is not offered on multisite networks.');
        }
        $user = self::user($args['user_id'] ?? null);
        if (!current_user_can('delete_user', $user->ID)) {
            throw new ToolException(sprintf('You may not delete user %d.', $user->ID));
        }
        $actor = self::actor();
        self::refuseProtected($user, 'delete');
        FixedLimits::userDeletion((int) $actor->ID, (int) $user->ID, self::isAdmin($user), self::adminCount());
        FixedLimits::targetWithinActor(self::caps($user), self::caps($actor), 'delete');
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_type, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_author = %d AND post_type NOT IN ('revision') GROUP BY post_type ORDER BY post_type",
            (int) $user->ID
        ), ARRAY_A);
        $content = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $content[(string) $row['post_type']] = (int) $row['n'];
        }
        $reassignId = array_key_exists('reassign_to', $args) && $args['reassign_to'] !== null ? $args['reassign_to'] : null;
        if ($reassignId !== null && !is_int($reassignId)) {
            throw new ToolException('"reassign_to" must be a user ID (list_users shows them).');
        }
        $reassign = $reassignId !== null && $reassignId > 0 ? get_userdata($reassignId) : false;
        FixedLimits::reassignment((int) $user->ID, $reassignId, $reassign instanceof \WP_User, array_sum($content));
        return ['user' => $user, 'reassign' => $reassign instanceof \WP_User ? $reassign : null, 'content' => $content];
    }

    public static function previewDelete(array $args): array
    {
        $plan = self::planDelete($args);
        return Previews::userDelete(
            (int) $plan['user']->ID,
            (string) $plan['user']->user_login,
            array_values((array) $plan['user']->roles),
            $plan['reassign'] ? (int) $plan['reassign']->ID : 0,
            $plan['reassign'] ? (string) $plan['reassign']->user_login : '',
            $plan['content'],
            self::isAdmin($plan['user'])
        );
    }

    public static function delete(array $args): array
    {
        $plan = self::planDelete($args);
        self::loadAdminIncludes();
        $ok = $plan['reassign'] ? wp_delete_user((int) $plan['user']->ID, (int) $plan['reassign']->ID) : wp_delete_user((int) $plan['user']->ID);
        if (!$ok) {
            throw new ToolException('WordPress could not delete the user.');
        }
        return [
            'deleted_user_id' => (int) $plan['user']->ID,
            'login' => (string) $plan['user']->user_login,
            'reassigned_to' => $plan['reassign'] ? (int) $plan['reassign']->ID : null,
            'content_reassigned' => $plan['content'] === [] ? new \stdClass() : $plan['content'],
            'notified' => Notifier::admin('user deleted' . (self::isAdmin($plan['user']) ? ' (an administrator)' : ''), (string) $plan['user']->user_login),
        ];
    }

    /**
     * "password" (given by the user) or a generate flag, never both. Returns [password|null, generate].
     *
     * @return array{0: ?string, 1: bool}
     */
    private static function passwordChoice(array $args, string $generateKey, string $login, string $email, bool $required): array
    {
        $generate = $args[$generateKey] ?? false;
        if (!is_bool($generate)) {
            throw new ToolException(sprintf('"%s" must be true or false.', $generateKey));
        }
        $given = array_key_exists('password', $args) && $args['password'] !== null;
        if ($given && $generate) {
            throw new ToolException(sprintf('Pass either "password" or "%s": true, not both.', $generateKey));
        }
        if (!$given && !$generate) {
            if ($required) {
                throw new ToolException(sprintf('Pass "password" (as the user gave it in the chat) or "%s": true.', $generateKey));
            }
            return [null, false];
        }
        return [$given ? PasswordRules::check($args['password'], $login, $email) : null, $generate];
    }

    /** @return array{user: \WP_User, password: ?string, generate: bool, revoke: bool} */
    public static function planPassword(array $args): array
    {
        foreach (array_keys($args) as $key) {
            if (!in_array($key, ['user_id', 'password', 'generate', 'revoke_application_passwords'], true)) {
                throw new ToolException(sprintf('Unknown argument "%s". Allowed: user_id, password, generate, revoke_application_passwords.', (string) $key));
            }
        }
        $user = self::user($args['user_id'] ?? null);
        if (!current_user_can('edit_user', $user->ID)) {
            throw new ToolException(sprintf('You may not edit user %d.', $user->ID));
        }
        self::refuseProtected($user, 'set the password of');
        FixedLimits::targetWithinActor(self::caps($user), self::caps(self::actor()), 'set the password of');
        $revoke = $args['revoke_application_passwords'] ?? false;
        if (!is_bool($revoke)) {
            throw new ToolException('"revoke_application_passwords" must be true or false.');
        }
        list($password, $generate) = self::passwordChoice($args, 'generate', (string) $user->user_login, (string) $user->user_email, true);
        return ['user' => $user, 'password' => $password, 'generate' => $generate, 'revoke' => $revoke];
    }

    public static function previewPassword(array $args): array
    {
        $plan = self::planPassword($args);
        $user = $plan['user'];
        return [
            'summary' => sprintf(
                '%sSet a new password for user %d "%s" (%s): %s. All their logins (sessions) end%s.',
                self::isAdmin($user) ? 'THIS CHANGES THE PASSWORD OF AN ADMINISTRATOR. ' : '',
                (int) $user->ID,
                (string) $user->user_login,
                implode(', ', (array) $user->roles),
                $plan['generate'] ? 'generated by the server and shown once in the result' : 'the password the user gave ' . PasswordRules::masked(),
                $plan['revoke'] ? ' and their application passwords are revoked' : ''
            ),
            'password' => $plan['generate'] ? 'generated on confirmation' : PasswordRules::masked(),
            'undo' => 'The old password cannot be restored (WordPress stores only a hash).',
        ];
    }

    public static function setPassword(array $args): array
    {
        $plan = self::planPassword($args);
        $id = (int) $plan['user']->ID;
        $password = $plan['generate'] ? wp_generate_password(24, true) : (string) $plan['password'];
        wp_set_password($password, $id);
        try {
            \WP_Session_Tokens::get_instance($id)->destroy_all();
        } catch (\Throwable $e) {
            // wp_set_password already invalidates the auth cookies through the new hash
        }
        $revoked = 0;
        if ($plan['revoke'] && class_exists('WP_Application_Passwords')) {
            $count = count((array) \WP_Application_Passwords::get_user_application_passwords($id));
            $result = \WP_Application_Passwords::delete_all_application_passwords($id);
            $revoked = is_wp_error($result) ? 0 : $count;
        }
        $out = [
            'user_id' => $id,
            'login' => (string) $plan['user']->user_login,
            'sessions_ended' => true,
            'application_passwords_revoked' => $revoked,
            'notified' => Notifier::admin('password changed', (string) $plan['user']->user_login),
            'user_notified' => Notifier::passwordChanged($plan['user']),
        ];
        if ($plan['generate']) {
            $out['password'] = $password;
            $out['password_note'] = 'Show it to the user once; it is not stored anywhere readable and not logged.';
        } else {
            $out['password'] = 'set to the password the user gave (not shown)';
        }
        return $out;
    }
}