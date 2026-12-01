<?php
/*
 * ui/tuner.php
 *
 * Copyright (c) 2020 Rik Dunphy
 * Copyright (c) 2026 Silicondust USA Inc.
 * Released under the MIT License - see LICENSE
 */
	require_once("includes/dvrui_ajax.php");
	require_once("includes/dvrui_common.php");
	require_once("includes/dvrui_hdhrjson.php");
	require_once("includes/dvrui_hdhrcontrol.php");

	/*
	 * Tuner page - opened from a tuner on the Dashboard (its tab is titled with the
	 * DeviceID). Everything is read from the tuner, nothing on it is changed:
	 *   discover.json         model, firmware, tuner count (not the DeviceAuth)
	 *   lineup_status.json    the signal source (Antenna/Cable) and the channel scan
	 *   lineup.json?tuning&show=all
	 *                         every channel, hidden and not subscribed too - codecs,
	 *                         HD/4K, favourite, multiplex, and the signal from the
	 *                         last channel scan (lineup.json's shapes are in DVR-39)
	 *   status.json           what each tuner is doing now, with its live signal
	 *   control protocol      the hardware model, channel maps and modulations
	 *   api.hdhomerun.com     channel logos (the guide)
	 * The tuners strip refreshes every few seconds (tunerStatus); a channel being
	 * watched or recorded then shows its live signal instead of the scan's.
	 */
	define('TUNER_MAP_FILE', '/tmp/dvrui_tuners.json');	// DeviceID => BaseURL, for tunerStatus

	function openTunerPage($deviceId) {
		ob_start();
		$tab = new DVRUI_AjaxResponse();
		$html = buildTunerPage((string)$deviceId);
		$result = ob_get_contents();
		ob_end_clean();
		$tab->setHtml('tuner_box', $html);
		$tab->output($result);
		return $tab->getString();
	}

	/* the tuners strip again - what each tuner is doing now */
	function tunerStatus($deviceId) {
		$tab = new DVRUI_AjaxResponse();
		$deviceId = strtoupper((string)$deviceId);
		$base = tunerValidId($deviceId) ? tunerMapGet($deviceId) : '';
		if ($base == '') {
			$device = tunerFind($deviceId);
			$base = ($device === null) ? '' : $device['BaseURL'];
		}
		if ($base != '') {
			$status = getJsonFromUrl($base . '/status.json');
			$tab->setHtml('tuner_live', tunerStripHtml(is_array($status) ? $status : null));
		}
		return $tab->getString();
	}

	function tunerValidId($deviceId) {
		return preg_match('/^[0-9A-F]{8}$/', (string)$deviceId) === 1;
	}

	/* the tuner with this DeviceID, found by discovery - array(BaseURL, LineupURL,
	 * DeviceAuth, Image, ModelName) or null */
	function tunerFind($deviceId) {
		$deviceId = strtoupper((string)$deviceId);
		if (!tunerValidId($deviceId)) {
			return null;
		}
		$hdhr = new DVRUI_HDHRjson();
		for ($i = 0; $i < $hdhr->device_count(); $i++) {
			if (strtoupper((string)$hdhr->get_device_id($i)) === $deviceId) {
				$device = array(
					'BaseURL' => rtrim((string)$hdhr->get_device_baseurl($i), '/'),
					'LineupURL' => (string)$hdhr->get_device_lineup($i),
					'DeviceAuth' => (string)$hdhr->get_device_auth($i),
					'Image' => (string)$hdhr->get_device_image($i),
					'ModelName' => (string)$hdhr->get_device_modelname($i));
				tunerMapSet($deviceId, $device['BaseURL']);
				return $device;
			}
		}
		return null;
	}

	function tunerMapGet($deviceId) {
		$map = @json_decode((string)@file_get_contents(TUNER_MAP_FILE), true);
		return (is_array($map) && isset($map[$deviceId])) ? (string)$map[$deviceId] : '';
	}

	function tunerMapSet($deviceId, $base) {
		$map = @json_decode((string)@file_get_contents(TUNER_MAP_FILE), true);
		$map = is_array($map) ? $map : array();
		$map[$deviceId] = $base;
		@file_put_contents(TUNER_MAP_FILE, json_encode($map), LOCK_EX);
	}

	function buildTunerPage($deviceId) {
		$device = tunerFind($deviceId);
		if ($device === null || $device['BaseURL'] == '') {
			return "<p class='recorded_msg'>Unable to find the tuner " . htmlspecialchars($deviceId)
				. " - it may be switched off, or no longer found by discovery. Press Reload to look again.</p>";
		}
		$base = $device['BaseURL'];
		$lineupUrl = ($device['LineupURL'] != '') ? $device['LineupURL'] : $base . '/lineup.json';
		$got = getJsonFromUrls(array(
			'discover' => $base . '/discover.json',
			'status' => $base . '/status.json',
			'lineup_status' => $base . '/lineup_status.json',
			'lineup' => $lineupUrl . (strpos($lineupUrl, '?') === false ? '?' : '&') . 'tuning&show=all'));
		$discover = is_array($got['discover']) ? $got['discover'] : array();
		$lineup = is_array($got['lineup']) ? $got['lineup'] : null;
		$host = parse_url($base, PHP_URL_HOST);
		$control = dvruiHdhrGet($host, array('/sys/hwmodel', '/sys/features', '/tuner0/channelmap'));
		$guide = tunerGuide(isset($discover['DeviceAuth']) ? (string)$discover['DeviceAuth'] : $device['DeviceAuth'], time());

		return "<div id='tuner_header'>" . tunerHeaderHtml($device, $discover, $got['lineup_status'], $control) . "</div>"
			. "<div id='tuner_live'>" . tunerStripHtml(is_array($got['status']) ? $got['status'] : null) . "</div>"
			. tunerChannelsSummary($lineup, $guide)
			. dvruiVScroller('tuner_scroller', "id='tuner_list'", 'tr', tunerChannelsHtml($lineup, $guide));
	}

	/*
	 * A snapshot of the guide (api/guide - the next few hours, only for the
	 * channels that have guide data), by GuideNumber:
	 *   array('Logo' => image URL, 'Now' => the programme on at $now, 'Next' => the one after)
	 * 'Now'/'Next' are the guide's entries (Title, EpisodeTitle, StartTime, EndTime,
	 * Synopsis, Filter, First, RecordingRule ...) or null. The page shows it as it was
	 * when it was opened - Reload for a new one.
	 */
	function tunerGuide($auth, $now) {
		$guide = array();
		if ($auth == '') {
			return $guide;
		}
		$answer = getJsonFromApi(DVRUI_Vars::DVRUI_apiurl . 'api/guide?DeviceAuth=' . rawurlencode($auth));
		foreach ((array)$answer as $channel) {
			if (!is_array($channel) || tunerField($channel, 'GuideNumber') === '') {
				continue;
			}
			$entry = array('Logo' => tunerField($channel, 'ImageURL'), 'Now' => null, 'Next' => null);
			$programmes = (isset($channel['Guide']) && is_array($channel['Guide'])) ? $channel['Guide'] : array();
			usort($programmes, function($a, $b) {
				return (int)tunerField((array)$a, 'StartTime') - (int)tunerField((array)$b, 'StartTime');
			});
			foreach ($programmes as $p) {
				$p = (array)$p;
				$start = (int)tunerField($p, 'StartTime');
				$end = (int)tunerField($p, 'EndTime');
				if ($end <= $now) {
					continue;
				}
				if ($start <= $now && $entry['Now'] === null) {
					$entry['Now'] = $p;
				} elseif ($start > $now) {
					$entry['Next'] = $p;
					break;
				}
			}
			$guide[tunerField($channel, 'GuideNumber')] = $entry;
		}
		return $guide;
	}

	/* "On now" - the programme on now with its times (and how far through it is),
	 * then what's next; the synopsis and genre when hovered */
	function tunerOnNowHtml($entry) {
		if ($entry === null || ($entry['Now'] === null && $entry['Next'] === null)) {
			return "<span class='tn_noguide'>No guide data</span>";
		}
		$h = '';
		$now = $entry['Now'];
		if ($now !== null) {
			$start = (int)tunerField($now, 'StartTime');
			$end = (int)tunerField($now, 'EndTime');
			$episode = tunerField($now, 'EpisodeTitle');
			$tip = array();
			if (tunerField($now, 'Synopsis') !== '') {
				$tip[] = tunerField($now, 'Synopsis');
			}
			if (isset($now['Filter']) && is_array($now['Filter']) && count($now['Filter']) > 0) {
				$tip[] = implode(', ', $now['Filter']);
			}
			$pct = ($end > $start) ? (int)round(100 * (time() - $start) / ($end - $start)) : 0;
			$h .= "<div class='tn_now'" . (count($tip) > 0 ? " title='" . htmlspecialchars(implode("\n", $tip), ENT_QUOTES) . "'" : '') . ">"
				. "<span class='tn_now_title'>" . htmlspecialchars(tunerField($now, 'Title')) . "</span>"
				. ($episode !== '' ? "<span class='tn_now_ep'> &middot; " . htmlspecialchars($episode) . "</span>" : '')
				. ((int)tunerField($now, 'First', '0') == 1 ? " <span class='tn_badge tn_new'>New</span>" : '')
				. ((int)tunerField($now, 'RecordingRule', '0') == 1 ? " <span class='tn_badge tn_rule' title='A recording rule records this'>Rule</span>" : '')
				. "</div><div class='tn_now_time'>" . date('H:i', $start) . '-' . date('H:i', $end)
				. "<span class='tn_progress' title='" . max(0, min(100, $pct)) . "% through'><span style='width:" . max(0, min(100, $pct)) . "%'></span></span></div>";
		} else {
			$h .= "<div class='tn_now tn_noguide'>Nothing on now</div>";
		}
		$next = $entry['Next'];
		if ($next !== null) {
			$h .= "<div class='tn_next'>Next " . date('H:i', (int)tunerField($next, 'StartTime')) . ' ' . htmlspecialchars(tunerField($next, 'Title'))
				. ((int)tunerField($next, 'RecordingRule', '0') == 1 ? " <span class='tn_badge tn_rule' title='A recording rule records this'>Rule</span>" : '')
				. "</div>";
		}
		return $h;
	}

	function tunerField($arr, $key, $default = '') {
		return (is_array($arr) && isset($arr[$key]) && !is_array($arr[$key])) ? (string)$arr[$key] : $default;
	}

	/* the model, firmware, tuners, source, what it can tune and the channel scan -
	 * never the DeviceAuth */
	function tunerHeaderHtml($device, $discover, $lineupStatus, $control) {
		$name = tunerField($discover, 'FriendlyName', $device['ModelName']);
		$model = tunerField($discover, 'ModelNumber');
		$hwmodel = isset($control['/sys/hwmodel']) ? $control['/sys/hwmodel'] : '';
		$features = tunerFeatures(isset($control['/sys/features']) ? $control['/sys/features'] : '');
		$rows = array();
		$rows[] = array('Model', $model . (($hwmodel != '' && $hwmodel != $model) ? ' (' . $hwmodel . ')' : ''));
		$rows[] = array('Device ID', tunerField($discover, 'DeviceID'));
		$rows[] = array('Firmware', trim(tunerField($discover, 'FirmwareName') . ' ' . tunerField($discover, 'FirmwareVersion')));
		$rows[] = array('Tuners', tunerField($discover, 'TunerCount'));
		if (is_array($lineupStatus)) {
			$source = tunerField($lineupStatus, 'Source');
			$list = (isset($lineupStatus['SourceList']) && is_array($lineupStatus['SourceList'])) ? $lineupStatus['SourceList'] : array();
			if ($source != '') {
				$rows[] = array('Signal source', $source . (count($list) > 1 ? ' (can also be ' . implode(', ', array_diff($list, array($source))) . ')' : ''));
			}
		}
		if (count($features['Modulations']) > 0) {
			$rows[] = array('Tunes', implode(', ', $features['Modulations']), $features['ModulationList']);
		}
		if (count($features['ChannelMaps']) > 0) {
			$current = isset($control['/tuner0/channelmap']) ? $control['/tuner0/channelmap'] : '';
			$rows[] = array('Channel maps', implode(', ', $features['ChannelMaps']) . ($current != '' ? ' - using ' . $current : ''));
		}
		if (is_array($lineupStatus) && isset($lineupStatus['NetworkID'])) {
			/* DVB-C: the network the channel scan uses, of those seen in the NIT */
			$selected = tunerField($lineupStatus, 'NetworkID', '0');
			$seen = (isset($lineupStatus['NetworkIDList']) && is_array($lineupStatus['NetworkIDList'])) ? $lineupStatus['NetworkIDList'] : array();
			$rows[] = array('Network ID', ((int)$selected == 0 ? 'None selected' : $selected)
				. (count($seen) > 0 ? ' (seen: ' . implode(', ', $seen) . ')' : ''));
		}
		if (is_array($lineupStatus)) {
			$rows[] = array('Channel scan', tunerScanText($lineupStatus));
		}
		$h = "<img class='tn_image' alt='' src='" . htmlspecialchars($device['Image'], ENT_QUOTES) . "'/>"
			. "<div class='tn_about'><h3 class='tn_name'>" . htmlspecialchars($name) . "</h3><dl class='tn_details'>";
		foreach ($rows as $row) {
			if ($row[1] === '') {
				continue;
			}
			$h .= "<dt>" . htmlspecialchars($row[0]) . "</dt><dd" . (isset($row[2]) ? " title='" . htmlspecialchars($row[2], ENT_QUOTES) . "'" : '') . ">"
				. htmlspecialchars($row[1]) . "</dd>";
		}
		$h .= "<dt>Web page</dt><dd><a href='" . htmlspecialchars($device['BaseURL'], ENT_QUOTES) . "' target='_blank' rel='noopener'>"
			. htmlspecialchars($device['BaseURL']) . "</a></dd>";
		return $h . "</dl></div>";
	}

	function tunerScanText($status) {
		if ((int)tunerField($status, 'ScanInProgress', '0') == 1) {
			$progress = tunerField($status, 'Progress');
			$found = tunerField($status, 'Found');
			return 'In progress' . ($progress !== '' ? ' - ' . $progress . '%' : '') . ($found !== '' ? ', ' . $found . ' channels found' : '');
		}
		return 'Not running' . ((int)tunerField($status, 'ScanPossible', '1') == 0 ? ' (not possible now)' : '');
	}

	/*
	 * /sys/features - "channelmap: eu-bcast eu-cable ..." and "modulation: t8dvbt2
	 * t8dvbt a8qam256-* ..." lines. Returns the channel maps, and the modulations
	 * as the standards they are (DVB-T2, DVB-T, DVB-C, ATSC ...) with the full list.
	 */
	function tunerFeatures($text) {
		$maps = array();
		$mods = array();
		foreach (preg_split('/\r?\n/', (string)$text) as $line) {
			if (preg_match('/^channelmap:\s*(.*)$/', $line, $m)) {
				$maps = preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY);
			} elseif (preg_match('/^modulation:\s*(.*)$/', $line, $m)) {
				$mods = preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY);
			}
		}
		$standards = array();
		foreach ($mods as $mod) {
			$label = tunerModulationName($mod);
			if ($label != '' && !in_array($label, $standards)) {
				$standards[] = $label;
			}
		}
		return array('ChannelMaps' => $maps, 'Modulations' => $standards, 'ModulationList' => implode(' ', $mods));
	}

	/* t8dvbt2 => DVB-T2, a8qam256-6900 => DVB-C, 8vsb => ATSC, qam256 => QAM ... */
	function tunerModulationName($mod) {
		$mod = strtolower((string)$mod);
		if (preg_match('/dvbt2$/', $mod)) return 'DVB-T2';
		if (preg_match('/dvbt$/', $mod)) return 'DVB-T';
		if (preg_match('/dvbc|^a\d+qam/', $mod)) return 'DVB-C';
		if (preg_match('/atsc3/', $mod)) return 'ATSC 3.0';
		if (preg_match('/8vsb/', $mod)) return 'ATSC';
		if (preg_match('/isdbt/', $mod)) return 'ISDB-T';
		if (preg_match('/qam/', $mod)) return 'QAM (cable)';
		if ($mod == 'inet') return 'Internet';
		if (preg_match('/^auto/', $mod)) return 'Auto';
		if ($mod == 'none') return '';
		return strtoupper($mod);
	}

	/*
	 * The tuners strip - a box per tuner: idle, or the channel it's on with its live
	 * signal, who it's streaming to and the rate. The boxes carry the live values
	 * (data-*), so the page can show them on that channel's row (tunerApplyLive)
	 */
	function tunerStripHtml($status) {
		if ($status === null) {
			return "<p class='tn_strip_none'>Unable to get the tuners' status from the tuner.</p>";
		}
		$h = "<div class='tn_strip'>";
		foreach ($status as $i => $t) {
			$t = (array)$t;
			$resource = tunerField($t, 'Resource', 'tuner' . $i);
			$label = 'Tuner ' . preg_replace('/^tuner/', '', $resource);
			$vct = tunerField($t, 'VctNumber');
			$freq = tunerField($t, 'Frequency');
			if ($vct == '' && $freq == '') {
				$h .= "<div class='tn_tuner tn_idle'><div class='tn_tuner_name'>" . htmlspecialchars($label) . "</div>"
					. "<div class='tn_tuner_state'>Idle</div></div>";
				continue;
			}
			$ss = tunerField($t, 'SignalStrengthPercent');
			$snq = tunerField($t, 'SignalQualityPercent');
			$seq = tunerField($t, 'SymbolQualityPercent');
			$rate = tunerField($t, 'NetworkRate');
			$target = tunerField($t, 'TargetIP');
			$h .= "<div class='tn_tuner tn_busy' data-tuner='" . htmlspecialchars($label, ENT_QUOTES) . "' data-vct='" . htmlspecialchars($vct, ENT_QUOTES) . "'"
				. " data-ss='" . htmlspecialchars($ss, ENT_QUOTES) . "' data-snq='" . htmlspecialchars($snq, ENT_QUOTES) . "'>"
				. "<div class='tn_tuner_name'>" . htmlspecialchars($label) . "</div>"
				. "<div class='tn_tuner_state'>" . htmlspecialchars(trim($vct . ' ' . tunerField($t, 'VctName')) ?: 'Tuned') . "</div>"
				. "<div class='tn_tuner_meta'>" . ($freq !== '' ? htmlspecialchars(tunerMhz($freq)) : '')
				. ($rate !== '' ? ' &middot; ' . htmlspecialchars(sprintf('%.1f Mbps', (float)$rate / 1000000)) : '') . "</div>"
				. "<div class='tn_tuner_sig'><span class='tn_sig_label'>Strength</span>" . tunerSegments($ss, 'Signal strength', true) . "</div>"
				. "<div class='tn_tuner_sig'><span class='tn_sig_label'>Quality</span>" . tunerSegments($snq, 'Signal quality', true) . "</div>"
				. "<div class='tn_tuner_sig'><span class='tn_sig_label'>Symbol</span>" . tunerSegments($seq, 'Symbol quality', true) . "</div>"
				. ($target !== '' ? "<div class='tn_tuner_meta'>To " . htmlspecialchars($target) . "</div>" : '')
				. "</div>";
		}
		return $h . "</div>";
	}

	function tunerMhz($hz) {
		$mhz = (float)$hz / 1000000;
		return rtrim(rtrim(sprintf('%.3f', $mhz), '0'), '.') . ' MHz';
	}

	/*
	 * A 10-segment bar for a percentage - all 10 lit for 100%. Green from 70%, amber
	 * from 40%, red below. $pct '' (not known) is all segments off. The same markup
	 * as tunerSegHtml in the page's script, which redraws it for live values.
	 */
	function tunerSegments($pct, $what, $live) {
		if ($pct === '' || $pct === null) {
			return "<span class='tn_seg tn_seg_none' title='" . htmlspecialchars($what, ENT_QUOTES) . " - not known'>"
				. str_repeat('<i></i>', 10) . "<b>&ndash;</b></span>";
		}
		$pct = max(0, min(100, (int)$pct));
		$lit = (int)round($pct / 10);
		$level = ($pct >= 70) ? 'good' : (($pct >= 40) ? 'fair' : 'poor');
		$title = $what . ' ' . $pct . '%' . ($live ? ' (live)' : ' (from the last channel scan)');
		return "<span class='tn_seg tn_seg_" . $level . "' title='" . htmlspecialchars($title, ENT_QUOTES) . "'>"
			. str_repeat("<i class='on'></i>", $lit) . str_repeat('<i></i>', 10 - $lit) . "<b>" . $pct . "%</b></span>";
	}

	/*
	 * What lineup.json?show=all says about a channel (see DVR-39 for its shapes):
	 *   'state'  unsubscribed - a scanned channel the tuner can't play (Subscribed:0 -
	 *                           no codecs, flags, signal or URL)
	 *            hidden       - hidden by the user (Enabled:0)
	 *            demo         - an online channel shown as a demo (Demo:1)
	 *            online       - an internet channel (Modulation inet), so no signal
	 *            found / notfound - a scanned channel, with or without a signal
	 *                           reading from the last channel scan
	 *   'status' the Status column's text for it
	 *   'off'    hidden or not subscribed - shown greyed out
	 *   'kind'   tv, radio, or '' when not known (not subscribed, or codecs the
	 *            tuner doesn't name)
	 */
	function tunerChannelState($c) {
		$hasSignal = !(tunerField($c, 'SignalStrength') === '' && tunerField($c, 'SignalQuality') === '');
		if (tunerField($c, 'Subscribed') === '0') {
			$state = 'unsubscribed'; $status = 'Not subscribed';
		} elseif (tunerField($c, 'Enabled') === '0') {
			$state = 'hidden'; $status = 'Hidden';
		} elseif (tunerField($c, 'Demo') === '1') {
			$state = 'demo'; $status = 'Demo (online)';
		} elseif (strtolower(tunerField($c, 'Modulation')) == 'inet') {
			$state = 'online'; $status = 'Online channel';
		} elseif ($hasSignal) {
			$state = 'found'; $status = 'Found';
		} else {
			$state = 'notfound'; $status = 'Not found in the last scan';
		}
		$kind = (tunerField($c, 'VideoCodec') != '') ? 'tv' : ((tunerField($c, 'AudioCodec') != '') ? 'radio' : '');
		return array('state' => $state, 'status' => $status, 'kind' => $kind,
			'off' => ($state == 'unsubscribed' || $state == 'hidden'));
	}

	/* a codec as shown - array(short name, full name for the tooltip) */
	function tunerCodecName($codec, $video) {
		static $names = array(
			'MPEG2' => array('MPEG-2', 'MPEG-2 video'),
			'H264' => array('H.264/AVC', 'H.264 / AVC video'),
			'HEVC' => array('HEVC', 'H.265 / HEVC video'),
			'AC3' => array('AC-3', 'Dolby Digital (AC-3) audio'),
			'AAC' => array('AAC', 'AAC audio'),
			'MPEG' => array('MPEG', 'MPEG-1 Layer II audio'),
			'AC4' => array('AC-4', 'Dolby AC-4 audio'));
		$key = strtoupper((string)$codec);
		if (isset($names[$key])) {
			return $names[$key];
		}
		return array((string)$codec, (string)$codec . ($video ? ' video' : ' audio'));
	}

	function tunerChannelsSummary($lineup, $guide) {
		if (!is_array($lineup)) {
			return '';
		}
		$n = array('tv' => 0, 'hd' => 0, 'uhd' => 0, 'radio' => 0, 'fav' => 0, 'notfound' => 0,
			'online' => 0, 'hidden' => 0, 'unsubscribed' => 0, 'guide' => 0);
		foreach ($lineup as $c) {
			$c = (array)$c;
			$s = tunerChannelState($c);
			if ($s['off']) {
				$n[$s['state']]++;
				continue;
			}
			if ($s['kind'] == 'tv') { $n['tv']++; }
			if ($s['kind'] == 'radio') { $n['radio']++; }
			$hd = (int)tunerField($c, 'HD', '0');
			if ($hd == 1) { $n['hd']++; }
			if ($hd == 2) { $n['uhd']++; }
			if ((int)tunerField($c, 'Favorite', '0') == 1) { $n['fav']++; }
			if ($s['state'] == 'notfound') { $n['notfound']++; }
			if ($s['state'] == 'online' || $s['state'] == 'demo') { $n['online']++; }
			if (isset($guide[tunerField($c, 'GuideNumber')])) { $n['guide']++; }
		}
		$shown = count($lineup) - $n['hidden'] - $n['unsubscribed'];
		$hdText = array($n['hd'] . ' HD');
		if ($n['uhd'] > 0) { $hdText[] = $n['uhd'] . ' 4K'; }
		$parts = array($shown . ' channels', $n['tv'] . ' TV (' . implode(', ', $hdText) . ')', $n['radio'] . ' radio');
		if ($n['online'] > 0) {
			$parts[] = $n['online'] . ' online';
		}
		if ($n['fav'] > 0) {
			$parts[] = $n['fav'] . ' favourite' . ($n['fav'] == 1 ? '' : 's');
		}
		if ($n['notfound'] > 0) {
			$parts[] = $n['notfound'] . ' not found in the last channel scan';
		}
		if (count($guide) > 0) {
			$parts[] = $n['guide'] . ' with guide data (as of ' . date('H:i') . ')';
		}
		if ($n['hidden'] > 0) {
			$parts[] = $n['hidden'] . ' hidden';
		}
		if ($n['unsubscribed'] > 0) {
			$parts[] = $n['unsubscribed'] . ' not subscribed';
		}
		return "<div id='tuner_summary'><span>" . htmlspecialchars(implode(' · ', $parts)) . "</span>"
			. "<span class='tn_summary_note'>Signal is from the last channel scan, or live while a tuner is on the channel.</span></div>";
	}

	/* the channels, in channel number order - hidden and not subscribed ones too,
	 * greyed out */
	function tunerChannelsHtml($lineup, $guide) {
		if (!is_array($lineup)) {
			return "<p class='recorded_msg'>Unable to get the channels from the tuner.</p>";
		}
		if (count($lineup) == 0) {
			return "<p class='recorded_msg'>The tuner has no channels - run a channel scan from its web page or an HDHomeRun app.</p>";
		}
		usort($lineup, function($a, $b) {
			return strnatcmp(tunerField((array)$a, 'GuideNumber'), tunerField((array)$b, 'GuideNumber'));
		});
		$h = "<table class='tn_channels'><thead><tr><th class='tn_logo'></th><th title='Channel'>Ch.</th><th>Name</th><th></th>"
			. "<th>On now</th><th>Codec</th><th>Multiplex</th><th>Strength</th><th>Quality</th><th>Status</th></tr></thead><tbody>";
		foreach ($lineup as $c) {
			$c = (array)$c;
			$s = tunerChannelState($c);
			$num = tunerField($c, 'GuideNumber');
			$ss = tunerField($c, 'SignalStrength');
			$snq = tunerField($c, 'SignalQuality');

			$badges = '';
			if ($s['kind'] == 'radio') {
				$badges .= "<span class='tn_badge tn_radio'>Radio</span>";
			}
			$hd = (int)tunerField($c, 'HD', '0');
			if ($hd == 2) {
				$badges .= "<span class='tn_badge tn_uhd' title='Ultra HD'>4K</span>";
			} elseif ($hd == 1) {
				$badges .= "<span class='tn_badge tn_hd'>HD</span>";
			}
			if ((int)tunerField($c, 'Favorite', '0') == 1) {
				$badges .= "<span class='tn_badge tn_fav' title='Favourite'>&#9733;</span>";
			}
			if ((int)tunerField($c, 'Internet', '0') == 1) {
				$badges .= "<span class='tn_badge tn_inet' title='Needs an internet connection to play (ATSC 3.0 broadband)'>Broadband</span>";
			}
			if ((int)tunerField($c, 'DRM', '0') == 1) {
				$badges .= "<span class='tn_badge tn_drm' title='Copy protected'>DRM</span>";
			}

			/* Codec - video / audio, just the audio for radio; nothing when not
			 * subscribed (the tuner doesn't say) */
			$codec = '';
			$codecTip = array();
			if ($s['state'] != 'unsubscribed') {
				$names = array();
				foreach (array('VideoCodec' => true, 'AudioCodec' => false) as $key => $isVideo) {
					if (tunerField($c, $key) !== '') {
						$name = tunerCodecName(tunerField($c, $key), $isVideo);
						$names[] = $name[0];
						$codecTip[] = $name[1];
					}
				}
				if (count($names) > 0) {
					$codec = implode(' / ', $names);
				} else {
					$codec = 'Unknown';
					$codecTip[] = "The tuner doesn't name this channel's codecs";
				}
			}

			/* Multiplex - frequency and standard, with the modulation, program, TSID,
			 * ONID and PLPs in the tooltip; online channels have no multiplex */
			$mod = tunerField($c, 'Modulation');
			$freq = tunerField($c, 'Frequency');
			$muxTip = array();
			if ($s['state'] == 'online' || $s['state'] == 'demo' || strtolower($mod) == 'inet') {
				$mux = 'Internet';
			} else {
				$mux = trim((((int)$freq > 0) ? tunerMhz($freq) : '') . ' ' . tunerModulationName($mod));
				if ($mod !== '') { $muxTip[] = 'Modulation ' . $mod; }
				if ($freq !== '') { $muxTip[] = 'Program ' . tunerField($c, 'ProgramNumber'); }
				if (tunerField($c, 'TransportStreamID') !== '') { $muxTip[] = 'TSID ' . tunerField($c, 'TransportStreamID'); }
				if (tunerField($c, 'OriginalNetworkID') !== '') { $muxTip[] = 'ONID ' . tunerField($c, 'OriginalNetworkID'); }
				if (tunerField($c, 'PLPConfig') !== '') {
					$plp = explode('+', tunerField($c, 'PLPConfig'));
					$muxTip[] = (count($plp) > 1 ? 'PLPs ' : 'PLP ') . implode(', ', $plp);
				}
			}

			$entry = isset($guide[$num]) ? $guide[$num] : null;
			$logo = ($entry !== null && $entry['Logo'] !== '') ? "<img loading='lazy' alt='' src='" . htmlspecialchars($entry['Logo'], ENT_QUOTES) . "'"
				. " onerror=\"this.style.display='none'\"/>" : '';
			$classes = array();
			if ($s['state'] == 'notfound') { $classes[] = 'tn_notfound'; }
			if ($s['off']) { $classes[] = 'tn_off'; }
			$h .= "<tr data-ch='" . htmlspecialchars($num, ENT_QUOTES) . "' data-ss='" . htmlspecialchars($ss, ENT_QUOTES) . "'"
				. " data-snq='" . htmlspecialchars($snq, ENT_QUOTES) . "' data-state='" . $s['state'] . "'"
				. " data-status='" . htmlspecialchars($s['status'], ENT_QUOTES) . "'"
				. (count($classes) > 0 ? " class='" . implode(' ', $classes) . "'" : '') . ">"
				. "<td class='tn_logo'>" . $logo . "</td>"
				. "<td class='tn_num'>" . htmlspecialchars($num) . "</td>"
				. "<td class='tn_chname'>" . htmlspecialchars(tunerField($c, 'GuideName')) . "</td>"
				. "<td class='tn_badges'>" . $badges . "</td>"
				. "<td class='tn_onnow'>" . ($s['off'] ? '' : tunerOnNowHtml($entry)) . "</td>"
				. "<td class='tn_codec'" . (count($codecTip) > 0 ? " title='" . htmlspecialchars(implode("\n", $codecTip), ENT_QUOTES) . "'" : '') . ">"
				. htmlspecialchars($codec) . "</td>"
				. "<td class='tn_mux'" . (count($muxTip) > 0 ? " title='" . htmlspecialchars(implode(', ', $muxTip), ENT_QUOTES) . "'" : '') . ">"
				. htmlspecialchars($mux) . "</td>"
				. "<td class='tn_ss'>" . tunerSegments($ss, 'Signal strength', false) . "</td>"
				. "<td class='tn_snq'>" . tunerSegments($snq, 'Signal quality', false) . "</td>"
				. "<td class='tn_status'>" . htmlspecialchars($s['status']) . "</td>"
				. "</tr>";
		}
		return $h . "</tbody></table>";
	}
?>
