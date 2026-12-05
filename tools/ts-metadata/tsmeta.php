<?php
/*
 * tools/ts-metadata/tsmeta.php
 *
 * Copyright (c) 2026 Silicondust USA Inc.
 * Released under the MIT License - see LICENSE
 *
 * Shows the HDHomeRun metadata at the start of a recording (.mpg): the JSON on PID
 * 0x1FFA, the packets it takes, and the PIDs in the first 20000 packets.
 *   php tsmeta.php <recording.mpg>
 */
if ($argc < 2) {
	fwrite(STDERR, "usage: php tsmeta.php <recording.mpg>\n");
	exit(2);
}
$f = fopen($argv[1], 'rb');
if (!$f) {
	fwrite(STDERR, "can't open {$argv[1]}\n");
	exit(1);
}
$json = '';
$n = 0;
$pids = array();
$metaPackets = array();
while (($p = fread($f, 188)) !== false && strlen($p) == 188 && $n < 20000) {
	if (ord($p[0]) != 0x47) {
		echo "lost sync at packet $n\n";
		break;
	}
	$pid = ((ord($p[1]) & 0x1f) << 8) | ord($p[2]);
	$pusi = (ord($p[1]) & 0x40) ? 1 : 0;
	$afc = (ord($p[3]) >> 4) & 3;
	$pids[$pid] = ($pids[$pid] ?? 0) + 1;
	if ($pid == 0x1ffa) {
		$off = 4;
		if ($afc & 2) {
			$off += 1 + ord($p[4]);
		}
		$metaPackets[] = $n . ($pusi ? '(start)' : '');
		$json .= substr($p, $off);
	}
	$n++;
}
fclose($f);

echo "packets read: $n\n";
echo "metadata packets: " . count($metaPackets) . " - " . implode(' ', $metaPackets) . "\n";
$trim = rtrim($json, "\xff\x00");
echo "metadata: " . strlen($trim) . " bytes, " . (strlen($json) - strlen($trim)) . " bytes padding\n";
$d = json_decode($trim, true);
if ($trim === '') {
	echo "no metadata\n";
} elseif ($d === null) {
	echo "metadata is not valid JSON (" . json_last_error_msg() . "):\n$trim\n";
} else {
	echo json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}
ksort($pids);
foreach ($pids as $pid => $c) {
	printf("PID 0x%04x: %d packets\n", $pid, $c);
}
