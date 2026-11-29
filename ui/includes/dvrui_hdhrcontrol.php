<?php
/*
 * ui/includes/dvrui_hdhrcontrol.php
 *
 * Copyright (c) 2020 Rik Dunphy
 * Copyright (c) 2026 Silicondust USA Inc.
 * Released under the MIT License - see LICENSE
 */

	/*
	 * The HDHomeRun control protocol (TCP 65001 - what libhdhomerun's
	 * hdhomerun_config uses) - "get" only, so nothing on the tuner is changed.
	 * Each request is a GETSET_REQ packet with the variable name; the reply has its
	 * value, or an error (e.g. a variable the model doesn't have).
	 *
	 * dvruiHdhrGet('10.0.0.2', array('/sys/hwmodel', '/sys/features'))
	 *   => array('/sys/hwmodel' => 'HDFX-4DT', '/sys/features' => '...')
	 * A variable that couldn't be read is left out - $errors (optional) gets why:
	 * name => the tuner's error (e.g. "ERROR: unknown getset variable"), 'no reply',
	 * or '' => why it couldn't connect.
	 */
	define('DVRUI_HDHR_CONTROL_PORT', 65001);
	define('DVRUI_HDHR_TYPE_GETSET_REQ', 4);
	define('DVRUI_HDHR_TYPE_GETSET_RPY', 5);
	define('DVRUI_HDHR_TAG_GETSET_NAME', 3);
	define('DVRUI_HDHR_TAG_GETSET_VALUE', 4);
	define('DVRUI_HDHR_TAG_ERROR_MESSAGE', 5);

	function dvruiHdhrGet($host, $names, $timeout = 2, &$errors = null) {
		$values = array();
		$errors = array();
		$host = trim((string)$host, '[]');
		if ($host == '' || count($names) == 0) {
			return $values;
		}
		$target = (strpos($host, ':') !== false) ? '[' . $host . ']' : $host;
		$sock = @fsockopen('tcp://' . $target, DVRUI_HDHR_CONTROL_PORT, $errno, $errstr, $timeout);
		if (!$sock) {
			$errors[''] = 'unable to connect to ' . $target . ':' . DVRUI_HDHR_CONTROL_PORT . ' - ' . $errstr . ' (' . $errno . ')';
			return $values;
		}
		stream_set_timeout($sock, $timeout);
		foreach ($names as $name) {
			$payload = dvruiHdhrTlv(DVRUI_HDHR_TAG_GETSET_NAME, $name . "\0");
			$packet = pack('nn', DVRUI_HDHR_TYPE_GETSET_REQ, strlen($payload)) . $payload;
			if (@fwrite($sock, $packet . pack('V', crc32($packet))) === false) {
				break;
			}
			$reply = dvruiHdhrRead($sock);
			if ($reply === null) {
				$errors[$name] = 'no reply';
				break;	// no reply - the connection is no good for the rest
			}
			if (isset($reply[DVRUI_HDHR_TAG_ERROR_MESSAGE])) {
				$errors[$name] = $reply[DVRUI_HDHR_TAG_ERROR_MESSAGE];
			} elseif (isset($reply[DVRUI_HDHR_TAG_GETSET_VALUE])) {
				$values[$name] = $reply[DVRUI_HDHR_TAG_GETSET_VALUE];
			}
		}
		fclose($sock);
		return $values;
	}

	// a tag, its length (one byte, or two over 127) and the value
	function dvruiHdhrTlv($tag, $value) {
		$len = strlen($value);
		$lenBytes = ($len < 128) ? chr($len) : chr(($len & 0x7f) | 0x80) . chr($len >> 7);
		return chr($tag) . $lenBytes . $value;
	}

	// read exactly $len bytes (null if the connection ends or times out first)
	function dvruiHdhrReadBytes($sock, $len) {
		$data = '';
		while (strlen($data) < $len) {
			$chunk = @fread($sock, $len - strlen($data));
			if ($chunk === false || $chunk === '') {
				return null;
			}
			$data .= $chunk;
		}
		return $data;
	}

	// a GETSET reply - tag => value (trailing NULs removed), null if there isn't one
	function dvruiHdhrRead($sock) {
		$header = dvruiHdhrReadBytes($sock, 4);
		if ($header === null) {
			return null;
		}
		$h = unpack('ntype/nlen', $header);
		$body = dvruiHdhrReadBytes($sock, $h['len'] + 4);	// the payload, then its CRC
		if ($body === null || $h['type'] != DVRUI_HDHR_TYPE_GETSET_RPY) {
			return null;
		}
		$tags = array();
		$i = 0;
		while ($i + 2 <= $h['len']) {
			$tag = ord($body[$i++]);
			$len = ord($body[$i++]);
			if ($len & 0x80) {
				$len = ($len & 0x7f) | (ord($body[$i++]) << 7);
			}
			$tags[$tag] = rtrim(substr($body, $i, $len), "\0");
			$i += $len;
		}
		return $tags;
	}
?>
