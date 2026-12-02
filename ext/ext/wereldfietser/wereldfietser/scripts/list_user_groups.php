<?php

declare(strict_types=1);

// CLI-only safety guard.
if (PHP_SAPI !== 'cli') {
	fwrite(STDERR, "This script can only be run from CLI.\n");
	exit(1);
}

$options = getopt('', ['username::']);
$input_username = trim((string) ($options['username'] ?? 'meneerfietst'));

if ($input_username === '') {
	fwrite(STDERR, "Username cannot be empty.\n");
	exit(1);
}

define('IN_PHPBB', true);
$phpbb_root_path = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR;
$phpEx = 'php';
require $phpbb_root_path . 'common.' . $phpEx;

$username_candidates = [$input_username];
$without_spaces = str_replace(' ', '', $input_username);
if ($without_spaces !== '' && !in_array($without_spaces, $username_candidates, true)) {
	$username_candidates[] = $without_spaces;
}

$user_row = null;
$matched_username = '';

foreach ($username_candidates as $candidate) {
	$sql = 'SELECT user_id, username, group_id
		FROM ' . USERS_TABLE . "
		WHERE username_clean = '" . $db->sql_escape(utf8_clean_string($candidate)) . "'";
	$result = $db->sql_query_limit($sql, 1);
	$row = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);

	if ($row) {
		$user_row = $row;
		$matched_username = $candidate;
		break;
	}
}

if (!$user_row) {
	fwrite(STDERR, "User not found: {$input_username}\n");
	exit(1);
}

$user_id = (int) $user_row['user_id'];

// Fetch all group memberships
$sql = 'SELECT ug.group_id, g.group_name, ug.group_leader, ug.user_pending
	FROM ' . USER_GROUP_TABLE . ' ug
	JOIN ' . GROUPS_TABLE . ' g ON g.group_id = ug.group_id
	WHERE ug.user_id = ' . $user_id . '
	ORDER BY g.group_name';
$result = $db->sql_query($sql);
$groups = [];
while ($group_row = $db->sql_fetchrow($result)) {
	$groups[] = $group_row;
}
$db->sql_freeresult($result);

// Display results
echo "\n╔════════════════════════════════════════════════════════════════╗\n";
echo "║ FORUM GROUPS: {$user_row['username']}\n";
echo "╚════════════════════════════════════════════════════════════════╝\n\n";

echo "👤 USER INFO\n";
echo "  user_id:         {$user_row['user_id']}\n";
echo "  username:        {$user_row['username']}\n";
echo "  default_group:   {$user_row['group_id']}\n\n";

echo "👥 FORUM GROUPS\n";
if (empty($groups)) {
	echo "  (none)\n\n";
} else {
	foreach ($groups as $group) {
		$group_name = $group['group_name'];
		$group_id = $group['group_id'];
		$is_default = ($group_id == $user_row['group_id']) ? ' [DEFAULT]' : '';
		$is_pending = $group['user_pending'] ? ' [PENDING]' : '';
		$is_leader = $group['group_leader'] ? ' [LEADER]' : '';
		echo "  • {$group_name} (ID: {$group_id}){$is_default}{$is_pending}{$is_leader}\n";
	}
	echo "\n";
}

echo "✓ Group listing complete.\n";
