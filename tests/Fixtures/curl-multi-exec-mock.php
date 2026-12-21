<?php
/**
 * Namespace-scoped stubs for cURL functions used by RequestMultipleTest.
 *
 * Only require this file from tests running with `@runInSeparateProcess` and
 * `@preserveGlobalState disabled` so it cannot affect other tests.
 */

namespace WpOrg\Requests\Transport;

use WpOrg\Requests\Tests\Transport\Curl\RequestMultipleTest;

/**
 * Stub curl_multi_exec() within the WpOrg\Requests\Transport namespace.
 *
 * @param resource|\CurlMultiHandle $multi_handle  cURL multi handle.
 * @param int                       $still_running Number of still-running handles.
 * @return int|false
 */
function curl_multi_exec($multi_handle, &$still_running) {
	$mock = RequestMultipleTest::$mock_multi_exec;
	if ($mock !== null) {
		if (is_callable($mock)) {
			return $mock($multi_handle, $still_running);
		}

		return $mock;
	}

	return \curl_multi_exec($multi_handle, $still_running);
}

/**
 * Record curl_multi_remove_handle() calls within the WpOrg\Requests\Transport namespace.
 *
 * @param resource|\CurlMultiHandle $multi_handle cURL multi handle.
 * @param resource|\CurlHandle      $handle       cURL easy handle.
 * @return int|false
 */
function curl_multi_remove_handle($multi_handle, $handle) {
	RequestMultipleTest::$removed_handles[] = $handle;

	return \curl_multi_remove_handle($multi_handle, $handle);
}

/**
 * Record curl_close() calls within the WpOrg\Requests\Transport namespace.
 *
 * @param resource|\CurlHandle $handle cURL easy handle.
 * @return void
 */
function curl_close($handle) {
	RequestMultipleTest::$closed_handles[] = $handle;

	// phpcs:ignore PHPCompatibility.FunctionUse.RemovedFunctions.curl_closeDeprecated,Generic.PHP.DeprecatedFunctions.Deprecated
	\curl_close($handle);
}
