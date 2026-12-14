<?php
/**
 * Configured Pays gateway over the Donate CZ test flow.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Pays\Tests\Support;

use DonateCZ\Domain\Mode;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Pays\PaysGateway;

/**
 * Replaces DonationFlow::with_pays() of Donate CZ 1.0.7.
 */
final class PaysFlow {

	public const PASSWORD = 'pays-' . 'api-password';

	/**
	 * Registers a configured Pays gateway for cards and bank buttons.
	 *
	 * @param DonationFlow $f    Flow.
	 * @param Mode         $mode Gateway mode.
	 */
	public static function with_pays( DonationFlow $f, Mode $mode = Mode::Test ): PaysGateway {
		$names = PaysGateway::secret_names( $mode );
		$f->settings->set_secret( $names['merchant'], '111111' );
		$f->settings->set_secret( $names['shop'], '222222' );
		$f->settings->set_secret( $names['password'], self::PASSWORD );
		$settings = $f->settings;
		return $f->with_gateway( new PaysGateway( $mode, static fn( string $name ): string => $settings->get_secret( $name ), 'https://example.org/wp-json/donate-cz/v1/return/pays', 'https://example.org/wp-json/donate-cz/v1/webhook/pays' ), array( 'card', 'bank_button' ) );
	}
}
