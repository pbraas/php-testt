<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli')
{
	fwrite(STDERR, "This script can only be run from CLI.\n");
	exit(1);
}

$options = getopt('', ['execute', 'username::']);
$execute = array_key_exists('execute', $options);
$input_username = trim((string) ($options['username'] ?? 'meneerfietst'));

if ($input_username === '')
{
	fwrite(STDERR, "Username cannot be empty.\n");
	exit(1);
}

define('IN_PHPBB', true);
$phpbb_root_path = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR;
$phpEx = 'php';
require $phpbb_root_path . 'common.' . $phpEx;

$username_candidates = [$input_username];
$without_spaces = str_replace(' ', '', $input_username);
if ($without_spaces !== '' && !in_array($without_spaces, $username_candidates, true))
{
	$username_candidates[] = $without_spaces;
}

$user_row = null;
$matched_username = '';

foreach ($username_candidates as $candidate)
{
	$sql = 'SELECT user_id, username, group_id
		FROM ' . USERS_TABLE . "
		WHERE username_clean = '" . $db->sql_escape(utf8_clean_string($candidate)) . "'";
	$result = $db->sql_query_limit($sql, 1);
	$row = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);

	if ($row)
	{
		$user_row = $row;
		$matched_username = $candidate;
		break;
	}
}

if (!$user_row)
{
	fwrite(STDERR, "User not found: {$input_username}\n");
	exit(1);
}

$user_id = (int) $user_row['user_id'];

$sql = 'SELECT pf_wereldfietser_id
	FROM ' . PROFILE_FIELDS_DATA_TABLE . '
	WHERE user_id = ' . $user_id;
$result = $db->sql_query($sql);
$profile_row = $db->sql_fetchrow($result);
$db->sql_freeresult($result);
$current_link_id = $profile_row && isset($profile_row['pf_wereldfietser_id']) ? (string) $profile_row['pf_wereldfietser_id'] : '(missing)';

$sql = 'SELECT group_id
	FROM ' . GROUPS_TABLE . "
	WHERE group_name = 'REGISTERED'
		AND group_type = " . GROUP_SPECIAL;
$result = $db->sql_query_limit($sql, 1);
$registered_group = $db->sql_fetchrow($result);
$db->sql_freeresult($result);

if (!$registered_group)
{
	fwrite(STDERR, "REGISTERED group was not found.\n");
	exit(1);
}

$registered_group_id = (int) $registered_group['group_id'];

$sql = 'SELECT group_id
	FROM ' . GROUPS_TABLE . "
	WHERE group_name = 'Wereldfietser'
		OR group_name = 'WERELDFIETSER'";
$result = $db->sql_query_limit($sql, 1);
$wereldfietser_group = $db->sql_fetchrow($result);
$db->sql_freeresult($result);
$wereldfietser_group_id = $wereldfietser_group ? (int) $wereldfietser_group['group_id'] : 0;

$sql = 'SELECT 1
	FROM ' . USER_GROUP_TABLE . '
	WHERE user_id = ' . $user_id . '
		AND group_id = ' . $registered_group_id;
$result = $db->sql_query_limit($sql, 1);
$has_registered_membership = (bool) $db->sql_fetchrow($result);
$db->sql_freeresult($result);

echo "User: {$user_row['username']} (user_id={$user_id})\n";
echo "Lookup matched: {$matched_username}\n";
echo "Current pf_wereldfietser_id: {$current_link_id}\n";
echo 'Wereldfietser group id: ' . ($wereldfietser_group_id ?: 'not found') . "\n";
echo "Current default group_id: {$user_row['group_id']}\n";
echo 'Has REGISTERED membership: ' . ($has_registered_membership ? 'yes' : 'no') . "\n";

if (!$execute)
{
	echo "\nDry run only. Re-run with --execute to apply changes.\n";
	echo "Example: php ext/wereldfietser/wereldfietser/scripts/reset_to_non_wereldfietser.php --execute --username=\"meneerfietst\"\n";
	exit(0);
}

$db->sql_transaction('begin');

if ($profile_row)
{
	$sql = 'UPDATE ' . PROFILE_FIELDS_DATA_TABLE . '
		SET pf_wereldfietser_id = 0
		WHERE user_id = ' . $user_id;
	$db->sql_query($sql);
}
else
{
	$sql = 'INSERT INTO ' . PROFILE_FIELDS_DATA_TABLE . " (user_id, pf_wereldfietser_id)
		VALUES ({$user_id}, 0)";
	$db->sql_query($sql);
}

if ($wereldfietser_group_id)
{
	$sql = 'DELETE FROM ' . USER_GROUP_TABLE . '
		WHERE user_id = ' . $user_id . '
			AND group_id = ' . $wereldfietser_group_id;
	$db->sql_query($sql);
}

$sql = 'UPDATE ' . USERS_TABLE . '
	SET group_id = ' . $registered_group_id . '
	WHERE user_id = ' . $user_id;
$db->sql_query($sql);

if (!$has_registered_membership)
{
	$sql = 'INSERT INTO ' . USER_GROUP_TABLE . " (group_id, user_id, group_leader, user_pending)
		VALUES ({$registered_group_id}, {$user_id}, 0, 0)";
	$db->sql_query($sql);
}

$db->sql_transaction('commit');

echo "\nReset complete.\n";
echo "- pf_wereldfietser_id set to 0\n";
echo "- Removed from Wereldfietser group (if present)\n";
echo "- Default group set to REGISTERED\n";
echo "- REGISTERED membership ensured\n";
