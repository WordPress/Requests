<?php

namespace WpOrg\Requests\Tests\Transport\Curl;

use WpOrg\Requests\Exception;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;
use WpOrg\Requests\Tests\Transport\BaseTestCase;
use WpOrg\Requests\Transport\Curl;

final class CurlTest extends BaseTestCase {
	protected $transport = Curl::class;

	public function testBadIP() {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('t resolve host');
		parent::testBadIP();
	}

	public function testExpiredHTTPS() {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('certificate has expired');
		parent::testExpiredHTTPS();
	}

	public function testRevokedHTTPS() {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('certificate has been revoked');
		parent::testRevokedHTTPS();
	}

	/**
	 * Test that SSL fails with a bad certificate
	 */
	public function testBadDomain() {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('certificate subject name');
		parent::testBadDomain();
	}

	/**
	 * @small
	 * @requires PHP 7.0.0
	 */
	public function testDoesntOverwriteExpectHeaderIfManuallySet() {
		$headers = [
			'Expect' => 'foo',
		];
		$request = Requests::post($this->httpbin('/post'), $headers, [], $this->getOptions());

		$result = json_decode($request->body, true);

		$this->assertSame($headers['Expect'], $result['headers']['Expect']);
	}

	/**
	 * @small
	 */
	public function testDoesntSetExpectHeaderIfBodyExactly1MbButProtocolIsnt11() {
		$options = [
			'protocol_version' => 1.0,
		];
		$request = Requests::post($this->httpbin('/post'), [], str_repeat('x', 1048576), $this->getOptions($options));

		$result = json_decode($request->body, true);

		$this->assertFalse(isset($result['headers']['Expect']));
	}

	/**
	 * @small
	 */
	public function testSetsEmptyExpectHeaderWithDefaultSettings() {
		$request = Requests::post($this->httpbin('/post'), [], [], $this->getOptions());

		$result = json_decode($request->body, true);

		$this->assertFalse(isset($result['headers']['Expect']));
	}

	/**
	 * @small
	 */
	public function testSetsEmptyExpectHeaderIfBodyIsANestedArrayLessThan1Mb() {
		$data    = [
			str_repeat('x', 148576),
			[
				str_repeat('x', 548576),
			],
		];
		$request = Requests::post($this->httpbin('/post'), [], $data, $this->getOptions());

		$result = json_decode($request->body, true);

		$this->assertFalse(isset($result['headers']['Expect']));
	}

	public function testSetsExpectHeaderIfBodyIsExactlyA1MbString() {
		$request = Requests::post($this->httpbin('/post'), [], str_repeat('x', 1048576), $this->getOptions());

		$result = json_decode($request->body, true);

		$this->assertSame('100-Continue', $result['headers']['Expect']);
	}

	public function testSetsExpectHeaderIfBodyIsANestedArrayGreaterThan1Mb() {
		$data    = [
			str_repeat('x', 148576),
			[
				str_repeat('x', 548576),
				[
					str_repeat('x', 648576),
				],
			],
		];
		$request = Requests::post($this->httpbin('/post'), [], $data, $this->getOptions());

		$result = json_decode($request->body, true);

		$this->assertSame('100-Continue', $result['headers']['Expect']);
	}

	public function testSetsExpectHeaderIfBodyExactly1Mb() {
		$request = Requests::post($this->httpbin('/post'), [], str_repeat('x', 1048576), $this->getOptions());

		$result = json_decode($request->body, true);

		$this->assertSame('100-Continue', $result['headers']['Expect']);
	}

	/**
	 * @small
	 */
	public function testSetsEmptyExpectHeaderIfBodySmallerThan1Mb() {
		$request = Requests::post($this->httpbin('/post'), [], str_repeat('x', 1048575), $this->getOptions());

		$result = json_decode($request->body, true);

		$this->assertFalse(isset($result['headers']['Expect']));
	}

	/**
	 * Waiting for the transfers of a batch must not keep a CPU core busy.
	 *
	 * @covers \WpOrg\Requests\Transport\Curl::request_multiple
	 *
	 * @dataProvider dataMultipleDoesNotBusyWait
	 *
	 * @param array $urls     URLs to request, keyed by request ID. Paths are requested from the test server.
	 * @param array $expected Expected result per request ID: a status code, or `false` for a failed request.
	 *
	 * @return void
	 */
	public function testMultipleDoesNotBusyWait($urls, $expected) {
		if (!function_exists('getrusage')) {
			$this->markTestSkipped('getrusage() is not available.');
		}

		$requests = [];
		foreach ($urls as $id => $url) {
			$requests[$id] = [
				'url' => $url[0] === '/' ? $this->httpbin($url) : $url,
			];
		}

		$start_time  = microtime(true);
		$start_usage = getrusage();
		$responses   = Requests::request_multiple($requests, $this->getOptions(['timeout' => 10]));
		$end_usage   = getrusage();
		$wall_time   = microtime(true) - $start_time;
		$cpu_time    = $this->getCpuTime($end_usage) - $this->getCpuTime($start_usage);

		foreach ($expected as $id => $status_code) {
			$this->assertArrayHasKey($id, $responses, "Response for request {$id} is missing.");
			if ($status_code === false) {
				$this->assertInstanceOf(Exception::class, $responses[$id], "Request {$id} should fail.");
			} else {
				$this->assertInstanceOf(Response::class, $responses[$id], "Request {$id} should succeed.");
				$this->assertSame($status_code, $responses[$id]->status_code, "Unexpected status code for request {$id}.");
			}
		}

		/*
		 * A busy loop uses about as much CPU time as the batch takes, waiting for activity
		 * uses next to none, so half of the wall time clearly separates the two.
		 */
		$this->assertLessThan(
			$wall_time / 2,
			$cpu_time,
			sprintf('The batch used %.2f s of CPU time in %.2f s.', $cpu_time, $wall_time)
		);
	}

	/**
	 * Data provider.
	 *
	 * @return array
	 */
	public static function dataMultipleDoesNotBusyWait() {
		return [
			'slow requests' => [
				'urls'     => [
					'first'  => '/delay/1',
					'second' => '/delay/1',
				],
				'expected' => [
					'first'  => 200,
					'second' => 200,
				],
			],
			// The connection to port 1 is refused immediately, the other transfer is still active.
			'refused connection next to slow request' => [
				'urls'     => [
					'refused' => 'http://127.0.0.1:1/',
					'slow'    => '/delay/2',
				],
				'expected' => [
					'refused' => false,
					'slow'    => 200,
				],
			],
		];
	}

	/**
	 * Get the CPU time used by the process.
	 *
	 * @param array $usage Resource usage, as returned by getrusage().
	 * @return float CPU time in seconds.
	 */
	private function getCpuTime($usage) {
		return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6
			+ $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
	}
}
