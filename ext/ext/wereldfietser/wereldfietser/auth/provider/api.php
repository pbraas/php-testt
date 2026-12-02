<?php
namespace wereldfietser\wereldfietser\auth\provider;

use phpbb\auth\provider\provider_interface;
use phpbb\db\driver\driver_interface;
use phpbb\config\config;
use phpbb\language\language;
use phpbb\user;

class api implements provider_interface
{
    /** @var driver_interface */
    private $db;

    /** @var user */
    private $user;

    /** @var config */
    private $config;

    /** @var language */
    private $language;

    /** @var string */
    private $phpbb_root_path;

    /** @var string */
    private $php_ext;

    /** @var \phpbb\auth\provider\db */
    private $db_provider;

    // TODO: Make these configurable via ACP
    private $api_url = 'https://wereldfietser.genkgo.app/_/integration/api/v1/login';
    private $api_token = '51234349-96d2-11f0-a78c-0242fa146f00';
    private $organization_entry_url = 'https://wereldfietser.genkgo.app/_/integration/api/v1/organization/entry/%d';

    public function __construct(driver_interface $db, user $user, config $config, language $language, $phpbb_root_path, $php_ext, \phpbb\auth\provider\db $db_provider)
    {
        $this->db = $db;
        $this->user = $user;
        $this->config = $config;
        $this->language = $language;
        $this->phpbb_root_path = $phpbb_root_path;
        $this->php_ext = $php_ext;
        $this->db_provider = $db_provider;
    }

    public function init()
    {
        if (!function_exists('curl_init')) {
            $this->language->add_lang('common', 'wereldfietser/wereldfietser');
            return 'PHP_CURL_NOT_INSTALLED';
        }

        return false;
    }

