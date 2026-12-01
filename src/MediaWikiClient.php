<?php

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleRetry\GuzzleRetryMiddleware;
use Psr\Http\Message\ResponseInterface;

/** HTTP client for the MediaWiki Action API operations used by the bot. */
class MediaWikiClient {

	private Client $client;

	public function __construct( private string $apiUrl, ?callable $handler = null ) {
		$stack = HandlerStack::create( $handler );
		$stack->push( GuzzleRetryMiddleware::factory( [
			'max_retry_attempts' => 5,
			'default_retry_multiplier' => 1.0,
			'retry_on_timeout' => true,
			'should_retry_callback' => self::shouldRetry( ... ),
		] ) );
		$this->client = new Client( [
			'handler' => $stack,
			'cookies' => true,
			'allow_redirects' => false,
			'headers' => [ 'User-Agent' => 'PopularPagesBot (https://wikitech.wikimedia.org/wiki/Tool:Popular_Pages)' ],
		] );
	}

	public function login( string $username, string $password ): void {
		$tokenResponse = $this->send( 'query', [ 'meta' => 'tokens', 'type' => 'login' ], 'get', false );
		$token = $tokenResponse['query']['tokens']['logintoken'] ?? '';
		if ( $token === '' ) {
			throw new RuntimeException( 'MediaWiki did not return a login token.' );
		}

		$response = $this->send( 'login', [
			'lgname' => $username,
			'lgpassword' => $password,
			'lgtoken' => $token,
		], 'post', false );
		$result = $response['login']['result'] ?? 'Unknown';
		if ( $result !== 'Success' ) {
			throw new RuntimeException( 'MediaWiki login failed: ' . ( $response['login']['reason'] ?? $result ) );
		}
	}

	public function getEditToken(): string {
		$response = $this->request( 'query', [ 'meta' => 'tokens', 'type' => 'csrf' ] );
		$token = $response['query']['tokens']['csrftoken'] ?? '';
		if ( $token === '' ) {
			throw new RuntimeException( 'MediaWiki did not return a CSRF token.' );
		}
		return $token;
	}

	public function request(
		string $action, array $params, string $method = 'get', bool $async = false
	): array|PromiseInterface {
		$params['assert'] = 'user';
		return $this->send( $action, $params, $method, $async );
	}

	private function send( string $action, array $params, string $method, bool $async ): array|PromiseInterface {
		$params += [ 'action' => $action, 'formatversion' => 2 ];
		$params['format'] = 'json';
		$encoding = $method === 'get' ? 'query' : 'form_params';
		$method = $method === 'get' ? 'GET' : 'POST';
		$options = [ $encoding => $params ];

		if ( $async ) {
			return $this->client->requestAsync( $method, $this->apiUrl, $options )->then( self::decode( ... ) );
		}
		return self::decode( $this->client->request( $method, $this->apiUrl, $options ) );
	}

	private static function decode( ResponseInterface $response ): array {
		$result = json_decode( (string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR );
		if ( !is_array( $result ) ) {
			throw new RuntimeException( 'Unexpected response from the MediaWiki Action API.' );
		}
		if ( isset( $result['error'] ) ) {
			$code = $result['error']['code'] ?? 'unknown';
			$info = $result['error']['info'] ?? '';
			throw new RuntimeException( "MediaWiki API error ($code): $info" );
		}
		return $result;
	}

	private static function shouldRetry( array $options, ?ResponseInterface $response ): bool {
		if ( $response === null || $response->getStatusCode() >= 500 || $response->getStatusCode() === 429 ) {
			return true;
		}
		$errors = $response->getHeader( 'MediaWiki-API-Error' );
		$transientErrors = [ 'ratelimited', 'maxlag', 'readonly', 'internal_api_error_DBQueryError' ];
		if ( $errors && ( $response->hasHeader( 'Retry-After' ) || array_intersect( $errors, $transientErrors ) ) ) {
			return true;
		}
		if ( in_array( 'failed-save', $errors, true ) ) {
			$result = json_decode( (string)$response->getBody(), true );
			return str_contains( $result['error']['info'] ?? '', 'anti-abuse measure' );
		}
		return false;
	}
}
