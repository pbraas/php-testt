<?php
/**
 *
 * Wereldfietser. An extension for the phpBB Forum Software package.
 *
 * @copyright (c) 2025, Phillip Braas, https://www.wereldfietser.nl
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 */

namespace wereldfietser\wereldfietser\event;

/**
 * @ignore
 */
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use phpbb\db\driver\driver_interface;
use phpbb\request\request_interface;
use phpbb\user;

/**
 * Wereldfietser Event listener.
 */
class main_listener implements EventSubscriberInterface
{
	/**
	 * Map phpBB core events to the listener methods that should handle those events
	 *
	 * @return array
	 */
	public static function getSubscribedEvents()
	{
		return [
			'core.user_setup'							=> 'load_language_on_setup',
			'core.page_header'							=> 'lock_reg_details_for_linked_users',
			'core.ucp_profile_reg_details_validate'		=> 'prevent_reg_details_changes_for_linked_users',
			'core.ucp_profile_reg_details_sql_ary'		=> 'prevent_reg_details_changes_for_linked_users',
			'core.viewonline_overwrite_location'		=> 'viewonline_page',
		];
	}

	/* @var \phpbb\language\language */
	protected $language;

	/* @var \phpbb\controller\helper */
	protected $helper;

	/* @var \phpbb\template\template */
	protected $template;

	/* @var user */
	protected $user;

	/** @var string phpEx */
	protected $php_ext;

	/** @var driver_interface */
	protected $db;

	/** @var request_interface */
	protected $request;

	/**
	 * Constructor
	 *
	 * @param \phpbb\language\language	$language	Language object
	 * @param \phpbb\controller\helper	$helper		Controller helper object
	 * @param \phpbb\template\template	$template	Template object
	 * @param user                      $user       User object
	 * @param string                    $php_ext    phpEx
	 */
	public function __construct(\phpbb\language\language $language, \phpbb\controller\helper $helper, \phpbb\template\template $template, driver_interface $db, request_interface $request, user $user, $php_ext)
	{
		$this->language = $language;
		$this->helper   = $helper;
		$this->template = $template;
		$this->db = $db;
		$this->request = $request;
		$this->user = $user;
		$this->php_ext  = $php_ext;
	}

	/**
	 * Load common language files during user setup
	 *
	 * @param \phpbb\event\data	$event	Event object
	 */
	public function load_language_on_setup($event)
	{
		$lang_set_ext = $event['lang_set_ext'];
		$lang_set_ext[] = [
			'ext_name' => 'wereldfietser/wereldfietser',
			'lang_set' => 'common',
		];
		$event['lang_set_ext'] = $lang_set_ext;
	}

	/**
	 * Add a link to the controller in the forum navbar
	 */
	public function add_page_header_link()
	{
		$this->template->assign_vars([
			'U_WERELDFIETSER_PAGE'	=> $this->helper->route('wereldfietser_wereldfietser_controller', ['name' => 'wereld']),
		]);
	}

	/**
	 * Show users viewing Wereldfietser page on the Who Is Online page
	 *
	 * @param \phpbb\event\data	$event	Event object
	 */
	public function viewonline_page($event)
	{
		if ($event['on_page'][1] === 'app' && strrpos($event['row']['session_page'], 'app.' . $this->php_ext . '/demo') === 0)
		{
			$event['location'] = $this->language->lang('VIEWING_WERELDFIETSER_WERELDFIETSER');
			$event['location_url'] = $this->helper->route('wereldfietser_wereldfietser_controller', ['name' => 'wereld']);
		}
	}

	/**
	 * Mark the reg_details page as read-only for restricted users.
	 */
	public function lock_reg_details_for_linked_users()
	{
		if ((int) $this->user->data['user_id'] === ANONYMOUS)
		{
			return;
		}

		$mode = $this->request->variable('mode', '');
		if ($mode !== 'reg_details')
		{
			return;
		}

		// On some phpBB routes, "i" is numeric module id (e.g. 164) instead of "ucp_profile".
		$module = $this->request->variable('i', '');
		if ($module !== 'ucp_profile' && !is_numeric($module))
		{
			return;
		}

		if ($this->is_credential_change_locked_user())
		{
			$linked_id = $this->get_linked_wereldfietser_id();
			$this->template->assign_vars([
				'S_WERELDFIETSER_READONLY' => true,
				'WERELDFIETSER_LINKED_ID' => (string) $linked_id,
			]);
		}
	}

	/**
	 * Reject attempts to save registration details for restricted users.
	 *
	 * @param array $event
	 */
	public function prevent_reg_details_changes_for_linked_users($event)
	{
		if ((int) $this->user->data['user_id'] === ANONYMOUS)
		{
			return;
		}

		if (!$this->is_credential_change_locked_user())
		{
			return;
		}

		// Validation event: block saving and show readonly message.
		if (isset($event['error']) && is_array($event['error']))
		{
			$error = $event['error'];
			$error[] = 'WERELDFIETSER_REG_DETAILS_READONLY';
			$event['error'] = $error;
		}

		// SQL event: ensure no reg_details changes are persisted.
		if (isset($event['sql_ary']) && is_array($event['sql_ary']))
		{
			$sql_ary = [];
			$event['sql_ary'] = $sql_ary;
		}

		// Also keep the current username to avoid post-event username updates in core flow.
		if (isset($event['data']) && is_array($event['data']))
		{
			$data = $event['data'];
			$data['username'] = $this->user->data['username'];
			$event['data'] = $data;
		}
	}

	/**
	 * Restrict account-credential changes for linked users and all Wereldfietser members.
	 *
	 * @return bool
	 */
	private function is_credential_change_locked_user()
	{
		return $this->get_linked_wereldfietser_id() !== '' || $this->is_wereldfietser_group_member();
	}

	/**
	 * Return the linked Wereldfietser ID for the current user.
	 *
	 * @return string
	 */
	private function get_linked_wereldfietser_id()
	{
		$sql = 'SELECT pf_wereldfietser_id FROM ' . PROFILE_FIELDS_DATA_TABLE . ' WHERE user_id = ' . (int) $this->user->data['user_id'];
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		return !empty($row['pf_wereldfietser_id']) ? (string) $row['pf_wereldfietser_id'] : '';
	}

	/**
	 * Check whether current user is in the Wereldfietser phpBB group.
	 *
	 * @return bool
	 */
	private function is_wereldfietser_group_member()
	{
		$sql = 'SELECT 1
			FROM ' . USER_GROUP_TABLE . ' ug
			INNER JOIN ' . GROUPS_TABLE . ' g
				ON g.group_id = ug.group_id
			WHERE ug.user_id = ' . (int) $this->user->data['user_id'] . '
				AND ug.user_pending = 0
				AND (g.group_name = \'Wereldfietser\' OR g.group_name = \'WERELDFIETSER\')';
		$result = $this->db->sql_query_limit($sql, 1);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		return (bool) $row;
	}
}
