<?php

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../vendor/autoload.php';

#[CoversClass( MediaWikiClient::class )]
class MediaWikiClientTest extends TestCase {

	public function testBotLoginAndEditShareTheSession(): void {
		$requests = [];
		$mock = new MockHandler( [
			new Response( 200, [ 'Set-Cookie' => 'session=before-login; Path=/' ],
				'{"query":{"tokens":{"logintoken":"login-token"}}}' ),
			new Response( 200, [ 'Set-Cookie' => 'session=logged-in; Path=/' ], '{"login":{"result":"Success"}}' ),
			new Response( 200, [], '{"query":{"tokens":{"csrftoken":"edit-token"}}}' ),
			new Response( 200, [], '{"edit":{"result":"Success"}}' ),
		] );
		$client = new MediaWikiClient( 'https://example.org/w/api.php',
			static function ( $request, $options ) use ( $mock, &$requests ) {
				$requests[] = $request;
				return $mock( $request, $options );
			}
		);

		$client->login( 'Example@PopularPages', 'example-password' );
		$result = $client->request( 'edit', [
			'title' => 'Example page', 'text' => 'Report text', 'bot' => true, 'token' => $client->getEditToken(),
		], 'post' );

		$this->assertSame( [ 'edit' => [ 'result' => 'Success' ] ], $result );
		$this->assertCount( 4, $requests );
		parse_str( $requests[0]->getUri()->getQuery(), $loginTokenQuery );
		$this->assertSame( 'login', $loginTokenQuery['type'] );
		$this->assertArrayNotHasKey( 'assert', $loginTokenQuery );
		$this->assertSame( 'POST', $requests[1]->getMethod() );
		$this->assertSame( '', $requests[1]->getUri()->getQuery() );
		$this->assertSame( 'session=before-login', $requests[1]->getHeaderLine( 'Cookie' ) );
		parse_str( (string)$requests[1]->getBody(), $loginForm );
		$this->assertSame( 'Example@PopularPages', $loginForm['lgname'] );
		$this->assertSame( 'example-password', $loginForm['lgpassword'] );
		$this->assertSame( 'login-token', $loginForm['lgtoken'] );
		parse_str( $requests[2]->getUri()->getQuery(), $editTokenQuery );
		$this->assertSame( 'csrf', $editTokenQuery['type'] );
		$this->assertSame( 'session=logged-in', $requests[3]->getHeaderLine( 'Cookie' ) );
		parse_str( (string)$requests[3]->getBody(), $editForm );
		$this->assertSame( 'edit-token', $editForm['token'] );
		$this->assertSame( 'Report text', $editForm['text'] );
		$this->assertSame( '1', $editForm['bot'] );
		$this->assertSame( 'user', $editForm['assert'] );
		$this->assertSame( '2', $editForm['formatversion'] );
	}

	public function testAsyncReadRetriesTransientApiErrors(): void {
		$mock = new MockHandler( [
			new Response( 200, [ 'MediaWiki-API-Error' => 'maxlag', 'Retry-After' => '0' ],
				'{"error":{"code":"maxlag"}}' ),
			new Response( 200, [], '{"parse":{"wikitext":"Example"}}' ),
		] );
		$client = new MediaWikiClient( 'https://example.org/w/api.php', $mock );

		$result = $client->request( 'parse', [ 'page' => 'Example', 'prop' => 'wikitext' ], 'get', true );

		$this->assertSame( [ 'parse' => [ 'wikitext' => 'Example' ] ], $result->wait() );
		$this->assertCount( 0, $mock );
	}

	public function testFailedBotLoginThrows(): void {
		$mock = new MockHandler( [
			new Response( 200, [], '{"query":{"tokens":{"logintoken":"login-token"}}}' ),
			new Response( 200, [], '{"login":{"result":"Failed","reason":"Incorrect password."}}' ),
		] );
		$client = new MediaWikiClient( 'https://example.org/w/api.php', $mock );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'MediaWiki login failed: Incorrect password.' );
		$client->login( 'Example@PopularPages', 'example-password' );
	}
}
