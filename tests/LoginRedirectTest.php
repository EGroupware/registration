<?php

/**
 * Tests that "Go back to login" of the registration pages does not offer the anonymous user's name
 *
 * Every request to registration/index.php without a session creates a session of the anonymous user, which sets
 * the "last_loginid" cookie the login page prefills the username from. registration_ui::login() has to end that
 * session and remove the cookie again.
 *
 * Setup: none, plain HTTP requests with a cookie jar, without login.
 * Constraint: needs registration enabled with a usable anonymous account on the instance the web server runs
 * (EGW_URL, default http://localhost/egroupware), as without it no anonymous session is created; skipped otherwise.
 *
 * @link http://www.egroupware.org
 * @package registration
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

require_once __DIR__.'/../../api/tests/LoggedInTest.php';

use EGroupware\Api;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\RequestOptions;

class LoginRedirectTest extends Api\LoggedInTest
{
	/**
	 * Pass criteria: the sign-up page sets last_loginid to the anonymous user (precondition), "Go back to login"
	 * redirects to login.php, removes the last_loginid cookie, and the login page then prefills no username.
	 */
	public function testGoBackToLoginRemovesAnonymousUsername()
	{
		if (!($anon_id = registration_bo::anonymous_account()))
		{
			$this->markTestSkipped('Registration is not enabled with a usable anonymous account');
		}
		$anon_lid = $GLOBALS['egw']->accounts->id2name($anon_id);
		$base = rtrim(getenv('EGW_URL') ?: 'http://localhost/egroupware', '/');
		$jar = new CookieJar();
		$client = new Client([RequestOptions::HTTP_ERRORS => false, RequestOptions::TIMEOUT => 20,
			RequestOptions::ALLOW_REDIRECTS => false, RequestOptions::COOKIES => $jar]);

		$client->request('GET', $base.'/registration/index.php');
		$this->assertSame($anon_lid, $jar->getCookieByName('last_loginid')?->getValue(),
			'precondition: the sign-up page sets last_loginid to the anonymous user');

		$response = $client->request('GET', $base.'/registration/index.php?menuaction=registration.registration_ui.login');
		$this->assertStringContainsString('/login.php', $response->getHeaderLine('Location'), 'redirected to the login page');
		$this->assertNull($jar->getCookieByName('last_loginid'), 'last_loginid cookie removed');

		$login = (string)$client->request('GET', $base.'/login.php')->getBody();
		$this->assertFalse((bool)preg_match('/name="login"[^>]*value="'.preg_quote($anon_lid, '/').'"/', $login),
			'login page prefills the anonymous user');
	}
}
