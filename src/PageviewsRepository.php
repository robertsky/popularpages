<?php
declare( strict_types=1 );

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Response;
use GuzzleRetry\GuzzleRetryMiddleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__ . '/PageviewsRequestLimiter.php';

/**
 * A PageviewsRepository handles interaction with the Wikimedia Pageviews API.
 * Much of this code was borrowed from wikimedia/eventmetrics, licensed under GPL-3.0-or-later.
 * The retry middleware handles 429 and 503 responses using Retry-After or an increasing delay.
 */
class PageviewsRepository {
	private const REQUEST_TIMEOUT = 3;
	private const CONNECT_TIMEOUT = 3;
	private const DEFAULT_USER_AGENT = 'PopularPagesBot (https://wikitech.wikimedia.org/wiki/Tool:Popular_Pages)';

	/** @var string Base URL for the REST endpoint. */
	protected string $endpointUrl = 'https://wikimedia.org/api/rest_v1/metrics/pageviews/per-article';

	/** @var string The domain of the project. */
	protected string $domain;

	/** @var Client The GuzzleHttp client. */
	private Client $client;

	private string $accessToken;

	/**
	 * @param string $domain
	 * @param bool $reportErrors Whether to print API failures to stderr
	 * @param string|null $userAgent Custom User-Agent with operator contact information
	 * @param string|null $accessToken Wikimedia OAuth 2.0 access token for Pageviews requests
	 * @param bool $toolforge Whether the bot sends requests from Toolforge
	 */
	public function __construct(
		string $domain,
		private bool $reportErrors = false,
		?string $userAgent = null,
		#[SensitiveParameter] ?string $accessToken = null,
		bool $toolforge = false
	) {
		$this->domain = $domain;
		$this->accessToken = trim( $accessToken ?? '' );
		$transport = function_exists( 'curl_multi_exec' )
			? new CurlMultiHandler( [ 'select_timeout' => 0.01 ] )
			: null;
		$stack = HandlerStack::create( $transport );
		$stack->push( GuzzleRetryMiddleware::factory() );
		if ( !$toolforge ) {
			$pump = $transport ? [ $transport, 'tick' ] : [ Utils::queue(), 'run' ];
			// The inner limiter sees each HTTP attempt made by the retry middleware.
			$stack->push( new PageviewsRequestLimiter( $pump ) );
		}

		/**
		 * Listen for retry events and log them.
		 * @param int $attemptNumber
		 * @param float $delay
		 * @param RequestInterface $request
		 * @param array $options
		 * @param ResponseInterface|null $response
		 */
		$retryNotifier = function (
			int $attemptNumber,
			float $delay,
			RequestInterface $request,
			array $options,
			?ResponseInterface $response
		): void {
			$msg = sprintf(
				"Attempt #%s to retry request to %s. Server responded with %s. Waiting %s seconds.",
				$attemptNumber,
				$request->getUri()->getPath(),
				$response ? $response->getStatusCode() : 'no response',
				number_format( $delay, 2 )
			);
			wfLogToFile( $msg, $this->domain );
		};

		$this->client = new Client( [
			'headers' => [ 'User-Agent' => $userAgent ?? self::DEFAULT_USER_AGENT ],
			'timeout' => self::REQUEST_TIMEOUT,
			'connect_timeout' => self::CONNECT_TIMEOUT,
			'handler' => $stack,
			'retry_on_timeout' => true,
			'on_retry_callback' => $retryNotifier,
		] );
	}

	/**
	 * Get the combined pageviews of the given articles.
	 * @param string[][] $batch Keys are target name, values are arrays of target + redirects.
	 * @param string $start
	 * @param string $end
	 * @return array
	 */
	public function getPageviews( array $batch, string $start, string $end ): array {
		$targetTitles = array_keys( $batch );

		// Set up pageviews array with zero values.
		$pageviews = [];
		foreach ( $targetTitles as $targetPage ) {
			$pageviews[$targetPage] = 0;
		}

		// All page titles to be processed with this batch.
		$titles = array_unique( array_merge( ...array_values( $batch ) ) );

		// Queue promises.
		$promises = [];
		foreach ( $titles as $index => $title ) {
			$promises[$index] = $this->get( $title, $start, $end );
		}

		// Wait for the batch and keep failures available for dry-run diagnostics.
		$responses = Utils::settle( $promises )->wait();

		foreach ( $responses as $index => $response ) {
			$title = $titles[$index];
			if ( $response['state'] !== 'fulfilled' ) {
				$reason = $response['reason'];
				$this->reportError(
					$title, $start, $end,
					$reason instanceof Throwable ? $reason->getMessage() : 'The request was rejected.'
				);
				continue;
			}

			/** @var Response $value */
			$value = $response['value'];
			$result = json_decode( $value->getBody()->getContents(), true );
			if ( json_last_error() !== JSON_ERROR_NONE ) {
				$this->reportError( $title, $start, $end, 'Invalid JSON: ' . json_last_error_msg() );
				continue;
			}
			if ( empty( $result['items'] ) || !is_array( $result['items'] ) ) {
				$this->reportError( $title, $start, $end, 'The response contained no pageview items.' );
				continue;
			}
			[ $page, $count ] = $this->processResponse( $result );

			foreach ( $targetTitles as $targetPage ) {
				if ( in_array( $page, $batch[$targetPage] ) ) {
					$pageviews[$targetPage] += $count;
					break;
				}
			}
		}

		return $pageviews;
	}

	/**
	 * Given a MediaWiki article and a date range, requests its monthly pageviews.
	 * @param string $article Page title to URL-encode.
	 * @param string $start
	 * @param string $end
	 * @return PromiseInterface
	 */
	public function get( string $article, string $start, string $end ): PromiseInterface {
		$url = $this->getUrl( $article, $start, $end );
		$options = [];
		if ( $this->accessToken !== '' && str_starts_with( $url, 'https://wikimedia.org/' ) ) {
			$options = [
				'headers' => [ 'Authorization' => 'Bearer ' . $this->accessToken ],
				'allow_redirects' => false,
			];
		}
		return $this->client->getAsync( $url, $options );
	}

	private function getUrl( string $article, string $start, string $end ): string {
		$article = rawurlencode( $article );
		return "$this->endpointUrl/$this->domain/all-access/user/$article/monthly/$start/$end";
	}

	private function reportError( string $article, string $start, string $end, string $message ): void {
		if ( $this->reportErrors ) {
			$url = $this->getUrl( $article, $start, $end );
			fwrite( STDERR, "Pageviews API error for \"$article\" (GET $url): $message" . PHP_EOL );
		}
	}

	/**
	 * Parse the given Pageviews API response and sum the pageviews.
	 * @param array[][] $response
	 * @return array [Article name, number of pageviews].
	 */
	private function processResponse( array $response ): array {
		$article = null;
		$pageviews = 0;
		foreach ( array_reverse( $response['items'] ) as $item ) {
			$pageviews += (int)$item['views'];
			$article = str_replace( '_', ' ', $item['article'] );
		}

		return [ $article, $pageviews ];
	}
}
