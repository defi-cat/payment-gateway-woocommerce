<?php
/**
 * Minimal PayGateway API client.
 *
 * Deliberately free of WooCommerce dependencies: inside WordPress it uses
 * the wp_remote_* HTTP API (proxies, filters and cert bundle all respected),
 * and falls back to cURL when those functions don't exist — which is what
 * lets the test harness exercise this exact class outside WordPress.
 */

if ( ! defined( 'ABSPATH' ) && PHP_SAPI !== 'cli' ) {
	exit;
}

class PayGateway_Client {

	/** @var string */
	private $api_key;

	/** @var string */
	private $api_secret;

	/** @var string */
	private $base_url;

	/** @var int */
	private $timeout;

	/**
	 * Operator brand, used only in error text the merchant reads. Optional
	 * so existing callers keep working; defaults to the built-in name.
	 */
	protected $brand;

	public function __construct( $api_key, $api_secret, $base_url, $timeout = 30, $brand = 'PayGateway' ) {
		$this->api_key    = $api_key;
		$this->api_secret = $api_secret;
		$this->base_url   = rtrim( $base_url, '/' );
		$this->timeout    = $timeout;
		$this->brand      = '' !== trim( (string) $brand ) ? trim( (string) $brand ) : 'PayGateway';
	}

	/**
	 * Create an invoice. Mirrors POST /api/payments/invoice.
	 *
	 * @param array $params amount|fiat_amount(+fiat_currency), currency,
	 *                      order_id, customer_email, success_url, cancel_url,
	 *                      expires_in_minutes, chain (omit = customer picks).
	 * @return array Decoded invoice response.
	 * @throws PayGateway_Api_Exception On any non-2xx or transport failure.
	 */
	public function create_invoice( array $params ) {
		return $this->request( 'POST', '/api/payments/invoice', $params, true );
	}

	/**
	 * Fetch an invoice's current state. Public endpoint — the id itself is
	 * the capability, same as the hosted checkout page uses.
	 *
	 * @param string $invoice_id Invoice UUID.
	 * @return array
	 * @throws PayGateway_Api_Exception
	 */
	public function get_invoice( $invoice_id ) {
		return $this->request( 'GET', '/api/payments/invoice/' . rawurlencode( $invoice_id ), null, false );
	}

	/**
	 * Verify a webhook signature.
	 *
	 * MUST be called with the raw request body exactly as received — never a
	 * re-encoded copy. The signature is HMAC-SHA256 over the exact bytes the
	 * gateway sent, and PHP's json_decode/json_encode round trip does not
	 * preserve those bytes. hash_equals() keeps the comparison constant-time.
	 *
	 * @param string $raw_body  Raw request body bytes.
	 * @param string $signature Value of the X-PayGateway-Signature header.
	 * @param string $secret    The endpoint's whsec_... signing secret.
	 * @return bool
	 */
	public static function verify_webhook_signature( $raw_body, $signature, $secret ) {
		if ( ! is_string( $raw_body ) || ! is_string( $signature ) || '' === $signature || '' === $secret ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $raw_body, $secret );
		return hash_equals( $expected, strtolower( trim( $signature ) ) );
	}

	// ------------------------------------------------------------------

	/**
	 * @param string     $method GET|POST.
	 * @param string     $path   Leading-slash API path.
	 * @param array|null $body   JSON body for POST.
	 * @param bool       $auth   Attach the API key/secret headers.
	 * @return array
	 * @throws PayGateway_Api_Exception
	 */
	private function request( $method, $path, $body, $auth ) {
		$url     = $this->base_url . $path;
		$headers = array( 'Accept' => 'application/json' );

		if ( $auth ) {
			$headers['x-api-key']    = $this->api_key;
			$headers['x-api-secret'] = $this->api_secret;
		}
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}

		if ( function_exists( 'wp_remote_request' ) ) {
			$response = wp_remote_request(
				$url,
				array(
					'method'  => $method,
					'headers' => $headers,
					'body'    => null === $body ? null : wp_json_encode( $body ),
					'timeout' => $this->timeout,
				)
			);
			if ( is_wp_error( $response ) ) {
				throw new PayGateway_Api_Exception( $response->get_error_message(), 0 );
			}
			$status = wp_remote_retrieve_response_code( $response );
			$text   = wp_remote_retrieve_body( $response );
		} else {
			list( $status, $text ) = $this->curl_request( $method, $url, $headers, $body );
		}

		$data = json_decode( $text, true );

		if ( $status < 200 || $status >= 300 ) {
			$message = is_array( $data ) && ! empty( $data['error'] )
				? $data['error']
				: $this->brand . ' request failed with HTTP ' . $status;
			// Field-level zod issues make merchant-facing errors actionable.
			if ( is_array( $data ) && ! empty( $data['issues'] ) && is_array( $data['issues'] ) ) {
				$details = array();
				foreach ( $data['issues'] as $issue ) {
					if ( ! empty( $issue['message'] ) ) {
						$details[] = $issue['message'];
					}
				}
				if ( $details ) {
					$message .= ' (' . implode( '; ', $details ) . ')';
				}
			}
			throw new PayGateway_Api_Exception( $message, $status );
		}

		if ( ! is_array( $data ) ) {
			throw new PayGateway_Api_Exception( $this->brand . ' returned a non-JSON response', $status );
		}

		return $data;
	}

	/**
	 * Plain-cURL transport for use outside WordPress (test harness, CLI).
	 *
	 * @return array{0:int,1:string} [status, body]
	 * @throws PayGateway_Api_Exception
	 */
	private function curl_request( $method, $url, array $headers, $body ) {
		$header_lines = array();
		foreach ( $headers as $name => $value ) {
			$header_lines[] = $name . ': ' . $value;
		}

		$ch = curl_init( $url );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HTTPHEADER     => $header_lines,
				CURLOPT_TIMEOUT        => $this->timeout,
				CURLOPT_POSTFIELDS     => null === $body ? null : json_encode( $body ),
			)
		);

		$text = curl_exec( $ch );
		if ( false === $text ) {
			$error = curl_error( $ch );
			curl_close( $ch );
			throw new PayGateway_Api_Exception( 'Transport error: ' . $error, 0 );
		}
		$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		curl_close( $ch );

		return array( $status, $text );
	}
}

class PayGateway_Api_Exception extends Exception {}
