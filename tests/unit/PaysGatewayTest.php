<?php
/**
 * Pays and Comgate adapters (M5).
 *
 * Threat model rows (spec 23.1): forged or replayed notification (Pays
 * HMAC-MD5, Comgate shop secret plus status query), amount manipulation,
 * notification for the other mode, open redirect from the API response,
 * state change from the return URL, duplicated monthly charges.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Pays\Tests;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Pays\PaysGateway;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Payments\PendingPayments;
use DonateCZ\Payments\RenewalScheduler;
use DonateCZ\Payments\StatusUnavailable;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Pays\Tests\Support\PaysFlow;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\WpTestCase;

final class PaysGatewayTest extends WpTestCase {

	private const TRANS_ID = 'AB12-CD34-EF56';

	private DonationFlow $f;

	protected function setUp(): void {
		parent::setUp();
		$this->f = new DonationFlow();
	}

	/**
	 * @param array<string, mixed> $overrides Input overrides.
	 */
	private function donate( array $overrides = array() ): Donation {
		$out = $this->f->service->create( $this->f->input( $overrides ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status, (string) wp_json_encode( $out->body ) );
		$rows = array_values( $this->f->store->donations );
		$last = end( $rows );
		$this->assertIsArray( $last );
		return Donation::from_row( $last );
	}

	private function reload( Donation $donation ): Donation {
		$fresh = $this->f->store->find_donation( $donation->public_id );
		$this->assertNotNull( $fresh );
		return $fresh;
	}

	/* ---------------------------------------------------------------- Pays */

	/**
	 * Signed confirmation query.
	 *
	 * @param Donation              $donation  Donation.
	 * @param array<string, string> $overrides Field overrides (applied before signing).
	 * @param string                $password  API password.
	 * @return array<string, string>
	 */
	private function pays_fields( Donation $donation, array $overrides = array(), string $password = PaysFlow::PASSWORD ): array {
		$fields         = array_merge(
			array(
				'PaymentOrderID'                => '39278646',
				'MerchantOrderNumber'           => $donation->public_id,
				'PaymentOrderStatusID'          => '3',
				'CurrencyID'                    => 'CZK',
				'Amount'                        => (string) $donation->charged_amount()->amount,
				'CurrencyBaseUnits'             => '100',
				'PaymentOrderStatusDescription' => 'Platba kartou byla uspesna',
			),
			$overrides
		);
		$fields['hash'] = PaysGateway::hash( $fields, $password );
		return $fields;
	}

	/**
	 * @param array<string, string> $fields Query fields.
	 */
	private function pays_request( array $fields ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/webhook/pays' );
		foreach ( $fields as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $request;
	}

	/**
	 * @param PaysGateway           $pays   Gateway.
	 * @param array<string, string> $fields Query fields.
	 */
	private function pays_deliver( PaysGateway $pays, array $fields ): string {
		$result = '';
		foreach ( $pays->handle_webhook( $this->pays_request( $fields ) ) as $event ) {
			$result = $this->f->processor->process( $event );
		}
		return $result;
	}

	public function test_pays_hash_follows_the_manual(): void {
		$fields = array(
			'PaymentOrderID'       => '39278646',
			'MerchantOrderNumber'  => 'OBJ20160001',
			'PaymentOrderStatusID' => '3',
			'CurrencyID'           => 'CZK',
			'Amount'               => '34100',
			'CurrencyBaseUnits'    => '100',
		);
		// Data2Hash from the example in the Pays manual; the manual does not give the password (OPEN-QUESTIONS).
		$this->assertSame( hash_hmac( 'md5', '39278646OBJ201600013CZK34100100', 'password' ), PaysGateway::hash( $fields, 'password' ) );
	}

	public function test_pays_payment_url(): void {
		PaysFlow::with_pays( $this->f );
		$donation = $this->donate();
		$this->assertNull( $donation->gateway_payment_id );
		$out = $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$url = (string) ( $out->body['redirect'] ?? '' );
		$this->assertStringStartsWith( PaysGateway::PAYMENT_URL . '?', $url );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( '111111', $query['Merchant'] );
		$this->assertSame( '222222', $query['Shop'] );
		$this->assertSame( 'CZK', $query['Currency'] );
		$this->assertSame( '50000', $query['Amount'] );
		$this->assertSame( 'CS-CZ', $query['Lang'] );
		$this->assertSame( 'jana@example.org', $query['Email'] );
		$this->assertTrue( \DonateCZ\Core\Uuid::is_valid( (string) $query['MerchantOrderNumber'] ) );
		$this->assertStringStartsWith( 'https://example.org/', (string) $query['ReturnURL'] );
		$this->assertArrayNotHasKey( 'hash', $query );
		$this->assertStringNotContainsString( PaysFlow::PASSWORD, $url );
	}

	public function test_pays_confirmation_records_the_payment_once(): void {
		$pays     = PaysFlow::with_pays( $this->f );
		$donation = $this->donate();
		$fields   = $this->pays_fields( $donation );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->pays_deliver( $pays, $fields ) );
		$paid = $this->reload( $donation );
		$this->assertSame( DonationStatus::Paid, $paid->status );
		$this->assertSame( '39278646', $paid->gateway_payment_id );
		$this->assertSame( PaymentProcessor::DUPLICATE, $this->pays_deliver( $pays, $fields ), 'Pays retries the same confirmation.' );

		$fields['hash'] = strtoupper( $fields['hash'] );
		$this->assertSame( PaymentProcessor::DUPLICATE, $this->pays_deliver( $pays, $fields ), 'The hash is compared case-insensitively.' );
	}

	public function test_pays_forged_confirmations_are_refused(): void {
		$pays     = PaysFlow::with_pays( $this->f );
		$donation = $this->donate();

		$tampered           = $this->pays_fields( $donation );
		$tampered['Amount'] = '100';
		$bad_password       = $this->pays_fields( $donation, array(), 'guess' );
		$missing            = $this->pays_fields( $donation );
		unset( $missing['CurrencyBaseUnits'] );
		foreach ( array( $tampered, $bad_password, $missing ) as $fields ) {
			try {
				$pays->handle_webhook( $this->pays_request( $fields ) );
				$this->fail( 'A forged confirmation must be refused.' );
			} catch ( InvalidNotification $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status );

		// Correctly signed, but not the amount of the donation.
		$this->assertSame( PaymentProcessor::ERROR, $this->pays_deliver( $pays, $this->pays_fields( $donation, array( 'Amount' => '100' ) ) ) );
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status );
	}

	public function test_pays_unrealized_payment_and_return(): void {
		$pays     = PaysFlow::with_pays( $this->f );
		$donation = $this->donate();
		$return   = $this->pays_request( $this->pays_fields( $donation ) );
		$result   = $pays->handle_return( $return );
		$this->assertSame( $donation->public_id, $result->donation_public_id );
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status, 'The return never changes the state.' );

		$this->assertSame( PaymentProcessor::PROCESSED, $this->pays_deliver( $pays, $this->pays_fields( $donation, array( 'PaymentOrderStatusID' => '2' ) ) ) );
		$this->assertSame( DonationStatus::Failed, $this->reload( $donation )->status );
		$this->assertTrue(
			$pays->handle_return(
				$this->pays_request(
					array(
						'PaymentOrderStatusID' => '2',
						'MerchantOrderNumber'  => $donation->public_id,
					)
				)
			)->cancelled_by_donor
		);
	}

	public function test_pays_has_no_status_query_refund_or_recurring_api(): void {
		$pays     = PaysFlow::with_pays( $this->f );
		$donation = $this->donate();
		$this->assertSame( RenewalMode::Reminder, $pays->renewal_mode() );
		$this->assertFalse( $pays->refund( $donation, null )->success );

		$this->f->store->donations[ $donation->id ]['gateway_payment_id'] = '39278646';
		$this->f->store->donations[ $donation->id ]['created_at']         = gmdate( 'Y-m-d H:i:s', DonationFlow::NOW - 600 );
		try {
			$pays->fetch_status( $donation );
			$this->fail( 'Pays has no status query.' );
		} catch ( StatusUnavailable $e ) {
			$this->assertNotSame( '', $e->getMessage() );
		}
		$before = count( $this->f->log->rows );
		$result = ( new PendingPayments( $this->f->store, $this->f->gateways, $this->f->processor, $this->f->logger, static fn(): int => 24, static fn(): int => DonationFlow::NOW ) )->run();
		$this->assertSame( 0, $result['checked'] );
		$this->assertCount( $before, $this->f->log->rows, 'No warning every few minutes.' );

		$fields = array_column( $pays->settings_fields(), 'description', 'key' );
		$this->assertSame( 'https://example.org/wp-json/donate-cz/v1/webhook/pays', $fields['pays_url_confirm'] );
	}
}
