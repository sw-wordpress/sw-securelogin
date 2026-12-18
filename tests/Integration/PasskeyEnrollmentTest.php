<?php
/** Cookie-session REST boundaries and real database persistence. */
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SW\Securelogin\Auth\Reauthentication;
use SW\Securelogin\Core\MigrationRunner;
use SW\Securelogin\Core\Migrations\InitializeSettings;
use SW\Securelogin\Core\SettingsRepository;
use SW\Securelogin\Modules\Passkeys\Base64Url;
use SW\Securelogin\Modules\Passkeys\CredentialRepository;
use SW\Securelogin\Modules\Passkeys\PasskeysModule;
use SW\Securelogin\Modules\Passkeys\PasskeysSchema;
use SW\Securelogin\Modules\Passkeys\PrivacyController;
use SW\Securelogin\Modules\Passkeys\RegistrationController;
use SW\Securelogin\Modules\Passkeys\RelyingParty;
use SW\Securelogin\Modules\Passkeys\VerifiedCredential;
use SW\Securelogin\Modules\Passkeys\WebAuthnService;
use SW\Securelogin\Security\RateLimiter;
use SW\Securelogin\Security\TransactionRepository;

final class PasskeyEnrollmentTest extends TestCase {
	private CredentialRepository $credentials;
	private TransactionRepository $transactions;
	private RegistrationController $controller;
	private string $token;
	private int $userId;
	private array $fixture;
	private mixed $oldHttps;

