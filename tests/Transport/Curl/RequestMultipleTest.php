<?php

namespace WpOrg\Requests\Tests\Transport\Curl;

use WpOrg\Requests\Exception\Transport\Curl as CurlException;
use WpOrg\Requests\Hooks;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;
use WpOrg\Requests\Tests\TestCase;
use WpOrg\Requests\Transport\Curl;

/**
 * @covers \WpOrg\Requests\Transport\Curl::request_multiple
 * @covers \WpOrg\Requests\Transport\Curl::will_follow_redirect
 */
final class RequestMultipleTest extends TestCase {

	/**
	 * Optional override for the curl_multi_exec() stub in isolated tests.
	 *
	 * @var int|false|callable|null
	 */
	public static $mock_multi_exec = null;

	/**
	 * Handles passed to curl_multi_remove_handle() in isolated tests.
	 *
	 * @var array
	 */
	public static $removed_handles = [];

	/**
	 * Handles passed to curl_close() in isolated tests.
	 *
	 * @var array
	 */
	public static $closed_handles = [];

	/**
	 * Skip when the cURL transport is unavailable.
	 *
	 * @return void
	 */
	public function set_up() {
		$this->skipWhenTransportNotAvailable(Curl::class);
	}

	/**
	 * Reset the mock override after each test.
	 *
	 * @return void
	 */
	public function tear_down() {
		self::$mock_multi_exec = null;
		self::$removed_handles = [];
		self::$closed_handles  = [];
	}

	/**
	 * Redirected responses are deferred until non-redirect transfers have completed.
	 *
	 * @return void
	 */
	public function testDefersRedirectUntilOtherTransfersComplete() {
		$completed = [];
		$requests  = [
			'redirect' => [
				'url' => $this->httpbin('/redirect-to?url=' . rawurlencode($this->httpbin('/get'))),
			],
			'normal'   => [
				'url' => $this->httpbin('/get'),
			],
		];

		$responses = Requests::request_multiple(
			$requests,
			[
				'transport' => Curl::class,
				'complete'  => static function ($response, $key) use (&$completed) {
					$completed[$key] = $response;
				},
			]
		);

		$this->assertSame(['normal', 'redirect'], array_keys($responses));
		$this->assertSame($completed, $responses);
		$this->assertSame(200, $responses['normal']->status_code);
		$this->assertSame(200, $responses['redirect']->status_code);
		$this->assertSame(1, $responses['redirect']->redirects);
	}

	/**
	 * When curl_multi_exec() returns an error, stop and report a CurlException for each unfinished transfer.
	 *
	 * @preserveGlobalState disabled
	 * @runInSeparateProcess
	 *
	 * @return void
	 */
	public function testStopsOnCurlMultiExecError() {
		require_once dirname(dirname(__DIR__)) . '/Fixtures/curl-multi-exec-mock.php';
		self::$mock_multi_exec = CURLM_INTERNAL_ERROR;

		$tmpfile               = tempnam(sys_get_temp_dir(), 'RLT');
		$parse_errors          = [];
		$complete_keys         = [];
		$handles               = [];
		$removed_before_return = [];
		$closed_before_return  = [];

		$hooks = new Hooks();
		$hooks->register(
			'curl.before_multi_add',
			static function (&$handle) use (&$handles) {
				$handles[] = $handle;
			}
		);
		$hooks->register(
			'curl.after_multi_exec',
			static function () use (&$removed_before_return, &$closed_before_return) {
				$removed_before_return = RequestMultipleTest::$removed_handles;
				$closed_before_return  = RequestMultipleTest::$closed_handles;
			}
		);
		$hooks->register(
			'transport.internal.parse_error',
			static function (&$response, $request) use (&$parse_errors) {
				$parse_errors[] = $request['url'];
				if ($request['url'] === 'http://example.invalid/recovered') {
					$response = "HTTP/1.1 200 OK\r\nContent-Length: 9\r\n\r\nrecovered";
				}
			}
		);

		$requests = [
			'first'     => [
				'url'     => 'http://example.invalid/first',
				'options' => [
					'filename' => $tmpfile,
				],
			],
			'second'    => [
				'url' => 'http://example.invalid/second',
			],
			'recovered' => [
				'url' => 'http://example.invalid/recovered',
			],
		];

		try {
			$responses = Requests::request_multiple(
				$requests,
				[
					'transport' => Curl::class,
					'hooks'     => $hooks,
					'complete'  => static function ($response, $key) use (&$complete_keys) {
						$complete_keys[] = $key;
					},
				]
			);
		} finally {
			if (file_exists($tmpfile)) {
				unlink($tmpfile);
			}
		}

		$expected_reason = curl_multi_strerror(CURLM_INTERNAL_ERROR);

		foreach (['first', 'second'] as $key) {
			$this->assertInstanceOf(CurlException::class, $responses[$key]);
			$this->assertSame(CurlException::MULTI, $responses[$key]->getType());
			$this->assertSame(CURLM_INTERNAL_ERROR, $responses[$key]->getCode());
			$this->assertSame($expected_reason, $responses[$key]->getReason());
		}

		$this->assertNotSame($responses['first'], $responses['second'], 'Each unfinished transfer should get its own exception instance.');

		$this->assertInstanceOf(Response::class, $responses['recovered']);
		$this->assertSame(200, $responses['recovered']->status_code);
		$this->assertSame('recovered', $responses['recovered']->body);

		$this->assertSame(
			[
				'http://example.invalid/first',
				'http://example.invalid/second',
				'http://example.invalid/recovered',
			],
			$parse_errors
		);
		$this->assertSame(['first', 'second', 'recovered'], $complete_keys, 'Each request should trigger multiple.request.complete once.');

		$this->assertCount(3, $handles);
		$this->assertSame($handles, $removed_before_return, 'Unfinished cURL easy handles should be removed from the multi handle.');

		/*
		 * Check recorded curl_close() calls rather than is_resource(): on PHP 5.6 and 7.0,
		 * curl_close() is a no-op while a resource's refcount is greater than 2 (such as
		 * while $handles holds a copy). On PHP 8.0+, handles are objects, not resources.
		 */
		if (PHP_VERSION_ID < 80000) {
			$this->assertSame($handles, $closed_before_return, 'Unfinished cURL easy handles should be closed.');
		} else {
			$this->assertSame([], $closed_before_return, 'curl_close() should not be called on PHP 8.0+.');
		}
	}

