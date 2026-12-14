<?php
/**
 * Credentials of the Pays gateway: the same rule in both modes as
 * the other gateways of Donate CZ (moved from its GatewayCredentialsTest).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Pays\Tests;

use DonateCZ\Admin\GatewaysPage;
use DonateCZ\Core\Crypto;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Mode;
use DonateCZ\Payments\Credentials;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\ArrayTokenCache;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\FakeHttpClient;
use DonateCZ\Tests\Support\MemoryOrderNumbers;
use DonateCZ\Tests\Support\WpTestCase;
use DonateCZ\Pays\{PaysGateway};

final class CredentialsTest extends WpTestCase {

	private Settings $settings;

	protected function setUp(): void {
		parent::setUp();
		$this->settings = new Settings( new ArrayOptionStore(), new Crypto( 'test-key', array() ), static fn(): ?string => null );
	}

	/**
	 * Summary and tooltip of a gateway in the current mode.
	 *
	 * @param GatewayInterface $gateway Gateway.
	 * @return array{0: string, 1: string}
	 */
	private function state( GatewayInterface $gateway ): array {
		$tab = GatewaysPage::status_tab( $gateway->credentials() );
		$this->assertSame( Credentials::READY === $tab['status'], $gateway->is_configured(), 'One rule for the tab and the payment flow.' );
		return array( $tab['status'], $tab['status_title'] );
	}

	public function test_credentials_use_the_same_rule_in_both_modes(): void {
		$settings = $this->settings;
		$secret   = static fn( string $name ): string => $settings->get_secret( $name );
		foreach ( Mode::cases() as $mode ) {
			$m       = $mode->value;
			$gateway = new PaysGateway( $mode, $secret, 'https://example.org/return', 'https://example.org/webhook' );
			$values  = array(
				"pays_{$m}_merchant"     => '1',
				"pays_{$m}_shop"         => '2',
				"pays_{$m}_api_password" => 'secret',
			);
			$this->assertSame( 'none', $this->state( $gateway )[0], $m );
			$names = array_keys( $values );
			$this->settings->set_secret( $names[1], $values[ $names[1] ] );
			$this->assertSame( 'partial', $this->state( $gateway )[0], $m );
			foreach ( $values as $name => $value ) {
				$this->settings->set_secret( $name, $value );
			}
			$this->assertSame( 'ready', $this->state( $gateway )[0], $m );
			$this->settings->set_secret( "pays_{$m}_shop", 'abc' );
			$this->assertStringContainsString( 'Unexpected format:', $this->state( $gateway )[1], $m );
		}
	}
}
