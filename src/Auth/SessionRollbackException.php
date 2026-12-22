<?php
/**
 * Distinguish incomplete session cleanup without retaining sensitive causes.
 *
 * @package SW\Securelogin
 */

declare(strict_types=1);

namespace SW\Securelogin\Auth;

defined( 'ABSPATH' ) || exit;

use RuntimeException;

/** A failed login whose new session or browser state could not be cleaned up. */
final class SessionRollbackException extends RuntimeException {}