	protected function setUp(): void {
		global $wpdb;
		$this->oldHttps = $_SERVER['HTTPS'] ?? null;
		$_SERVER['HTTPS'] = 'on';
		delete_option( 'swsl_schema_version' );
		$runner = new MigrationRunner( $wpdb, array( 1 => new InitializeSettings(), 2 => new PasskeysSchema() ) );
		$this->assertTrue( $runner->run() );
		foreach ( array( 'swsl_passkeys', 'swsl_transactions', 'swsl_user_handles', 'swsl_limits' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . $suffix ) );
		}
		$user = get_user_by( 'login', 'swsl-test-admin' );
		$this->userId = $user->ID;
		wp_set_current_user( $this->userId );
		$this->token = WP_Session_Tokens::get_instance( $this->userId )->create( time() + 600 );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->userId, time() + 600, 'logged_in', $this->token );
		$this->credentials = new CredentialRepository( $wpdb );
		$this->transactions = new TransactionRepository( $wpdb );
		$this->fixture = json_decode( file_get_contents( dirname( __DIR__ ) . '/Fixtures/WebAuthn/chromium.json' ), true, 512, JSON_THROW_ON_ERROR );
		$rp = new RelyingParty( 'https://example.test', 'example.test' );
		$this->controller = new RegistrationController( $rp, $this->credentials, $this->transactions, new Reauthentication( $this->transactions, new RateLimiter( $wpdb ) ), new RateLimiter( $wpdb ), new WebAuthnService( $rp ) );
		rest_get_server();
		$this->controller->register();
	}

	protected function tearDown(): void {
		global $wpdb;
		WP_Session_Tokens::get_instance( $this->userId )->destroy( $this->token );
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		wp_set_current_user( 0 );
		if ( null === $this->oldHttps ) unset( $_SERVER['HTTPS'] );
		else $_SERVER['HTTPS'] = $this->oldHttps;
		foreach ( array( 'swsl_passkeys', 'swsl_transactions', 'swsl_user_handles', 'swsl_limits' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . $suffix ) );
		}
		delete_option( 'swsl_passkeys_rp' );
		delete_option( 'swsl_schema_version' );
		delete_option( 'swsl_settings' );
	}

	private function request( string $path, string $method = 'POST', array $body = array(), array $headers = array(), array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/sw-securelogin/v1/passkeys' . $path );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'Origin', 'https://example.test' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		foreach ( $headers as $name => $value ) $request->set_header( $name, $value );
		$request->set_body( json_encode( $body, JSON_THROW_ON_ERROR ) );
		$request->set_query_params( $query );
		return rest_get_server()->dispatch( $request );
	}

	private function grant(): string {
		$response = $this->request( '/reauthenticate', 'POST', array( 'password' => 'swsl-disposable-test-password' ) );
		$this->assertSame( 200, $response->get_status(), json_encode( $response->get_data() ) );
		return $response->get_data()['grant'];
	}

	private function fixtureTransaction( string $name = 'Test key' ): string {
		global $wpdb;
		return $this->transactions->issue( $this->userId, ( new Reauthentication( $this->transactions, new RateLimiter( $wpdb ) ) )->binding(), 'registration', array(
			'challenge' => $this->fixture['challenge'], 'handle' => Base64Url::encode( $this->credentials->handle( $this->userId ) ), 'name' => $name,
		), time() + 120 );
	}

	private function verifyBody( string $transaction ): array {
		return array( 'transaction' => $transaction, 'rawId' => $this->fixture['rawId'], 'clientDataJSON' => $this->fixture['clientDataJSON'], 'attestationObject' => $this->fixture['attestationObject'], 'transports' => array( 'internal' ) );
	}

	public function testFreshPasswordProofOptionsAndOneTimeGrant(): void {
		$this->assertSame( 400, $this->request( '/registration/options', 'POST', array( 'grant' => str_repeat( 'a', 64 ), 'name' => 'test' ) )->get_status() );
		$grant = $this->grant();
		$response = $this->request( '/registration/options', 'POST', array( 'grant' => $grant, 'name' => 'Laptop' ) );
		$this->assertSame( 200, $response->get_status() );
		$data = json_decode( json_encode( $response->get_data() ), true );
		$this->assertSame( 'required', $data['publicKey']['authenticatorSelection']['userVerification'] );
		$this->assertSame( 'none', $data['publicKey']['attestation'] );
		$this->assertSame( 400, $this->request( '/registration/options', 'POST', array( 'grant' => $grant, 'name' => 'Replay' ) )->get_status() );
	}

	public function testRegistrationIsConsumedOnceAndNoSessionIsCreated(): void {
		$before = WP_Session_Tokens::get_instance( $this->userId )->get_all();
		$body = $this->verifyBody( $this->fixtureTransaction() );
		$this->assertSame( 200, $this->request( '/registration/verify', 'POST', $body )->get_status() );
		$this->assertCount( 1, $this->credentials->listForUser( $this->userId ) );
		$this->assertSame( 400, $this->request( '/registration/verify', 'POST', $body )->get_status() );
		$this->assertSame( $before, WP_Session_Tokens::get_instance( $this->userId )->get_all() );
		$this->assertSame( 200, $this->request( '', 'GET' )->get_status() );
	}

	public function testFailedValidationConsumesTransactionAndStoresNothing(): void {
		$body = $this->verifyBody( $this->fixtureTransaction() );
		$wrong = $body;
		$wrong['rawId'] = Base64Url::encode( random_bytes( 32 ) );
		$this->assertSame( 400, $this->request( '/registration/verify', 'POST', $wrong )->get_status() );
		$this->assertSame( 400, $this->request( '/registration/verify', 'POST', $body )->get_status() );
		$this->assertCount( 0, $this->credentials->listForUser( $this->userId ) );
	}

	public function testMissingNonceWrongOriginAndNoCookieAreRejected(): void {
		$this->assertSame( 403, $this->request( '', 'GET', array(), array( 'X-WP-Nonce' => '' ) )->get_status() );
		$this->assertSame( 403, $this->request( '', 'GET', array(), array( 'Origin' => 'https://evil.example.test' ) )->get_status() );
		$cookie = $_COOKIE[ LOGGED_IN_COOKIE ];
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		$this->assertSame( 403, $this->request( '', 'GET' )->get_status() );
		$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
	}

	public function testProofCannotBeUsedFromAnotherSessionOrAfterExpiry(): void {
		global $wpdb;
		$grant = $this->grant();
		$original = $_COOKIE[ LOGGED_IN_COOKIE ];
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->userId, time() + 600, 'logged_in', 'another-test-session' );
		$this->assertSame( 400, $this->request( '/registration/options', 'POST', array( 'grant' => $grant, 'name' => 'wrong session' ) )->get_status() );
		$_COOKIE[ LOGGED_IN_COOKIE ] = $original;
		$wpdb->update( $wpdb->prefix . 'swsl_transactions', array( 'expires_at' => time() - 1 ), array( 'token_hash' => hash( 'sha256', $grant ) ) );
		$this->assertSame( 400, $this->request( '/registration/options', 'POST', array( 'grant' => $grant, 'name' => 'expired' ) )->get_status() );
	}

	public function testFailedPasswordsAreRateLimited(): void {
		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			$this->assertSame( 400, $this->request( '/reauthenticate', 'POST', array( 'password' => 'wrong' ) )->get_status() );
		}
		$this->assertSame( 400, $this->request( '/reauthenticate', 'POST', array( 'password' => 'swsl-disposable-test-password' ) )->get_status() );
		$this->assertSame( $this->token, wp_get_session_token() );
	}

	public function testRenameAndRevokeRequireFreshProofAndOwnership(): void {
		$this->assertSame( 200, $this->request( '/registration/verify', 'POST', $this->verifyBody( $this->fixtureTransaction() ) )->get_status() );
		$id = $this->credentials->listForUser( $this->userId )[0]['id'];
		$this->assertSame( 400, $this->request( '/' . $id, 'DELETE', array( 'grant' => str_repeat( 'a', 64 ) ) )->get_status() );
		$this->assertSame( 200, $this->request( '/' . $id, 'PATCH', array( 'grant' => $this->grant(), 'name' => 'New name' ) )->get_status() );
		$this->assertSame( 'New name', $this->credentials->listForUser( $this->userId )[0]['name'] );
		$this->assertFalse( $this->credentials->revoke( $this->userId + 999, (int) $id ) );
		$this->assertFalse( $this->credentials->rename( $this->userId + 999, (int) $id, 'stolen' ) );
		$this->assertSame( 200, $this->request( '/' . $id, 'DELETE', array( 'grant' => $this->grant() ) )->get_status() );
		$this->assertCount( 0, $this->credentials->listForUser( $this->userId ) );
	}

	public static function credentialMutations(): array {
		return array(
			'rename' => array( 'PATCH', array( 'name' => 'Renamed' ) ),
			'revoke' => array( 'DELETE', array() ),
		);
	}

	#[DataProvider('credentialMutations')]
	public function testMutationTargetsOnlyTheUrlCredential( string $method, array $fields ): void {
		$other = wp_insert_user( array( 'user_login' => 'swsl-mutation-fixture', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
		$this->assertIsInt( $other );
		try {
			$handle = $this->credentials->handle( $this->userId );
			foreach ( array( 'First', 'Second' ) as $name ) {
				$this->credentials->add( $this->userId, $handle, new VerifiedCredential( random_bytes( 32 ), 'public fixture', 0, '', false, false ), $name, array() );
			}
			$this->credentials->add( $other, $this->credentials->handle( $other ), new VerifiedCredential( random_bytes( 32 ), 'public fixture', 0, '', false, false ), 'Foreign', array() );
			$original = array_column( $this->credentials->listForUser( $this->userId ), 'name', 'id' );
			[ $target, $alternative ] = array_keys( $original );
			$foreign = $this->credentials->listForUser( $other );
			$path = '/' . $target;
			$query = array( 'id' => $alternative );

			$body = $fields + array( 'grant' => $this->grant() );
			$this->assertSame( 403, $this->request( $path, $method, $body, array( 'X-WP-Nonce' => '' ), $query )->get_status() );
			$this->assertSame( 400, $this->request( $path, $method, $body + array( 'id' => $alternative ) )->get_status() );
			$this->assertSame( $original, array_column( $this->credentials->listForUser( $this->userId ), 'name', 'id' ) );

			$this->assertSame( 200, $this->request( $path, $method, $body, array(), $query )->get_status() );
			$expected = 'PATCH' === $method ? array( $target => 'Renamed', $alternative => 'Second' ) : array( $alternative => 'Second' );
			$this->assertSame( $expected, array_column( $this->credentials->listForUser( $this->userId ), 'name', 'id' ) );
			$this->assertSame( 400, $this->request( '/' . $alternative, $method, $body )->get_status() );

			$body['grant'] = $this->grant();
			$this->assertSame( 400, $this->request( '/' . $foreign[0]['id'], $method, $body, array(), $query )->get_status() );
			$this->assertSame( $foreign, $this->credentials->listForUser( $other ) );
			$this->assertSame( $expected, array_column( $this->credentials->listForUser( $this->userId ), 'name', 'id' ) );
			$this->assertSame( 400, $this->request( '/' . $alternative, $method, $body )->get_status() );
		} finally {
			wp_delete_user( $other );
		}
	}

	public function testCredentialLimitAndGlobalUniqueness(): void {
		global $wpdb;
		$handle = $this->credentials->handle( $this->userId );
		for ( $i = 0; $i < CredentialRepository::LIMIT; ++$i ) {
			$this->credentials->add( $this->userId, $handle, new VerifiedCredential( random_bytes( 32 ), 'test public key', 0, '', false, false ), 'Test', array() );
		}
		$this->expectException( RuntimeException::class );
		$this->credentials->add( $this->userId, $handle, new VerifiedCredential( random_bytes( 32 ), 'test public key', 0, '', false, false ), 'Excess', array() );
	}

	public function testSingleWinnerOnIndependentConnections(): void {
		global $wpdb;
		$token = $this->transactions->issue( $this->userId, 'test-binding', 'test', array( 'safe' => true ), time() + 30 );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->set_prefix( $wpdb->prefix );
		try {
			$independent = new TransactionRepository( $other );
			$this->assertNull( $independent->consume( $token, $this->userId + 1, 'test-binding', 'test' ) );
			$this->assertNotNull( $independent->consume( $token, $this->userId, 'test-binding', 'test' ) );
			$this->assertNull( $this->transactions->consume( $token, $this->userId, 'test-binding', 'test' ) );
		} finally { $other->close(); }
	}

	private function withCredentialReadFailure( callable $action ): mixed {
		global $wpdb;
		$table = $wpdb->prefix . 'swsl_passkeys';
		$reject = static fn( string $sql ): string => str_starts_with( $sql, 'SELECT ' ) && str_contains( $sql, 'FROM `' . $table . '` WHERE user_id = ' ) ? 'SELECT * FROM swsl_test_missing_credentials_table' : $sql;
		$previous = $wpdb->suppress_errors();
		add_filter( 'query', $reject );
		try {
			return $action();
		} finally {
			remove_filter( 'query', $reject );
			$wpdb->suppress_errors( $previous );
		}
	}

	private function privacyAjax( string $operation, int $requestId, array $page ): array {
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';
		$post = $_POST;
		$request = $_REQUEST;
		$_POST = $_REQUEST = $page + array(
			'id'       => $requestId,
			'security' => wp_create_nonce( 'wp-privacy-' . $operation . '-personal-data-' . $requestId ),
		);
		$finished = new RuntimeException( 'Core ended the AJAX response.' );
		$die = static fn(): Closure => static function () use ( $finished ): never {
			throw $finished;
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die );
		ob_start();
		try {
			call_user_func( "wp_ajax_wp_privacy_{$operation}_personal_data" );
			$this->fail( 'Core did not terminate the AJAX response.' );
		} catch ( RuntimeException $exception ) {
			if ( $finished !== $exception ) {
				throw $exception;
			}
			return json_decode( ob_get_contents(), true, 512, JSON_THROW_ON_ERROR );
		} finally {
			ob_end_clean();
			remove_filter( 'wp_die_ajax_handler', $die );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			$_POST = $post;
			$_REQUEST = $request;
		}
	}

	public function testCredentialListDistinguishesReadFailureFromNoCredentials(): void {
		$empty = $this->request( '', 'GET' );
		$this->assertSame( 200, $empty->get_status() );
		$this->assertSame( array( 'credentials' => array() ), $empty->get_data() );
		$this->assertSame( 200, $this->request( '/registration/verify', 'POST', $this->verifyBody( $this->fixtureTransaction() ) )->get_status() );

		$failed = $this->withCredentialReadFailure( fn() => $this->request( '', 'GET' ) );
		$this->assertSame( 400, $failed->get_status() );
		$this->assertSame( 'swsl_passkey_failed', $failed->get_data()['code'] );
		$this->assertCount( 1, $this->request( '', 'GET' )->get_data()['credentials'] );
	}

	public function testEnrollmentDoesNotIssueOptionsWhenExclusionsCannotBeRead(): void {
		global $wpdb;
		$this->assertSame( 200, $this->request( '/registration/verify', 'POST', $this->verifyBody( $this->fixtureTransaction() ) )->get_status() );
		$body = array( 'grant' => $this->grant(), 'name' => 'Another key' );

		$failed = $this->withCredentialReadFailure( fn() => $this->request( '/registration/options', 'POST', $body ) );
		$this->assertSame( 400, $failed->get_status() );
		$this->assertArrayNotHasKey( 'transaction', $failed->get_data() );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE purpose = %s', $wpdb->prefix . 'swsl_transactions', 'registration' ) ) );
		$this->assertSame( 400, $this->request( '/registration/options', 'POST', $body )->get_status() );
		$body['grant'] = $this->grant();
		$retry = $this->request( '/registration/options', 'POST', $body );
		$this->assertSame( 200, $retry->get_status() );
		$data = json_decode( json_encode( $retry->get_data() ), true );
		$this->assertSame( $this->fixture['rawId'], $data['publicKey']['excludeCredentials'][0]['id'] );
	}

	public function testPrivacyExportReadFailureAbortsTheCoreAjaxPage(): void {
		global $wpdb;
		$privacy = new PrivacyController( $wpdb, $this->credentials );
		$email = get_userdata( $this->userId )->user_email;
		$this->assertSame( array( 'data' => array(), 'done' => true ), $privacy->export( $email ) );
		$this->assertSame( 200, $this->request( '/registration/verify', 'POST', $this->verifyBody( $this->fixtureTransaction() ) )->get_status() );
		$requestId = wp_create_user_request( $email, 'export_personal_data', array(), 'confirmed' );
		$this->assertIsInt( $requestId );
		$first = static fn( array $exporters ): array => $privacy->exporters( array() ) + $exporters;
		add_filter( 'wp_privacy_personal_data_exporters', $first, PHP_INT_MAX );
		try {
			$response = $this->withCredentialReadFailure( fn() => $this->privacyAjax( 'export', $requestId, array( 'exporter' => 1, 'page' => 1 ) ) );
			$this->assertFalse( $response['success'], 'Core must abort the export on a credential read error.' );
			$this->assertSame( 'swsl_passkey_export_failed', $response['data'][0]['code'] );
			$this->assertNotEmpty( $response['data'][0]['message'] );
			$this->assertSame( 'request-confirmed', get_post_status( $requestId ) );
			$this->assertCount( 1, $privacy->export( $email )['data'] );
		} finally {
			remove_filter( 'wp_privacy_personal_data_exporters', $first, PHP_INT_MAX );
			wp_delete_post( $requestId, true );
		}
	}

	public static function erasureWriteFailures(): array {
		return array(
			'first delete'   => array( 'swsl_passkeys', 1 ),
			'partial purge'  => array( 'swsl_user_handles', 0 ),
		);
	}

	#[DataProvider('erasureWriteFailures')]
	public function testCoreErasurePreservesTheRequestForRetryOnWriteFailure( string $failedTable, int $remainingCredentials ): void {
		global $wpdb;
		$this->assertSame( 200, $this->request( '/registration/verify', 'POST', $this->verifyBody( $this->fixtureTransaction() ) )->get_status() );
		$this->transactions->issue( $this->userId, 'test-binding', 'test', array(), time() + 120 );
		$email = get_userdata( $this->userId )->user_email;
		$requestId = wp_create_user_request( $email, 'remove_personal_data', array(), 'confirmed' );
		$this->assertIsInt( $requestId );
		$privacy = new PrivacyController( $wpdb, $this->credentials );
		$pages = array();
		$register = static function ( array $erasers ) use ( $privacy, &$pages ): array {
			unset( $erasers['swsl_passkeys'] );
			$paged = array(
				'swsl-paged-fixture' => array(
					'eraser_friendly_name' => 'Paged test eraser',
					'callback'             => static function ( string $email, int $page ) use ( &$pages ): array {
						$pages[] = $page;
						return array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => 2 === $page );
					},
				),
			);
			return $privacy->erasers( $paged + $erasers );
		};
		add_filter( 'wp_privacy_personal_data_erasers', $register, PHP_INT_MAX );
		add_filter( 'pre_wp_mail', '__return_true' );
		try {
			$passkeys = count( apply_filters( 'wp_privacy_personal_data_erasers', array() ) );
			$erase = fn( int $eraser, int $page ): array => $this->privacyAjax( 'erase', $requestId, array( 'eraser' => $eraser, 'page' => $page ) );
			$earlierErasers = function () use ( $erase, $passkeys, $requestId ): void {
				$this->assertFalse( $erase( 1, 1 )['data']['done'] );
				$this->assertTrue( $erase( 1, 2 )['data']['done'] );
				for ( $eraser = 2; $eraser < $passkeys; ++$eraser ) {
					$this->assertTrue( $erase( $eraser, 1 )['data']['done'] );
				}
				$this->assertSame( 'request-confirmed', get_post_status( $requestId ) );
			};
			$earlierErasers();

			$table = $wpdb->prefix . $failedTable;
			$reject = static fn( string $sql ): string => str_starts_with( $sql, 'DELETE FROM `' . $table . '` ' ) ? 'DELETE FROM swsl_test_missing_erasure_table' : $sql;
			$previous = $wpdb->suppress_errors();
			add_filter( 'query', $reject );
			try {
				$failed = $erase( $passkeys, 1 );
				// Core requests the next page only for a successful, unfinished response.
				if ( $failed['success'] && ! $failed['data']['done'] ) {
					$erase( $passkeys, 2 );
				}
			} finally {
				remove_filter( 'query', $reject );
				$wpdb->suppress_errors( $previous );
			}
			$this->assertSame( 'request-confirmed', get_post_status( $requestId ), 'The failed purge must leave the request open for a retry.' );
			$this->assertFalse( $failed['success'] );
			$this->assertSame( 'swsl_passkey_erasure_failed', $failed['data'][0]['code'] );
			$this->assertSame( 'Passkey data could not be erased. Please retry.', $failed['data'][0]['message'] );
			$this->assertCount( $remainingCredentials, $this->credentials->listForUser( $this->userId ) );
			$this->assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SELECT handle FROM %i WHERE user_id = %d', $wpdb->prefix . 'swsl_user_handles', $this->userId ) ) );
			$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'swsl_transactions', $this->userId ) ) );

			$earlierErasers();
			$retried = $erase( $passkeys, 1 );
			$this->assertTrue( $retried['success'] );
			$this->assertTrue( $retried['data']['done'] );
			$this->assertTrue( $retried['data']['items_removed'] );
			$this->assertFalse( $retried['data']['items_retained'] );
			$this->assertSame( 'request-completed', get_post_status( $requestId ) );
			$this->assertSame( array( 1, 2, 1, 2 ), $pages );
			$this->assertSame( array(), $this->credentials->listForUser( $this->userId ) );
			$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT handle FROM %i WHERE user_id = %d', $wpdb->prefix . 'swsl_user_handles', $this->userId ) ) );
			$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'swsl_transactions', $this->userId ) ) );
		} finally {
			remove_filter( 'pre_wp_mail', '__return_true' );
			remove_filter( 'wp_privacy_personal_data_erasers', $register, PHP_INT_MAX );
			wp_delete_post( $requestId, true );
		}
	}

	public function testPrivacyErasureAndExpiryCleanup(): void {
		global $wpdb;
		$this->assertSame( 200, $this->request( '/registration/verify', 'POST', $this->verifyBody( $this->fixtureTransaction() ) )->get_status() );
		$privacy = new PrivacyController( $wpdb, $this->credentials );
		$user = get_userdata( $this->userId );
		$this->assertCount( 1, $privacy->export( $user->user_email )['data'] );
		$this->assertTrue( $privacy->erase( $user->user_email )['items_removed'] );
		$this->assertCount( 0, $this->credentials->listForUser( $this->userId ) );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM swsltest_swsl_transactions' ) );
		$wpdb->insert( $wpdb->prefix . 'swsl_user_handles', array( 'user_id' => 99999999, 'handle' => random_bytes( 32 ) ) );
		$this->transactions->issue( $this->userId, 'expired', 'test', array(), time() - 1 );
		$privacy->cleanup();
		$this->assertNull( $wpdb->get_var( 'SELECT handle FROM swsltest_swsl_user_handles WHERE user_id = 99999999' ) );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM swsltest_swsl_transactions' ) );
	}
	public function testParallelWorkersHaveExactlyOneWinner(): void {
		$token = $this->transactions->issue( $this->userId, 'parallel-test-binding', 'test', array(), time() + 30 );
		$barrier = tempnam( sys_get_temp_dir(), 'swsl-barrier-' );
		unlink( $barrier );
		$workers = array();
		try {
			for ( $i = 0; $i < 2; ++$i ) {
				$process = proc_open( array( PHP_BINARY, __DIR__ . '/consume-worker.php', $token, (string) $this->userId, $barrier ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
				$this->assertIsResource( $process );
				$workers[] = array( $process, $pipes );
			}
			touch( $barrier );
			$wins = 0;
			foreach ( $workers as [ $process, $pipes ] ) {
				$output = stream_get_contents( $pipes[1] );
				$error = stream_get_contents( $pipes[2] );
				fclose( $pipes[1] ); fclose( $pipes[2] );
				$this->assertSame( 0, proc_close( $process ), $error );
				$this->assertContains( $output, array( '0', '1' ) );
				$wins += (int) $output;
			}
			$this->assertSame( 1, $wins );
		} finally {
			if ( file_exists( $barrier ) ) unlink( $barrier );
			foreach ( glob( $barrier . '.*' ) as $marker ) unlink( $marker );
		}
	}

	public function testDuplicateCredentialIsRejectedAcrossOwners(): void {
		global $wpdb;
		$this->assertSame( 200, $this->request( '/registration/verify', 'POST', $this->verifyBody( $this->fixtureTransaction() ) )->get_status() );
		$other = wp_insert_user( array( 'user_login' => 'swsl-duplicate-fixture', 'user_pass' => wp_generate_password(), 'user_email' => 'swsl-duplicate@example.test', 'role' => 'subscriber' ) );
		$this->assertIsInt( $other );
		$old = $wpdb->suppress_errors( true );
		try {
			$rejected = false;
			try {
				$this->credentials->add( $other, $this->credentials->handle( $other ), new VerifiedCredential( Base64Url::decode( $this->fixture['rawId'], 1023 ), 'public fixture', 0, '', false, false ), 'Duplicate', array() );
			} catch ( RuntimeException $expected ) { $rejected = true; }
			$this->assertTrue( $rejected );
			$this->assertCount( 0, $this->credentials->listForUser( $other ) );
			$this->assertCount( 1, $this->credentials->listForUser( $this->userId ) );
		} finally {
			$wpdb->suppress_errors( $old );
			$this->credentials->purgeUser( $other );
			wp_delete_user( $other );
		}
	}

	public function testUserDeletionCleansDataEvenWhenModuleIsDisabled(): void {
		global $wpdb;
		$owner = wp_insert_user( array( 'user_login' => 'swsl-delete-fixture', 'user_pass' => wp_generate_password(), 'user_email' => 'swsl-delete@example.test', 'role' => 'subscriber' ) );
		$this->assertIsInt( $owner );
		$handle = $this->credentials->handle( $owner );
		$this->credentials->add( $owner, $handle, new VerifiedCredential( random_bytes( 32 ), 'public fixture', 0, '', false, false ), 'Remove me', array() );
		$this->transactions->issue( $owner, 'test', 'test', array(), time() + 30 );
		update_option( 'swsl_settings', array( 'enabled_modules' => array() ), false );
		( new PasskeysModule( $wpdb, new SettingsRepository() ) )->registerSettings();
		$this->assertTrue( wp_delete_user( $owner ) );
		$this->assertCount( 0, $this->credentials->listForUser( $owner ) );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT handle FROM %i WHERE user_id = %d', $wpdb->prefix . 'swsl_user_handles', $owner ) ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'swsl_transactions', $owner ) ) );
	}

	public function testPinnedOriginChangesAndMalformedSettingsFailClosed(): void {
		global $wpdb;
		$parts = wp_parse_url( site_url() );
		$origin = 'https://' . $parts['host'] . ( isset( $parts['port'] ) && 443 !== $parts['port'] ? ':' . $parts['port'] : '' );
		update_option( 'swsl_passkeys_rp', array( 'origin' => $origin, 'id' => $parts['host'] ) );
		$settings = new SettingsRepository();
		$module = new PasskeysModule( $wpdb, $settings );
		$this->assertSame( array(), $module->requirements() );
		$change = static fn() => 'https://changed.example.test';
		add_filter( 'pre_option_siteurl', $change );
		try { $this->assertNotEmpty( $module->requirements() ); }
		finally { remove_filter( 'pre_option_siteurl', $change ); }
		$this->assertSame( $origin, get_option( 'swsl_passkeys_rp' )['origin'] );
		update_option( 'swsl_settings', array( 'enabled_modules' => array( 'passkeys', 123 ) ) );
		$this->assertSame( array(), $settings->enabledModules() );
	}

}
