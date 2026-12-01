<?php

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Response;
use GuzzleRetry\GuzzleRetryMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

require_once __DIR__ . '/../vendor/autoload.php';

/** @covers PageviewsRequestLimiter */
class PageviewsRequestLimiterTest extends TestCase {

	public function testLimitsApplyAcrossBatchesAndRetries(): void {
		$active = [];
		$starts = [];
		$attempts = [];
		$peakConcurrency = 0;
		$handler = static function ( RequestInterface $request ) use (
			&$active, &$starts, &$attempts, &$peakConcurrency
		): Promise {
			$path = $request->getUri()->getPath();
			$attempts[$path] = ( $attempts[$path] ?? 0 ) + 1;
			$started = hrtime( true );
			$starts[] = $started;
			$response = $path === '/retry' && $attempts[$path] === 1
				? new Response( 429, [ 'Retry-After' => '0' ] )
				: new Response( 200 );
			$promise = new Promise();
			$duration = $path === '/next-batch' ? 0 : 1_000_000_000;
			$active[] = [ $started + $duration, $promise, $response ];
			$peakConcurrency = max( $peakConcurrency, count( $active ) );
			return $promise;
		};
		$pump = static function () use ( &$active ): void {
			foreach ( $active as $index => [ $finishAt, $promise, $response ] ) {
				if ( hrtime( true ) >= $finishAt ) {
					unset( $active[$index] );
					$promise->resolve( $response );
				}
			}
			Utils::queue()->run();
		};
		$stack = HandlerStack::create( $handler );
		$stack->push( GuzzleRetryMiddleware::factory() );
		$stack->push( new PageviewsRequestLimiter( $pump ) );
		$client = new Client( [ 'handler' => $stack, 'base_uri' => 'https://example.invalid' ] );

		$firstBatch = [];
		foreach ( [ 'retry', 'first', 'second', 'third', 'fourth' ] as $path ) {
			$firstBatch[] = $client->getAsync( $path );
		}
		foreach ( Utils::unwrap( $firstBatch ) as $response ) {
			$this->assertSame( 200, $response->getStatusCode() );
		}
		$this->assertSame( 200, $client->getAsync( 'next-batch' )->wait()->getStatusCode() );
		$this->assertSame( 200, $client->getAsync( 'last-batch' )->wait()->getStatusCode() );

		$this->assertSame( 2, $attempts['/retry'] );
		$this->assertSame( 3, $peakConcurrency );
		$this->assertCount( 8, $starts );
		$this->assertGreaterThanOrEqual( 260_000_000, $starts[7] - $starts[6] );
		for ( $index = 4; $index < count( $starts ); $index++ ) {
			$this->assertGreaterThan( 1_000_000_000, $starts[$index] - $starts[$index - 4] );
		}
	}

	public function testAuthenticatedRateAndFallback(): void {
		$starts = [];
		$handler = static function ( RequestInterface $request ) use ( &$starts ) {
			$starts[] = hrtime( true );
			$status = match ( $request->getUri()->getPath() ) {
				'/not-found' => 404,
				'/expired' => 401,
				default => 200,
			};
			return Create::promiseFor( new Response( $status ) );
		};
		$stack = HandlerStack::create( $handler );
		$stack->push( new PageviewsRequestLimiter( [ Utils::queue(), 'run' ] ) );
		$client = new Client( [
			'handler' => $stack,
			'base_uri' => 'https://example.invalid',
			'headers' => [ 'Authorization' => 'Bearer fixture-token' ],
			'http_errors' => false,
		] );

		$client->get( 'not-found' );
		for ( $index = 0; $index < 11; $index++ ) {
			$client->get( 'accepted' );
		}
		$client->get( 'expired' );
		$client->get( 'accepted' );
		$client->get( 'accepted' );

		$this->assertCount( 15, $starts );
		$this->assertGreaterThanOrEqual( 260_000_000, $starts[1] - $starts[0] );
		$this->assertGreaterThan( 1_000_000_000, $starts[11] - $starts[1] );
		$this->assertLessThan( 2_600_000_000, $starts[11] - $starts[1] );
		$this->assertGreaterThan( 1_000_000_000, $starts[12] - $starts[2] );
		$this->assertGreaterThanOrEqual( 260_000_000, $starts[13] - $starts[12] );
		$this->assertGreaterThanOrEqual( 260_000_000, $starts[14] - $starts[13] );
	}

	public function testToolforgePacingWithoutAuthentication(): void {
		$repository = new PageviewsRepository( 'en.wikipedia', toolforge: true );
		$client = ( new ReflectionProperty( PageviewsRepository::class, 'client' ) )->getValue( $repository );
		$starts = [];
		$authorization = [];
		$handler = static function ( RequestInterface $request ) use ( &$starts, &$authorization ) {
			$starts[] = hrtime( true );
			$authorization[] = $request->getHeaderLine( 'Authorization' );
			return Create::promiseFor( new Response( 200 ) );
		};
		$client->getConfig( 'handler' )->setHandler( $handler );
		for ( $index = 0; $index < 11; $index++ ) {
			$repository->get( 'Fixture', '2026110100', '2026113000' )->wait();
		}

		$this->assertSame( array_fill( 0, 11, '' ), $authorization );
		$this->assertGreaterThan( 1_000_000_000, $starts[10] - $starts[0] );
		$this->assertLessThan( 2_600_000_000, $starts[10] - $starts[0] );
	}
}
