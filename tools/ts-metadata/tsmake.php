<?php
/*
 * tools/ts-metadata/tsmake.php
 *
 * Copyright (c) 2026 Silicondust USA Inc.
 * Released under the MIT License - see LICENSE
 *
 * Makes a test recording from a real one: the same video and audio packets, with the
 * PID 0x1FFA metadata replaced by the given JSON - written as the record engine writes
 * it, 64 packets padded with 0xFF - or left out ('none').
 *   php tsmake.php <base.mpg> <out.mpg> '<json>'|none [packets]
 */
if ($argc < 4) {
	fwrite(STDERR, "usage: php tsmake.php <base.mpg> <out.mpg> '<json>'|none [packets]\n");
	exit(2);
}
[, $base, $out, $meta] = $argv;
$metaPackets = (int)($argv[4] ?? 64);
if ($meta !== 'none' && json_decode($meta) === null) {
	fwrite(STDERR, "the metadata is not valid JSON - give 'none' for no metadata\n");
	exit(2);
}
$in = file_get_contents($base);
if ($in === false || strlen($in) < 188 || ord($in[0]) != 0x47) {
	fwrite(STDERR, "$base is not a transport stream\n");
	exit(1);
}

// the base's packets, without its metadata
$body = '';
for ($i = 0; $i + 188 <= strlen($in); $i += 188) {
	$p = substr($in, $i, 188);
	$pid = ((ord($p[1]) & 0x1f) << 8) | ord($p[2]);
	if ($pid != 0x1ffa) {
		$body .= $p;
	}
}

// the new metadata: payload only (no adaptation field), the first packet starts it
$head = '';
if ($meta !== 'none') {
	if (strlen($meta) > $metaPackets * 184) {
		fwrite(STDERR, "the metadata is longer than $metaPackets packets\n");
		exit(1);
	}
	$payload = str_pad($meta, $metaPackets * 184, "\xff");
	for ($n = 0; $n < $metaPackets; $n++) {
		$head .= chr(0x47) . chr(($n == 0 ? 0x40 : 0) | 0x1f) . chr(0xfa) . chr(0x10 | ($n & 0xf))
			. substr($payload, $n * 184, 184);
	}
}
file_put_contents($out, $head . $body);
echo "$out: " . strlen($head . $body) . " bytes\n";