    public function login($username, $password)
    {
        if (filter_var($username, FILTER_VALIDATE_EMAIL)) {
            $this->language->add_lang('common', 'wereldfietser/wereldfietser');
            return [
                'status'    => LOGIN_ERROR_USERNAME,
                'error_msg' => 'LOGIN_ERROR_EMAIL_NOT_ALLOWED',
                'user_row'  => ['user_id' => ANONYMOUS],
            ];
        }

        if (!$username || !$password) {
            return [
                'status'    => LOGIN_ERROR_USERNAME,
                'error_msg' => 'NO_USERNAME_OR_PASSWORD',
                'user_row'  => ['user_id' => ANONYMOUS],
            ];
        }

        $payload = json_encode(['uid' => $username, 'password' => $password]);
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->api_url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Api-Token: ' . $this->api_token,
        ]);

        $response = curl_exec($ch);

        if ($response === false) {
            curl_close($ch);
            return $this->db_provider->login($username, $password);
        }

        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $should_remove_wereldfietser_group_on_local_login = $this->api_indicates_revoked_membership($http_code, $response);
        // If API explicitly reports revoked active-membership, deprovision immediately.
        if ($should_remove_wereldfietser_group_on_local_login) {
            $local_user_id = $this->find_local_user_id_by_username($username);
            if ($local_user_id > ANONYMOUS) {
                $this->remove_wereldfietser_group_membership((int) $local_user_id);
            }
        }


        if ($http_code === 200) {
            $api_response = json_decode($response, true);

            if (!empty($api_response['resource']['success']) && !empty($api_response['resource']['user']['uid']) && !empty($api_response['resource']['user']['id'])) {
                $api_user = $api_response['resource']['user'];
                $wereldfietser_uid = $api_user['uid'];
                $local_user_id = $this->find_local_user_id_by_username($wereldfietser_uid);

                $is_active_member = $this->api_user_is_active_member($api_response);
                $organization_entry = $this->fetch_organization_entry((int) $api_user['id']);
                if (is_array($organization_entry)) {
                    $is_active_member = $this->is_active_member_folder($organization_entry);
                }

                if (!$is_active_member) {
                    if ($local_user_id > ANONYMOUS) {
                        $this->remove_wereldfietser_group_membership($local_user_id);
                    }

                    return $this->login_with_local_fallback($username, $password, true);
                }

                $wereldfietser_id = $api_user['id'];

                // Check if a phpBB user with this username already exists
                // We select * because we might need the full row for a successful login
                $sql = 'SELECT * FROM ' . USERS_TABLE . " WHERE username_clean = '" . $this->db->sql_escape(utf8_clean_string($wereldfietser_uid)) . "'";
                $result = $this->db->sql_query($sql);
                $user_row = $this->db->sql_fetchrow($result);
                $this->db->sql_freeresult($result);

                if ($user_row) {
                    $user_id = $user_row['user_id'];

                    // Check if the account is already linked correctly
                    $sql = 'SELECT pf_wereldfietser_id FROM ' . PROFILE_FIELDS_DATA_TABLE . ' WHERE user_id = ' . (int) $user_id;
                    $result = $this->db->sql_query($sql);
                    $pf_row = $this->db->sql_fetchrow($result);
                    $this->db->sql_freeresult($result);

                    $stored_wereldfietser_id = ($pf_row && !empty($pf_row['pf_wereldfietser_id'])) ? $pf_row['pf_wereldfietser_id'] : null;

                    if ($stored_wereldfietser_id == $wereldfietser_id) {
                        $this->ensure_wereldfietser_group_membership((int) $user_id);

                        // SUCCESS: User is already linked. Log them in directly.
                        return [
                            'status'    => LOGIN_SUCCESS,
                            'error_msg' => false,
                            'user_row'  => $user_row,
                        ];
                    }

                    // User exists but is NOT linked (or linked to wrong ID). Trigger linking flow.
                    return [
                        'status'    => LOGIN_ERROR_EXTERNAL_AUTH,
                        'error_msg' => 'LOGIN_ERROR_EXTERNAL_AUTH',
                        'user_row'  => ['user_id' => ANONYMOUS],
                        'custom_data' => [
                            'action' => 'WERELDFIETSER_LINK_ACCOUNT',
                            'wereldfietser_id' => (int) $wereldfietser_id,
                            'user_id' => (int) $user_id,
                        ],
                    ];
                } else {
                    // No phpBB user with this username exists. Create a new one.
                    if (!function_exists('user_add')) {
                        include($this->phpbb_root_path . 'includes/functions_user.' . $this->php_ext);
                    }

                    $sql = 'SELECT group_id FROM ' . GROUPS_TABLE . " WHERE group_name = '" . $this->db->sql_escape('REGISTERED') . "' AND group_type = " . GROUP_SPECIAL;
                    $result = $this->db->sql_query($sql);
                    $group = $this->db->sql_fetchrow($result);
                    $this->db->sql_freeresult($result);

                    if (!$group) {
                        return [
                            'status'    => LOGIN_ERROR_EXTERNAL_AUTH,
                            'error_msg' => 'REGISTERED_GROUP_NOT_FOUND',
                            'user_row'  => ['user_id' => ANONYMOUS],
                        ];
                    }

                    $user_email = $this->resolve_user_email($api_user, $organization_entry, $wereldfietser_uid);

                    $user_row_new = [
                        'username'      => $wereldfietser_uid,
                        'user_password' => phpbb_hash(gen_rand_string(32)),
                        'user_email'    => $user_email,
                        'group_id'      => (int) $group['group_id'],
                        'user_type'     => USER_NORMAL,
                        'user_lang'     => $this->config['default_lang'],
                        'user_timezone' => $this->config['board_timezone'],
                    ];

                    // Pass custom profile field data directly to user_add
                    $cp_data = ['pf_wereldfietser_id' => $wereldfietser_id];

                    $user_id = user_add($user_row_new, $cp_data);

                    if (is_string($user_id)) {
                        return [
                            'status'    => LOGIN_ERROR_EXTERNAL_AUTH,
                            'error_msg' => $user_id,
                            'user_row'  => ['user_id' => ANONYMOUS],
                        ];
                    }

                    $this->ensure_wereldfietser_group_membership((int) $user_id);

                    return [
                        'status'    => LOGIN_SUCCESS,
                        'error_msg' => false,
                        'user_row'  => array_merge($user_row_new, ['user_id' => $user_id]),
                    ];
                }
            }
        }

        return $this->login_with_local_fallback(
            $username,
            $password,
            $should_remove_wereldfietser_group_on_local_login
        );
    }

    /**
     * Fallback to local phpBB login and optionally remove Wereldfietser group membership.
     */
    private function login_with_local_fallback($username, $password, $remove_wereldfietser_group)
    {
        $result = $this->db_provider->login($username, $password);
        if ((int) $result['status'] === LOGIN_SUCCESS && !empty($result['user_row']['user_id'])) {
            $user_id = (int) $result['user_row']['user_id'];

            // If user logged in locally while still linked, deprovision forum-group access.
        if ((int) $result['status'] === LOGIN_SUCCESS && !empty($result['user_row']['user_id'])) {
            $user_id = (int) $result['user_row']['user_id'];

            // If user logged in locally while still linked, deprovision forum-group access.
            if ($remove_wereldfietser_group || $this->user_has_wereldfietser_link($user_id)) {
                $this->remove_wereldfietser_group_membership($user_id);
            }
        }
        }

        return $result;
    }

    /**
     * Detect whether API response indicates a revoked "active member" state.
     */
    private function api_indicates_revoked_membership($http_code, $response_body)
    {
        if ((int) $http_code === 403) {
            return true;
        }

        if (!is_string($response_body) || $response_body === '') {
            return false;
        }

        $needles = [
            'actieve leden',
            'active members',
            'not an active member',
            'not a member',
            'geen actief lid',
            'niet actief lid',
        ];

        foreach ($needles as $needle) {
            if (stripos($response_body, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Find local phpBB user id by username.
     */
    private function find_local_user_id_by_username($username)
    {
        $sql = 'SELECT user_id
            FROM ' . USERS_TABLE . "
            WHERE username_clean = '" . $this->db->sql_escape(utf8_clean_string($username)) . "'";
        $result = $this->db->sql_query_limit($sql, 1);
        $row = $this->db->sql_fetchrow($result);
        $this->db->sql_freeresult($result);

        return $row ? (int) $row['user_id'] : 0;
    }

    /**
     * Check whether the user still has a Wereldfietser profile link.
     */
    private function user_has_wereldfietser_link($user_id)
    {
        if ((int) $user_id <= ANONYMOUS) {
            return false;
        }

        $sql = 'SELECT pf_wereldfietser_id
            FROM ' . PROFILE_FIELDS_DATA_TABLE . '
            WHERE user_id = ' . (int) $user_id;
        $result = $this->db->sql_query_limit($sql, 1);
        $row = $this->db->sql_fetchrow($result);
        $this->db->sql_freeresult($result);

        return $row && !empty($row['pf_wereldfietser_id']);
    }

    /**
     * Enforce that successful API login also represents active-member status.
     * If no membership field is present, keep backwards-compatible behavior.
     */
    private function api_user_is_active_member(array $api_response)
    {
        $resource = (isset($api_response['resource']) && is_array($api_response['resource'])) ? $api_response['resource'] : [];
        $api_user = (isset($resource['user']) && is_array($resource['user'])) ? $resource['user'] : [];

        $boolean_keys = ['is_active_member', 'active_member', 'is_active', 'member_active'];
        foreach ($boolean_keys as $key) {
            if (array_key_exists($key, $api_user)) {
                return (bool) $api_user[$key];
            }
            if (array_key_exists($key, $resource)) {
                return (bool) $resource[$key];
            }
        }

        $type_values = [];
        if (array_key_exists('type', $api_user)) {
            $this->collect_scalar_strings($api_user['type'], $type_values);
        }
        if (array_key_exists('type', $resource)) {
            $this->collect_scalar_strings($resource['type'], $type_values);
        }

        foreach ($type_values as $type_value) {
            if (!is_string($type_value) || $type_value === '') {
                continue;
            }

            if (preg_match('/\b(non[-_\s]?member|inactive|guest|not[-_\s]?member)\b/i', $type_value)) {
                return false;
            }

            if (preg_match('/\b(association\s*member|active\s*member|actieve?\s*leden?|actieve?\s*lid)\b/i', $type_value)) {
                return true;
            }
        }

        $membership_keys = ['group', 'groups', 'role', 'roles', 'membership', 'memberships'];
        $membership_values = [];
        $membership_data_present = false;
        foreach ($membership_keys as $key) {
            if (array_key_exists($key, $api_user)) {
                $membership_data_present = true;
                $this->collect_scalar_strings($api_user[$key], $membership_values);
            }
            if (array_key_exists($key, $resource)) {
                $membership_data_present = true;
                $this->collect_scalar_strings($resource[$key], $membership_values);
            }
        }

        if ($membership_data_present && empty($membership_values)) {
            return false;
        }

        if (!$membership_data_present) {
            return true;
        }

        $active_needles = [
            'actieve leden',
            'active members',
            'actief lid',
            'active member',
        ];

        foreach ($membership_values as $value) {
            foreach ($active_needles as $needle) {
                if (stripos($value, $needle) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Fetch organization entry details for a user.
     */
    private function fetch_organization_entry($entry_id)
    {
        if ((int) $entry_id <= 0) {
            return null;
        }

        $url = sprintf($this->organization_entry_url, (int) $entry_id);
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Accept: application/json',
            'X-Api-Token: ' . $this->api_token,
        ]);

        $response = curl_exec($ch);
        if ($response === false) {
            curl_close($ch);
            return null;
        }

        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ((int) $http_code !== 200) {
            return null;
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded) || !isset($decoded['resource']) || !is_array($decoded['resource'])) {
            return null;
        }

        return $decoded['resource'];
    }

    /**
     * Active membership is determined by parentFolderName.
     */
    private function is_active_member_folder(array $organization_entry)
    {
        if (!isset($organization_entry['parentFolderName']) || !is_string($organization_entry['parentFolderName'])) {
            return false;
        }

        return strcasecmp(trim($organization_entry['parentFolderName']), 'Actieve leden') === 0;
    }

    /**
     * Resolve the email address for a newly created phpBB account.
     */
    private function resolve_user_email(array $api_user, $organization_entry, $wereldfietser_uid)
    {
        if (!empty($api_user['email']) && is_string($api_user['email'])) {
            return $api_user['email'];
        }

        if (is_array($organization_entry)
            && isset($organization_entry['profile'])
            && is_array($organization_entry['profile'])
            && !empty($organization_entry['profile']['mail'])
            && is_string($organization_entry['profile']['mail'])) {
            return $organization_entry['profile']['mail'];
        }

        return $wereldfietser_uid . '@users.noreply.' . $this->config['server_name'];
    }

    /**
     * Collect all scalar string values from nested API data.
     */
    private function collect_scalar_strings($value, array &$collector)
    {
        if (is_string($value) && $value !== '') {
            $collector[] = $value;
            return;
        }

        if (is_scalar($value) || $value === null) {
            return;
        }

        if (is_array($value)) {
            foreach ($value as $nested) {
                $this->collect_scalar_strings($nested, $collector);
            }
        }
    }

    /**
     * Ensure a user is a member of the Wereldfietser group.
     */
    private function ensure_wereldfietser_group_membership($user_id)
    {
        $group_id = $this->get_wereldfietser_group_id();
        if (!$group_id) {
            return;
        }

        $sql = 'SELECT 1
            FROM ' . USER_GROUP_TABLE . '
            WHERE user_id = ' . (int) $user_id . '
                AND group_id = ' . (int) $group_id;
        $result = $this->db->sql_query_limit($sql, 1);
        $exists = (bool) $this->db->sql_fetchrow($result);
        $this->db->sql_freeresult($result);

        if ($exists) {
            $this->refresh_user_permissions_cache((int) $user_id);
            return;
        }

        $sql = 'INSERT INTO ' . USER_GROUP_TABLE . ' ' . $this->db->sql_build_array('INSERT', [
            'group_id' => (int) $group_id,
            'user_id' => (int) $user_id,
            'group_leader' => 0,
            'user_pending' => 0,
        ]);
        $this->db->sql_query($sql);
        $this->refresh_user_permissions_cache((int) $user_id);
    }

    /**
     * Remove a user from the Wereldfietser group.
     */
    private function remove_wereldfietser_group_membership($user_id)
    {
        if ((int) $user_id <= ANONYMOUS) {
            return;
        }

        $group_id = $this->get_wereldfietser_group_id();
        if (!$group_id) {
            return;
        }

        $sql = 'DELETE FROM ' . USER_GROUP_TABLE . '
            WHERE user_id = ' . (int) $user_id . '
                AND group_id = ' . (int) $group_id;
        $this->db->sql_query($sql);
        $this->refresh_user_permissions_cache((int) $user_id);
    }

    /**
     * Clear cached user permissions so forum ACL is recalculated.
     */
    private function refresh_user_permissions_cache($user_id)
    {
        if ((int) $user_id <= ANONYMOUS) {
            return;
        }

        $sql = 'UPDATE ' . USERS_TABLE . '
            SET user_permissions = \'\',
                user_perm_from = 0
            WHERE user_id = ' . (int) $user_id;
        $this->db->sql_query($sql);
    }

    /**
     * Find the configured Wereldfietser group id.
     */
    private function get_wereldfietser_group_id()
    {
        $sql = 'SELECT group_id
            FROM ' . GROUPS_TABLE . "
            WHERE group_name = 'Wereldfietser'
                OR group_name = 'WERELDFIETSER'
                OR group_name = 'wereldfietser'";
        $result = $this->db->sql_query_limit($sql, 1);
        $row = $this->db->sql_fetchrow($result);
        $this->db->sql_freeresult($result);

        return $row ? (int) $row['group_id'] : 0;
    }

    public function autologin() { return null; }
    public function logout($data, $new_session) {}
    public function acp() { return null; }
    public function get_acp_template($new_config) { return null; }
    public function get_login_data() { return null; }
    public function validate_session($user) { return null; }
    public function login_link_has_necessary_data(array $login_link_data) { return null; }
    public function link_account(array $link_data) {}
    public function get_auth_link_data($user_id = 0) { return null; }
    public function unlink_account(array $link_data) {}
}