<?php

/**
 * Tests for the access check of registration_ui::view()
 *
 * view() is a public menuaction, also reachable WITHOUT login through registration/index.php, which creates a
 * session of the anonymous user. A registration's register_code is its confirmation link, for a lost-password
 * registration the password-reset token, so view() must neither show a registration to the anonymous user nor
 * to a user who can not read its contact, and must never send the code to the client.
 *
 * Setup: a fresh non-admin test account and a lost-password registration for it, saved like lost_password()
 * does (registration_bo::save(), without sending a mail). Both are removed again in tearDown().
 *
 * @link http://www.egroupware.org
 * @package registration
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

require_once __DIR__.'/../../api/tests/LoggedInTest.php';
require_once __DIR__.'/../../api/tests/AclFixtureTrait.php';

use EGroupware\Api;
use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;

class ViewAccessTest extends Api\LoggedInTest
{
	use Api\AclFixtureTrait;

	/**
	 * @var int[] reg_id of registrations created by the test
	 */
	protected $reg_ids = [];

	/**
	 * @var int[] contact_id of contacts created by the test
	 */
	protected $contact_ids = [];

	protected function tearDown() : void
	{
		try
		{
			foreach($this->reg_ids as $reg_id)
			{
				registration_bo::delete($reg_id);
			}
			foreach($this->contact_ids as $contact_id)
			{
				$GLOBALS['egw']->db->delete('egw_addressbook', ['contact_id' => $contact_id], __LINE__, __FILE__, 'addressbook');
			}
			$this->restoreAclFixtures();
		}
		finally
		{
			parent::tearDown();
		}
	}

	/**
	 * Create a lost-password registration for a contact
	 *
	 * @return array [reg_id, register_code]
	 */
	protected function createRegistration(int $contact_id) : array
	{
		$reg_id = registration_bo::save([
			'contact_id' => $contact_id,
			'timestamp' => time() + 3600,
			'post_confirm_hook' => 'registration.registration_ui.change_password',
		], false);
		$this->assertNotEmpty($reg_id, 'registration saved');
		$this->reg_ids[] = $reg_id;
		$code = $GLOBALS['egw']->db->select('egw_registration', 'register_code', ['reg_id' => $reg_id],
			__LINE__, __FILE__, false, '', 'registration')->fetchColumn();
		$this->assertMatchesRegularExpression('/^[0-9a-zA-Z]{40}$/', $code);

		return [$reg_id, $code];
	}

	/**
	 * Anonymous GET of the view through registration/index.php
	 *
	 * Constraint: needs registration enabled with a usable anonymous account on the instance the web server runs
	 * (EGW_URL, default http://localhost/egroupware), as without it no anonymous session is created at all;
	 * skipped otherwise. The test does not change the registration config, as the web server may cache it.
	 *
	 * Pass criteria: the response contains neither the register_code nor the registration's view template.
	 */
	public function testAnonymousViewDoesNotShowRegistration()
	{
		if (!registration_bo::anonymous_account())
		{
			$this->markTestSkipped('Registration is not enabled with a usable anonymous account');
		}
		$account = $GLOBALS['egw']->accounts->read($this->createTestAccount());
		$this->assertNotEmpty($account['person_id'], 'test account has a contact');
		[$reg_id, $code] = $this->createRegistration($account['person_id']);

		$base = rtrim(getenv('EGW_URL') ?: 'http://localhost/egroupware', '/');
		$response = (new Client([RequestOptions::HTTP_ERRORS => false, RequestOptions::TIMEOUT => 20,
			RequestOptions::ALLOW_REDIRECTS => false]))
			->request('GET', $base.'/registration/index.php?menuaction=registration.registration_ui.view&reg_id='.$reg_id);
		$body = (string)$response->getBody();

		// assertFalse(str_contains()), as a failing assertStringNotContainsString() would print the code
		$this->assertFalse(str_contains($body, $code), 'register_code sent to the anonymous user');
		$this->assertFalse(str_contains($body, 'registration.view'), 'registration view shown to the anonymous user');
	}

	/**
	 * A non-admin user who can not read the registration's contact
	 *
	 * Setup: a private contact in the personal addressbook of a fresh test account, which grants nothing to the
	 * user running the test; that user's admin run right is removed for the duration of the call.
	 *
	 * Pass criteria: view() throws NoPermission\Record before rendering anything.
	 */
	public function testUserWithoutContactReadIsRefused()
	{
		$owner = $this->createTestAccount();
		$this->asAdmin(function() use ($owner)
		{
			$contact = ['n_family' => 'Registration view test', 'owner' => $owner, 'private' => 1];
			$this->contact_ids[] = (new Api\Contacts())->save($contact, true);
		});
		$this->assertNotEmpty(end($this->contact_ids), 'contact saved');
		$this->assertFalse((new Api\Contacts())->check_perms(Api\Acl::READ, end($this->contact_ids)), 'precondition: contact not readable');
		[$reg_id] = $this->createRegistration(end($this->contact_ids));

		$this->expectException(Api\Exception\NoPermission\Record::class);
		$this->viewAsNonAdmin($reg_id);
	}

	/**
	 * Pass criteria: an unknown reg_id throws the same exception as a refused one, so ids can not be probed
	 */
	public function testUnknownRegistrationIsRefused()
	{
		$this->expectException(Api\Exception\NoPermission\Record::class);
		$this->viewAsNonAdmin(2147483647);
	}

	/**
	 * Call view() for a reg_id, without the admin run right of the user running the test
	 */
	protected function viewAsNonAdmin(int $reg_id)
	{
		$apps =& $GLOBALS['egw_info']['user']['apps'];
		$admin = $apps['admin'] ?? null;
		unset($apps['admin']);
		$get = $_GET;
		$_GET['reg_id'] = (string)$reg_id;
		try
		{
			return (new registration_ui())->view();
		}
		finally
		{
			$_GET = $get;
			if (isset($admin)) $apps['admin'] = $admin;
		}
	}
}
