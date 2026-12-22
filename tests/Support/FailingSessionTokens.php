<?php
/** Controlled failures through the real Core session-manager API and usermeta store. */
declare(strict_types=1);

final class FailingSessionTokens extends WP_User_Meta_Session_Tokens {
	public static bool $rejectCreate = false;
	public static bool $rejectDestroy = false;
	public static bool $throwDestroy = false;

	protected function update_session( $verifier, $session = null ) {
		if ( null === $session && self::$throwDestroy ) throw new RuntimeException( 'Private session manager error: ' . $verifier );
		if ( null === $session ? self::$rejectDestroy : self::$rejectCreate ) return;
		parent::update_session( $verifier, $session );
	}
}
