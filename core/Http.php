<?php
/*
 * SCPT Link Server - turns the real PHP request into Api::handle() arguments and sends the answer. Shared by the standalone
 * entry point; the WordPress plugin does the same through WP_REST_Request.
 */

namespace ScptLink;

final class Http {

	const MAX_BODY = 131072;

	private function __construct() {
	}

	/** Address of the caller; the proxy header is trusted only when the settings name one */
	public static function clientIp(array $server, $proxyHeader) {
		if ($proxyHeader !== '') {
			$key = 'HTTP_' . strtoupper(str_replace('-', '_', $proxyHeader));
			if (!empty($server[$key])) {
				// the last one is what the proxy itself saw; those before it are written by the caller, who can invent them
				$all = explode(',', $server[$key]);
				$last = trim(end($all));
				if (filter_var($last, FILTER_VALIDATE_IP)) {
					return $last;
				}
			}
		}
		return isset($server['REMOTE_ADDR']) ? $server['REMOTE_ADDR'] : '0.0.0.0';
	}

	/** @return array lower-case header name => value */
	public static function headers(array $server) {
		$headers = array();
		foreach ($server as $k => $v) {
			if (strpos($k, 'HTTP_') === 0) {
				$headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
			}
		}
		return $headers;
	}

	/** Reads the body of this request, at most a little more than what is accepted */
	public static function read() {
		return self::body((string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1));
	}

	/** JSON object body, or an empty array when there is none or it is not an object */
	public static function body($raw) {
		if ($raw === '' || strlen($raw) > self::MAX_BODY) {
			return array();
		}
		$data = json_decode($raw, true);
		return is_array($data) ? $data : array();
	}

	public static function send($status, array $body) {
		http_response_code($status);
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Content-Type-Options: nosniff');
		header('Connection: close'); // on a simple Apache a connection kept open takes the place of a visitor
		if ($status === 429 || $status === 503) {
			header('Retry-After: ' . ($status === 503 ? Front::BUSY_RETRY : 30));
		}
		echo json_encode($body);
	}
}