	/**
	 * When curl_multi_exec() returns false (as on PHP < 8.0 for an invalid handle),
	 * report CURLM_BAD_HANDLE instead of coercing false to CURLM_OK ("No error").
	 *
	 * @preserveGlobalState disabled
	 * @runInSeparateProcess
	 *
	 * @return void
	 */
	public function testHandlesFalseFromCurlMultiExec() {
		require_once dirname(dirname(__DIR__)) . '/Fixtures/curl-multi-exec-mock.php';
		self::$mock_multi_exec = false;

		$responses = Requests::request_multiple(
			[
				'only' => [
					'url' => 'http://example.invalid/only',
				],
			],
			[
				'transport' => Curl::class,
			]
		);

		$this->assertInstanceOf(CurlException::class, $responses['only']);
		$this->assertSame(CurlException::MULTI, $responses['only']->getType());
		$this->assertSame(CURLM_BAD_HANDLE, $responses['only']->getCode());
		$this->assertSame(curl_multi_strerror(CURLM_BAD_HANDLE), $responses['only']->getReason());
	}

	/**
	 * A curl_multi_exec() error must not overwrite already-completed (including null)
	 * or already-deferred redirect responses.
	 *
	 * @preserveGlobalState disabled
	 * @runInSeparateProcess
	 *
	 * @return void
	 */
	public function testPreservesCompletedAndDeferredResponsesOnCurlMultiExecError() {
		$redirect_url = $this->httpbin('/redirect-to?url=' . rawurlencode($this->httpbin('/get')));
		$nulled_url   = $this->httpbin('/get');

		// A listening socket that never accepts or writes keeps the "pending" request in flight.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors -- Skip gracefully if binding fails.
		$silent_server = @stream_socket_server('tcp://127.0.0.1:0');
		if ($silent_server === false) {
			$this->markTestSkipped('Could not bind a local socket.');
		}

		$pending_url = 'http://' . stream_socket_get_name($silent_server, false) . '/';

		require_once dirname(dirname(__DIR__)) . '/Fixtures/curl-multi-exec-mock.php';

		$finished_count        = 0;
		$complete_keys         = [];
		self::$mock_multi_exec = static function ($multi_handle, &$still_running) use (&$finished_count) {
			if ($finished_count >= 2) {
				return CURLM_INTERNAL_ERROR;
			}

			return \curl_multi_exec($multi_handle, $still_running);
		};

		$hooks = new Hooks();
		$hooks->register(
			'curl.after_request',
			static function () use (&$finished_count) {
				++$finished_count;
			}
		);
		$hooks->register(
			'transport.internal.parse_response',
			static function (&$response, $request) use ($nulled_url) {
				if ($request['url'] === $nulled_url) {
					$response = null;
				}
			},
			10
		);

		try {
			$responses = Requests::request_multiple(
				[
					'redirect' => ['url' => $redirect_url],
					'nulled'   => ['url' => $nulled_url],
					'pending'  => ['url' => $pending_url],
				],
				[
					'transport' => Curl::class,
					'hooks'     => $hooks,
					'timeout'   => 5,
					'complete'  => static function ($response, $key) use (&$complete_keys) {
						$complete_keys[] = $key;
					},
				]
			);
		} finally {
			fclose($silent_server);
		}

		$this->assertArrayHasKey('nulled', $responses);
		$this->assertNull($responses['nulled']);

		$this->assertInstanceOf(CurlException::class, $responses['pending']);
		$this->assertSame(CurlException::MULTI, $responses['pending']->getType());
		$this->assertSame(CURLM_INTERNAL_ERROR, $responses['pending']->getCode());

		$this->assertInstanceOf(Response::class, $responses['redirect']);
		$this->assertSame(200, $responses['redirect']->status_code);
		$this->assertSame(1, $responses['redirect']->redirects);

		$this->assertSame(['nulled', 'pending', 'redirect'], $complete_keys);
		$this->assertCount(3, self::$removed_handles, 'Each handle should be removed from the multi handle once.');
	}
}
