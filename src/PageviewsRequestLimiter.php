<?php
declare( strict_types=1 );

use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** Paces individual HTTP attempts, including retries, for one Pageviews client. */
class PageviewsRequestLimiter {

	private const MAX_IN_FLIGHT = 3;
	private const ANONYMOUS_INTERVAL_NS = 260_000_000;
	private const FAST_INTERVAL_NS = 101_000_000;
	private const POLL_INTERVAL_US = 5000;

	private SplQueue $queued;
	private Closure $pump;
	private int $inFlight = 0;
	private float $lastStart = 0;
	/** @var bool|null Whether the server accepted the token, or null while unconfirmed. */
	private ?bool $authenticated = null;

	/**
	 * @param callable $pump Advances the transport and its promise callbacks
	 * @param bool $toolforge Whether the bot sends requests from Toolforge
	 */
	public function __construct( callable $pump, private bool $toolforge = false ) {
		$this->queued = new SplQueue();
		$this->pump = Closure::fromCallable( $pump );
	}

	public function __invoke( callable $handler ): callable {
		return function ( RequestInterface $request, array $options ) use ( $handler ): PromiseInterface {
			$promise = null;
			$transfer = null;
			$promise = new Promise(
				function () use ( &$promise ): void {
					$this->waitUntilSettled( $promise );
				},
				static function () use ( &$transfer ): void {
					$transfer?->cancel();
				}
			);

			$this->queued->enqueue( function () use ( $handler, $request, $options, $promise, &$transfer ): void {
				if ( $promise->getState() !== PromiseInterface::PENDING ) {
					return;
				}
				$this->inFlight++;
				$finish = function ( bool $fulfilled, mixed $value ) use ( $promise, $request ): void {
					$this->inFlight--;
					if ( $fulfilled && $this->authenticated !== false && $request->hasHeader( 'Authorization' ) ) {
						$this->updateAuthentication( $value );
					}
					if ( $promise->getState() === PromiseInterface::PENDING ) {
						if ( $fulfilled ) {
							$promise->resolve( $value );
						} else {
							$promise->reject( $value );
						}
					}
				};
				try {
					$transfer = $handler( $request, $options );
				} catch ( Throwable $error ) {
					$finish( false, $error );
					return;
				}
				$transfer->then(
					static fn ( $response ) => $finish( true, $response ),
					static fn ( $reason ) => $finish( false, $reason )
				);
			} );
			return $promise;
		};
	}

	private function waitUntilSettled( PromiseInterface $promise ): void {
		while ( $promise->getState() === PromiseInterface::PENDING ) {
			$interval = ( $this->toolforge || $this->authenticated )
				? self::FAST_INTERVAL_NS
				: self::ANONYMOUS_INTERVAL_NS;
			if ( !$this->queued->isEmpty() && $this->inFlight < self::MAX_IN_FLIGHT &&
				hrtime( true ) - $this->lastStart >= $interval
			) {
				$start = $this->queued->dequeue();
				$start();
				// Let cURL start this attempt before opening another slot in the rate limit.
				( $this->pump )();
				$this->lastStart = hrtime( true );
			} else {
				( $this->pump )();
				if ( $promise->getState() === PromiseInterface::PENDING ) {
					usleep( self::POLL_INTERVAL_US );
				}
			}
		}
	}

	private function updateAuthentication( ResponseInterface $response ): void {
		$status = $response->getStatusCode();
		if ( $status >= 200 && $status < 300 ) {
			$this->authenticated = true;
		} elseif ( $status === 401 ) {
			$this->authenticated = false;
		}
	}
}
