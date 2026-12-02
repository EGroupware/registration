<?php

/**
 * Tests that registration_bo::confirm() stores the confirmed registration
 *
 * The register_code of a registration is only accepted while it is pending. confirm() has to store the
 * registration as confirmed, so the record shows it as registered, the code can not be used a second time,
 * and the username and password stored for an account sign-up are removed.
 *
 * Setup: an account sign-up saved like registration_ui::register() does (registration_bo::save() with
 * account_lid, password and contact fields, no mail sent), with the registration config set to a known primary
 * group and no additional groups. tearDown() removes the registration, the created account and its contact,
 * and restores the config.
 *
 * @link http://www.egroupware.org
 * @package registration
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

require_once __DIR__.'/../../api/tests/LoggedInTest.php';
require_once __DIR__.'/../../api/tests/AclFixtureTrait.php';

use EGroupware\Api;

class ConfirmStatusTest extends Api\LoggedInTest
{
	use Api\AclFixtureTrait;

	/**
	 * @var ?int reg_id of the registration created by the test
	 */
	protected $reg_id;

	/**
	 * @var ?string account_lid of the account the registration creates
	 */
	protected $account_lid;

	/**
	 * @var ?int contact_id of the sign-up's contact, confirm() only marks it deleted, if the addressbook keeps history
	 */
	protected $pending_contact_id;

	protected function tearDown() : void
	{
		try
		{
			if ($this->reg_id)
			{
				registration_bo::delete($this->reg_id);
			}
			if ($this->pending_contact_id)
			{
				$GLOBALS['egw']->db->delete('egw_addressbook', ['contact_id' => $this->pending_contact_id], __LINE__, __FILE__, 'addressbook');
			}
			if ($this->account_lid && ($account_id = $GLOBALS['egw']->accounts->name2id($this->account_lid, 'account_lid', 'u')))
			{
				$person_id = $GLOBALS['egw']->accounts->id2name($account_id, 'person_id');
				require_once EGW_SERVER_ROOT.'/admin/inc/class.admin_cmd_delete_account.inc.php';
				$this->asAdmin(function() use ($account_id)
				{
					(new \admin_cmd_delete_account($account_id, null, true))->run();
				});
				// deleting the account keeps its contact as a regular one
				if ($person_id)
				{
					$GLOBALS['egw']->db->delete('egw_addressbook', ['contact_id' => $person_id], __LINE__, __FILE__, 'addressbook');
				}
			}
			$this->restoreAclFixtures();
		}
		finally
		{
			parent::tearDown();
		}
	}

	/**
	 * Pass criteria: after confirm() the account exists, the stored registration is confirmed with neither
	 * username nor password, and a second confirm() with the same code is refused.
	 */
	public function testConfirmStoresRegistrationAsConfirmed()
	{
		$default = $GLOBALS['egw']->accounts->name2id('Default', 'account_lid', 'g');
		$this->assertNotEmpty($default, 'precondition: Default group exists');
		$this->setConfig('registration', 'primary_group', [$default]);
		$this->setConfig('registration', 'groups', []);

		$this->account_lid = 'regconfirm_'.bin2hex(random_bytes(4));
		$password = 'Reg-Test-'.bin2hex(random_bytes(8));
		$this->reg_id = registration_bo::save([
			'account_lid' => $this->account_lid,
			'password' => $password,
			'password2' => $password,
			'n_given' => 'Registration',
			'n_family' => 'Confirm Test',
			'email' => $this->account_lid.'@example.org',
			'timestamp' => time() + 3600,
		]);
		$this->assertNotEmpty($this->reg_id, 'registration saved');
		$code = $this->row()['register_code'];
		$this->pending_contact_id = $this->row()['contact_id'];

		$this->assertNotEmpty(registration_bo::confirm($code), 'confirm() accepts the pending code');
		$this->assertNotEmpty($GLOBALS['egw']->accounts->name2id($this->account_lid, 'account_lid', 'u'), 'account created');

		$row = $this->row();
		$this->assertEquals(registration_bo::CONFIRMED, $row['status'], 'registration stored as confirmed');
		$this->assertEmpty($row['account_lid'], 'username removed from the registration');
		$this->assertEmpty($row['password'], 'password removed from the registration');

		$this->assertFalse(registration_bo::confirm($code), 'code refused a second time');
	}

	/**
	 * The stored registration row
	 */
	protected function row() : array
	{
		return $GLOBALS['egw']->db->select('egw_registration', '*', ['reg_id' => $this->reg_id],
			__LINE__, __FILE__, false, '', 'registration')->fetch() ?: [];
	}
}
