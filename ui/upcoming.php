<?php
/*
 * ui/upcoming.php
 *
 * Copyright (c) 2026 Silicondust USA Inc.
 * Released under the MIT License - see LICENSE
 */
	require_once("includes/dvrui_ajax.php");
	require_once("includes/dvrui_common.php");
	require_once("includes/dvrui_settings.php");
	require_once("includes/dvrui_hdhrjson.php");
	require_once("rules.php");

	/*
	 * Upcoming page - what the recording rules will record over the next 14 days of
	 * the guide, and where there may not be enough tuners.
	 *
	 * The airings come from the SiliconDust guide (api/episodes for each series with
	 * a rule). Each one says what the record engine will do with it (RecordingRuleExt):
	 *   RecordDuplicate      records every airing
	 *   RecordIfNotRecorded  records the episode only if it isn't recorded yet - so it
	 *                        is checked against the recordings on the record engines,
	 *                        and only its first upcoming airing counts
	 * The guide and the recordings are kept for an hour (they don't change much), or
	 * until the rules change or Reload is pressed. What will record and the conflicts
	 * are worked out from them on every load, so the settings take effect at once.
	 *
	 * A conflict is a time when the recordings need more tuners than are free:
	 *   likely   more than all the tuners there are
	 *   possible more than the tuners left once some are reserved for live TV (the
	 *            Upcoming setting - only for the sums, nothing is kept back)
	 */
	define('UPCOMING_DAYS', 14);
	define('UPCOMING_CACHE_SECS', 3600);

	// $force '1' (Reload) fetches the guide and recordings again
	function openUpcomingPage($force = '0') {
		ob_start();
		$hdhr = new DVRUI_HDHRjson();
		$html = buildUpcomingPage($hdhr, (string)$force === '1');
		$tab = new DVRUI_AjaxResponse();
		$result = ob_get_contents();
		ob_end_clean();
		$tab->setHtml('upcoming_box', $html);
		$tab->output($result);
		return $tab->getString();
	}

	function buildUpcomingPage($hdhr, $force) {
		$fetched = rulesFetch($hdhr);
		if ($fetched['Rules'] === null) {
			return "<p class='recorded_msg'>" . htmlspecialchars($fetched['Error']) . "</p>";
		}
		$rules = $fetched['Rules'];
		if (count($rules) == 0) {
			return "<p class='recorded_msg'>There are no recording rules - add one on the Rules page to see what will record.</p>";
		}
		$data = upcomingData($hdhr, $rules, $force);
		$tuners = upcomingTunerCount($hdhr);
		$reserve = (int)dvruiSetting('DVRUI_liveTvTuners');
		$sched = upcomingSchedule($data, $rules, time(), $tuners, $reserve, (bool)dvruiSetting('DVRUI_backToBackTuners'));
		return upcomingPageHtml($sched, $data, $tuners, $reserve);
	}

	// all the tuners of all the HDHomeRun devices found (0 if none, or not known)
	function upcomingTunerCount($hdhr) {
		$count = 0;
		for ($i = 0; $i < $hdhr->device_count(); $i++) {
			$tuners = $hdhr->get_device_tuners($i);
			if (is_numeric($tuners)) {
				$count += (int)$tuners;
			}
		}
		return $count;
	}

	/*
	 * The rules' settings that change what records - when any of them change, the
	 * guide is fetched again rather than waiting for the hour
	 */
	function upcomingRulesKey($rules) {
		$keys = array();
		foreach ($rules as $rule) {
			$k = array();
			foreach (array('RecordingRuleID', 'SeriesID', 'ChannelOnly', 'DateTimeOnly', 'RecentOnly', 'TeamOnly',
					'AfterOriginalAirdateOnly', 'StartPadding', 'EndPadding') as $field) {
				$k[] = rulesText($rule, $field);
			}
			$keys[] = implode('|', $k);
		}
		sort($keys);
		return sha1(implode("\n", $keys));
	}

	function upcomingCacheFile() {
		return sys_get_temp_dir() . '/dvrui_upcoming.json';
	}

	/*
	 * The guide airings of every series with a rule, and the episodes already
	 * recorded - array(
	 *   'Time' => when fetched, 'Key' => upcomingRulesKey,
	 *   'Episodes' => SeriesID => list of airings (soonest first),
	 *   'Failed' => SeriesIDs whose airings couldn't be fetched,
	 *   'Recorded' => ProgramID => list of the recordings' StartTime,
	 *   'EnginesFailed' => record engines whose recordings couldn't be read)
	 */
	function upcomingData($hdhr, $rules, $force) {
		$key = upcomingRulesKey($rules);
		$file = upcomingCacheFile();
		if (!$force && is_file($file)) {
			$cached = json_decode((string)@file_get_contents($file), true);
			if (is_array($cached) && isset($cached['Key'], $cached['Time']) && $cached['Key'] === $key
					&& time() - (int)$cached['Time'] < UPCOMING_CACHE_SECS) {
				return $cached;
			}
		}

		$auth = rulesDeviceAuth($hdhr);
		$series = array();
		foreach ($rules as $rule) {
			$id = rulesText($rule, 'SeriesID');
			if ($id != '') {
				$series[$id] = rulesEpisodesUrl($auth, $id);
			}
		}
		$episodes = array();
		$failed = array();
		foreach (getJsonFromApis($series, 12, $ok) as $id => $list) {
			if (!$ok[$id] || ($list !== null && !is_array($list))) {
				$failed[] = (string)$id;
			}
			$episodes[(string)$id] = rulesEpisodesSorted($list);
		}

		list($recorded, $enginesFailed) = upcomingRecorded($hdhr, array_keys($series));
		$data = array('Time' => time(), 'Key' => $key, 'Episodes' => $episodes, 'Failed' => $failed,
			'Recorded' => $recorded, 'EnginesFailed' => $enginesFailed);
		// only a complete answer is kept - otherwise the next load tries again
		if (count($failed) == 0 && count($enginesFailed) == 0) {
			$tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
			$json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
			if (is_string($json) && @file_put_contents($tmp, $json) === strlen($json)) {
				@chmod($tmp, 0600);
				@rename($tmp, $file);
			} else {
				@unlink($tmp);
			}
		}
		return $data;
	}

	/*
	 * The episodes recorded on every record engine for the series with rules -
	 * array(ProgramID => list of StartTime, list of engines that couldn't be read).
	 * The StartTime tells a recording in progress (the airing on now) from an
	 * earlier one.
	 */
	function upcomingRecorded($hdhr, $seriesIds) {
		$wanted = array_flip(array_map('strval', $seriesIds));
		$storage = array();
		for ($i = 0; $i < $hdhr->engine_count(); $i++) {
			$url = $hdhr->get_engine_storageUrl($i);
			if (is_string($url) && preg_match('#^https?://#', $url)) {
				$storage[$i] = $url;
			}
		}
		$failedEngines = array();
		$episodeUrls = array();
		foreach (getJsonFromUrls($storage) as $i => $list) {
			if (!is_array($list)) {
				$failedEngines[] = $hdhr->get_engine_modelname($i) . ' (' . parse_url($storage[$i], PHP_URL_HOST) . ')';
				continue;
			}
			foreach ($list as $s) {
				$id = is_array($s) ? rulesText($s, 'SeriesID') : '';
				$url = is_array($s) ? rulesText($s, 'EpisodesURL') : '';
				if ($id != '' && isset($wanted[$id]) && preg_match('#^https?://#', $url)) {
					$episodeUrls[$i . '|' . $id] = $url;
				}
			}
		}
		$recorded = array();
		foreach (getJsonFromUrls($episodeUrls) as $list) {
			foreach (is_array($list) ? $list : array() as $episode) {
				$programId = is_array($episode) ? rulesText($episode, 'ProgramID') : '';
				if ($programId != '') {
					$recorded[$programId][] = (int)rulesText($episode, 'StartTime');
				}
			}
		}
		return array($recorded, $failedEngines);
	}

	/*
	 * What will record over the next 14 days, and the conflicts.
	 * Returns array(
	 *   'Days' => list of array('Start' => midnight, 'Airings' => list, 'Periods' => list,
	 *       'Peak' => the most tuners needed at once, 'Busiest' => when (see upcomingDayBusy)),
	 *   'Airings' => every airing in the 14 days, soonest first - array(
	 *       'Episode' => the guide airing, 'Status' => will, recorded, earlier, nomatch or other,
	 *       'Why' => words for a status that won't record, 'From'/'To' => the time a tuner is
	 *       needed (with the padding), 'Level' => '', possible or likely),
	 *   'Periods' => conflicts - array('From', 'To', 'Need' => most tuners needed,
	 *       'Level' => possible or likely, 'Airings' => their indexes in Airings))
	 */
	function upcomingSchedule($data, $rules, $now, $tuners, $reserve, $backToBack) {
		$tz = new DateTimeZone(date_default_timezone_get());
		$day = new DateTime('@' . $now);
		$day->setTimezone($tz);
		$day->setTime(0, 0);
		$dayStarts = array();
		for ($d = 0; $d <= UPCOMING_DAYS; $d++) {
			$dayStarts[] = $day->getTimestamp();
			$day->modify('+1 day');
		}
		$end = $dayStarts[UPCOMING_DAYS];

		// the rules of each series - its series rule, and any one-time ones
		$seriesRule = array();
		$oneTime = array();
		foreach ($rules as $rule) {
			$id = rulesText($rule, 'SeriesID');
			if (rulesText($rule, 'DateTimeOnly') != '') {
				$oneTime[$id][] = $rule;
			} elseif ($id != '') {
				$seriesRule[$id] = $rule;
			}
		}

		$airings = array();
		foreach ($data['Episodes'] as $seriesId => $episodes) {
			$seriesId = (string)$seriesId;
			$willRecord = array();   // ProgramID => StartTime of the airing that records it
			foreach ($episodes as $episode) {
				$start = (int)rulesText($episode, 'StartTime');
				$stop = (int)rulesText($episode, 'EndTime');
				if ($stop <= $now || $start >= $end || $start <= 0) {
					continue;
				}
				$programId = rulesText($episode, 'ProgramID');
				$ext = rulesText($episode, 'RecordingRuleExt');
				$channel = rulesText($episode, 'ChannelNumber');

				// a one-time rule for this airing
				$rule = null;
				foreach (isset($oneTime[$seriesId]) ? $oneTime[$seriesId] : array() as $r) {
					$ch = rulesText($r, 'ChannelOnly');
					if ((int)rulesText($r, 'DateTimeOnly') === $start && ($ch == '' || in_array($channel, explode('|', $ch), true))) {
						$rule = $r;
					}
				}
				$status = 'will';
				$why = '';
				if ($rule === null) {
					$rule = isset($seriesRule[$seriesId]) ? $seriesRule[$seriesId] : null;
					if ($rule === null) {
						$status = 'nomatch';
						$why = 'Not the airing the one-time rule records';
					} elseif ((string)rulesText($episode, 'RecordingRule') !== '1') {
						$status = 'nomatch';
						$why = 'Not recorded by the rule (its channels, teams or seasons)';
					} elseif ($ext == 'RecordIfNotRecorded' && $programId != '') {
						$recordings = isset($data['Recorded'][$programId]) ? $data['Recorded'][$programId] : array();
						if (count($recordings) && !in_array($start, $recordings, true)) {
							$status = 'recorded';
							$why = 'Already recorded';
						} elseif (isset($willRecord[$programId])) {
							$status = 'earlier';
							$why = 'Recorded at an earlier airing (' . rulesWhen($willRecord[$programId]) . ')';
						}
					} elseif ($ext != 'RecordDuplicate' && $ext != 'RecordIfNotRecorded') {
						$status = 'other';
						$why = $ext != '' ? rulesRecordText($ext) : 'The guide does not say it will record';
					}
				}
				if ($status == 'will' && $programId != '') {
					$willRecord[$programId] = $start;
				}
				$airings[] = array('Episode' => $episode, 'SeriesID' => $seriesId, 'Status' => $status, 'Why' => $why,
					'Channel' => $channel,
					'From' => $start - ($rule !== null ? (int)rulesText($rule, 'StartPadding') : 0),
					'To' => $stop + ($rule !== null ? (int)rulesText($rule, 'EndPadding') : 0),
					'Level' => '');
			}
		}
		usort($airings, function($a, $b) {
			$d = (int)rulesText($a['Episode'], 'StartTime') - (int)rulesText($b['Episode'], 'StartTime');
			return $d != 0 ? $d : strnatcasecmp(rulesText($a['Episode'], 'Title'), rulesText($b['Episode'], 'Title'));
		});

		$periods = $tuners > 0 ? upcomingConflicts($airings, $tuners, $reserve, $backToBack) : array();
		$busy = upcomingDayBusy($airings, $backToBack, $dayStarts);

		$days = array();
		for ($d = 0; $d < UPCOMING_DAYS; $d++) {
			$days[$d] = array('Start' => $dayStarts[$d], 'Airings' => array(), 'Periods' => array(),
				'Peak' => $busy[$d]['Peak'], 'Busiest' => $busy[$d]['Busiest']);
		}
		$dayOf = function($time) use ($dayStarts) {
			for ($d = UPCOMING_DAYS - 1; $d > 0; $d--) {
				if ($time >= $dayStarts[$d]) {
					return $d;
				}
			}
			return 0;   // (on now - started before today)
		};
		foreach ($airings as $i => $airing) {
			$days[$dayOf((int)rulesText($airing['Episode'], 'StartTime'))]['Airings'][] = $i;
		}
		foreach ($periods as $p => $period) {
			if ($period['From'] < $end) {
				$days[$dayOf(max($period['From'], $now))]['Periods'][] = $p;
			}
		}
		return array('Days' => $days, 'Airings' => $airings, 'Periods' => $periods);
	}

	/*
	 * The times the recordings that will record need more tuners than are free.
	 * Each recording needs a tuner from its start (less the start padding) to its
	 * end (plus the end padding). Recordings on the same channel that run into each
	 * other share a tuner - the record engine carries on with the tuner it has -
	 * unless $backToBack (the setting for when it doesn't) gives each its own.
	 * Marks each airing's Level, and returns the periods (see upcomingSchedule).
	 */
	function upcomingConflicts(&$airings, $tuners, $reserve, $backToBack) {
		$free = max(0, $tuners - max(0, $reserve));
		$uses = upcomingTunerUses($airings, $backToBack);
		$events = upcomingTunerEvents($uses);
		$periods = array();
		$active = array();
		$current = null;
		foreach ($events as $event) {
			list($time, $change, $u) = $event;
			if ($change > 0) {
				$active[$u] = true;
			} else {
				unset($active[$u]);
			}
			$need = count($active);
			if ($need > $free) {
				if ($current === null) {
					$current = array('From' => $time, 'To' => $time, 'Need' => $need, 'Uses' => array());
				}
				$current['Need'] = max($current['Need'], $need);
				foreach ($active as $a => $x) {
					$current['Uses'][$a] = true;
				}
			} elseif ($current !== null) {
				$current['To'] = $time;
				$periods[] = $current;
				$current = null;
			}
		}

		$result = array();
		foreach ($periods as $period) {
			$level = $period['Need'] > $tuners ? 'likely' : 'possible';
			$list = array();
			foreach (array_keys($period['Uses']) as $u) {
				foreach ($uses[$u][2] as $i) {
					// only the recordings that overlap the period
					if ($airings[$i]['From'] < $period['To'] && $airings[$i]['To'] > $period['From']) {
						$list[] = $i;
						if ($airings[$i]['Level'] != 'likely') {
							$airings[$i]['Level'] = $level;
						}
					}
				}
			}
			sort($list);
			$result[] = array('From' => $period['From'], 'To' => $period['To'], 'Need' => $period['Need'],
				'Level' => $level, 'Airings' => $list);
		}
		return $result;
	}

	/*
	 * How busy the tuners are. Each airing that will record gets 'Tuners' - the most
	 * tuners in use at once while it records (itself included). Each day gets
	 * array('Peak' => the most tuners in use at once, 'Busiest' => list of
	 * array('From', 'To', 'Airings' => indexes) - the times the peak is reached).
	 * $dayStarts are the midnights (one more than the days, the last ends the last
	 * day). A recording that runs past midnight counts on both days.
	 */
	function upcomingDayBusy(&$airings, $backToBack, $dayStarts) {
		$days = count($dayStarts) - 1;
		$uses = upcomingTunerUses($airings, $backToBack);
		$events = upcomingTunerEvents($uses);

		// the stretches between events, with the uses active in each
		$segments = array();
		$active = array();
		foreach ($events as $n => $event) {
			if ($event[1] > 0) {
				$active[$event[2]] = true;
			} else {
				unset($active[$event[2]]);
			}
			if (count($active) && isset($events[$n + 1]) && $events[$n + 1][0] > $event[0]) {
				$segments[] = array($event[0], $events[$n + 1][0], array_keys($active));
			}
		}

		foreach ($airings as $i => $airing) {
			$airings[$i]['Tuners'] = 0;
		}
		$busy = array();
		for ($d = 0; $d < $days; $d++) {
			$busy[$d] = array('Peak' => 0, 'Busiest' => array());
		}
		foreach ($segments as $seg) {
			$count = count($seg[2]);
			foreach ($seg[2] as $u) {
				foreach ($uses[$u][2] as $i) {
					if ($airings[$i]['From'] < $seg[1] && $airings[$i]['To'] > $seg[0]) {
						$airings[$i]['Tuners'] = max($airings[$i]['Tuners'], $count);
					}
				}
			}
			for ($d = 0; $d < $days; $d++) {
				if ($seg[0] >= $dayStarts[$d + 1] || $seg[1] <= $dayStarts[$d]) {
					continue;
				}
				if ($count > $busy[$d]['Peak']) {
					$busy[$d] = array('Peak' => $count, 'Busiest' => array());
				}
				if ($count < $busy[$d]['Peak']) {
					continue;
				}
				// the recordings in this stretch, joined to the last stretch when it carries on from it
				$list = array();
				foreach ($seg[2] as $u) {
					foreach ($uses[$u][2] as $i) {
						if ($airings[$i]['From'] < $seg[1] && $airings[$i]['To'] > $seg[0]) {
							$list[] = $i;
						}
					}
				}
				$last = count($busy[$d]['Busiest']) - 1;
				if ($last >= 0 && $busy[$d]['Busiest'][$last]['To'] == $seg[0]) {
					$busy[$d]['Busiest'][$last]['To'] = $seg[1];
					$busy[$d]['Busiest'][$last]['Airings'] = array_values(array_unique(array_merge($busy[$d]['Busiest'][$last]['Airings'], $list)));
				} else {
					$busy[$d]['Busiest'][] = array('From' => $seg[0], 'To' => $seg[1], 'Airings' => $list);
				}
			}
		}
		foreach ($busy as $d => $b) {
			foreach ($b['Busiest'] as $p => $period) {
				sort($busy[$d]['Busiest'][$p]['Airings']);
			}
		}
		return $busy;
	}

	// the starts and ends of the tuner uses, in time order - an end before a start at the same time
	function upcomingTunerEvents($uses) {
		$events = array();
		foreach ($uses as $u => $use) {
			$events[] = array($use[0], 1, $u);
			$events[] = array($use[1], -1, $u);
		}
		usort($events, function($a, $b) { return ($a[0] != $b[0]) ? $a[0] - $b[0] : $a[1] - $b[1]; });
		return $events;
	}

	/*
	 * What holds a tuner - array(from, to, airing indexes) for the airings that will
	 * record. Recordings on the same channel that run into each other share one,
	 * unless $backToBack.
	 */
	function upcomingTunerUses($airings, $backToBack) {
		$uses = array();
		$byChannel = array();
		foreach ($airings as $i => $airing) {
			if ($airing['Status'] != 'will') {
				continue;
			}
			if ($backToBack || $airing['Channel'] == '') {
				$uses[] = array($airing['From'], $airing['To'], array($i));
			} else {
				$byChannel[$airing['Channel']][] = $i;
			}
		}
		foreach ($byChannel as $list) {
			usort($list, function($a, $b) use ($airings) { return $airings[$a]['From'] - $airings[$b]['From']; });
			$use = null;
			foreach ($list as $i) {
				if ($use !== null && $airings[$i]['From'] <= $use[1]) {
					$use[1] = max($use[1], $airings[$i]['To']);
					$use[2][] = $i;
				} else {
					if ($use !== null) {
						$uses[] = $use;
					}
					$use = array($airings[$i]['From'], $airings[$i]['To'], array($i));
				}
			}
			if ($use !== null) {
				$uses[] = $use;
			}
		}
		return $uses;
	}

	// a link to the Settings page (Reserve Tuners for Live TV is there)
	function upcomingSettingsLink() {
		return "<a href='#' class='up_settings_link' onclick='document.querySelector(\"a.tablink.settings_page\").click(); return false;'>Settings</a>";
	}

	// "Sat" and "28 Nov" (or "Nov 28") for a day's bar
	function upcomingDayLabel($start) {
		return array(date('D', $start), date(dvruiMonthFirst() ? 'M j' : 'j M', $start));
	}

	function upcomingPageHtml($sched, $data, $tuners, $reserve) {
		$now = time();
		$counts = array('will' => 0, 'possible' => 0, 'likely' => 0);
		foreach ($sched['Airings'] as $airing) {
			if ($airing['Status'] == 'will') {
				$counts['will']++;
				if ($airing['Level'] != '') {
					$counts[$airing['Level']]++;
				}
			}
		}

		// header - totals, tuners, when the guide was read
		$h = "<div id='upcoming_header'><span class='upcoming_header_text'><b>" . $counts['will'] . ' recording'
			. ($counts['will'] == 1 ? '' : 's') . "</b> in the next " . UPCOMING_DAYS . " days";
		if ($tuners > 0) {
			$h .= ' &middot; ' . $counts['likely'] . ' in likely conflicts &middot; ' . $counts['possible'] . ' in possible conflicts'
				. ' &middot; ' . $tuners . ' tuner' . ($tuners == 1 ? '' : 's')
				. ($reserve > 0 ? ' (' . min($reserve, $tuners) . ' Reserved for Live TV - see ' . upcomingSettingsLink() . ')' : '');
		}
		$h .= " &middot; guide read at " . date('H:i', (int)$data['Time']) . "</span>"
			. "<span class='upcoming_legend'>"
			. "<span class='up_key up_will'></span>Will record"
			. "<span class='up_key up_possible'></span>Possible conflict"
			. "<span class='up_key up_likely'></span>Likely conflict</span></div>";

		$warnings = array();
		if ($tuners == 0) {
			$warnings[] = 'No HDHomeRun tuners were found, so the conflicts can\'t be worked out.';
		}
		if (count($data['Failed'])) {
			$warnings[] = 'The upcoming airings of ' . count($data['Failed']) . ' series couldn\'t be read from the SiliconDust servers, so they are missing - press Reload to try again.';
		}
		if (count($data['EnginesFailed'])) {
			$warnings[] = 'The recordings on ' . implode(', ', $data['EnginesFailed']) . ' couldn\'t be read, so episodes already recorded there may show as will record.';
		}

		// the bars, one for each day
		$max = 1;
		$dayCounts = array();
		foreach ($sched['Days'] as $d => $day) {
			$c = array('will' => 0, 'possible' => 0, 'likely' => 0, 'wont' => 0);
			foreach ($day['Airings'] as $i) {
				$airing = $sched['Airings'][$i];
				if ($airing['Status'] != 'will') {
					$c['wont']++;
				} elseif ($airing['Level'] != '') {
					$c[$airing['Level']]++;
				} else {
					$c['will']++;
				}
			}
			$dayCounts[$d] = $c;
			$max = max($max, $c['will'] + $c['possible'] + $c['likely']);
		}
		$chart = "<div id='upcoming_chart' role='group' aria-label='Recordings each day - pick a day to see it'>";
		foreach ($sched['Days'] as $d => $day) {
			$c = $dayCounts[$d];
			list($dayName, $date) = upcomingDayLabel($day['Start']);
			$total = $c['will'] + $c['possible'] + $c['likely'];
			$peak = (int)$day['Peak'];
			$tip = array($total . ' will record');
			if ($c['likely']) {
				$tip[] = $c['likely'] . ' in likely conflicts';
			}
			if ($c['possible']) {
				$tip[] = $c['possible'] . ' in possible conflicts';
			}
			if ($c['wont']) {
				$tip[] = $c['wont'] . " won't record";
			}
			if ($total > 0) {
				// the most tuners the recordings need at once that day
				$tip[] = $tuners > 0 ? $peak . ' of ' . $tuners . ' tuners in use'
					: $peak . ' tuner' . ($peak == 1 ? '' : 's') . ' in use';
			}
			$label = $dayName . ' ' . $date . ': ' . implode(', ', $tip);
			$chart .= "<button type='button' class='up_day" . ($d == 0 ? ' up_today' : '') . "' data-day='" . $d . "'"
				. " onclick='selectUpcomingDay(" . $d . ")' aria-label='" . htmlspecialchars($label, ENT_QUOTES) . "'>"
				. "<span class='up_tip' aria-hidden='true'><b>" . htmlspecialchars($dayName . ' ' . $date) . "</b>"
				. implode('', array_map(function($t) { return '<br/>' . htmlspecialchars($t); }, $tip)) . "</span>"
				. "<span class='up_count'>" . ($total > 0 ? $total . " <span class='up_peak'>(" . $peak . ")</span>" : '') . "</span>"
				. "<span class='up_bar'>";
			// stacked from the bottom: will record, possible, likely
			foreach (array('likely', 'possible', 'will') as $kind) {
				if ($c[$kind] > 0) {
					$chart .= "<span class='up_seg up_" . $kind . "' style='height:" . round(100 * $c[$kind] / $max, 2) . "%'></span>";
				}
			}
			$chart .= "</span><span class='up_label'><span class='up_dayname'>" . htmlspecialchars($dayName) . "</span>"
				. "<span class='up_date'>" . htmlspecialchars($date) . "</span></span></button>";
		}
		$chart .= "</div>";

		// a section for each day - the page shows the one picked
		$details = '';
		foreach ($sched['Days'] as $d => $day) {
			$details .= upcomingDayHtml($d, $day, $sched, $tuners, $reserve);
		}
		$top = $h;
		foreach ($warnings as $warning) {
			$top .= "<p class='re_none upcoming_warning'>" . htmlspecialchars($warning) . "</p>";
		}
		return $top . $chart . dvruiVScroller('upcoming_scroller', "id='upcoming_days'", 'tr, .up_period', $details);
	}

	function upcomingDayHtml($d, $day, $sched, $tuners, $reserve) {
		$free = max(0, $tuners - max(0, $reserve));
		$h = "<div class='up_detail' data-day='" . $d . "' hidden>"
			. "<h4 class='up_detail_title'>" . htmlspecialchars(date('l', $day['Start']) . ' '
				. date(dvruiMonthFirst() ? 'F j' : 'j F', $day['Start'])) . "</h4>";
		if (count($day['Airings']) == 0) {
			$h .= "<p class='re_note'>Nothing the rules record airs this day.</p>";
		} else {
			// when the most tuners are in use (from 2) - those recordings are outlined in the list
			$busyRows = array();
			if ($day['Peak'] >= 2) {
				$times = array();
				$level = 'will';   // the worst of them - the colour of the line
				foreach ($day['Busiest'] as $period) {
					$names = array();
					foreach ($period['Airings'] as $i) {
						$busyRows[$i] = true;
						$rowLevel = $sched['Airings'][$i]['Level'];
						if ($rowLevel == 'likely' || ($rowLevel == 'possible' && $level == 'will')) {
							$level = $rowLevel;
						}
						$names[] = rulesText($sched['Airings'][$i]['Episode'], 'Title');
					}
					$times[] = "<span class='up_busy_time'>" . htmlspecialchars(upcomingSpan($period['From'], $period['To'])) . "</span> "
						. htmlspecialchars(implode(', ', array_unique($names)));
				}
				$h .= "<p class='up_busy up_busy_" . $level . "'><span class='up_busy_count'>" . $day['Peak'] . ($tuners > 0 ? ' of ' . $tuners : '')
					. " tuners in use</span> " . implode(' &middot; ', $times) . " <span class='re_dim'>(outlined below)</span></p>";
			}
			$h .= "<div class='re_upcoming_list up_list'><table><thead><tr><th>Time</th><th>Channel</th><th>Show</th>"
				. "<th class='up_tuners' title='The most tuners in use while it records (with the padding), itself included'>Tuners</th>"
				. "<th>Recording</th></tr></thead><tbody>";
			foreach ($day['Airings'] as $i) {
				$h .= upcomingAiringRow($sched['Airings'][$i], isset($busyRows[$i]));
			}
			$h .= "</tbody></table></div>";
		}

		$h .= "<div class='up_conflicts_title'>Conflicts</div>";
		if ($tuners == 0) {
			$h .= "<p class='re_note'>No tuners were found, so the conflicts can't be worked out.</p>";
		} elseif (count($day['Periods']) == 0) {
			$h .= "<p class='re_note'>No conflicts - the recordings never need more than the " . $free . " free tuner" . ($free == 1 ? '' : 's')
				. ($reserve > 0 ? " (" . $tuners . " tuners, " . min($reserve, $tuners) . " Reserved for Live TV - see " . upcomingSettingsLink() . ")" : '') . ".</p>";
		} else {
			foreach ($day['Periods'] as $p) {
				$period = $sched['Periods'][$p];
				$likely = $period['Level'] == 'likely';
				$h .= "<div class='up_period up_period_" . $period['Level'] . "'>"
					. "<div class='up_period_head'><span class='up_period_time'>" . htmlspecialchars(upcomingSpan($period['From'], $period['To'])) . "</span>"
					. "<span class='up_period_level'>" . ($likely ? 'Likely conflict' : 'Possible conflict') . "</span>"
					. "<span class='up_period_need'>Needs <b>" . $period['Need'] . "</b> tuner" . ($period['Need'] == 1 ? '' : 's')
					. " &middot; " . $tuners . " available" . ($reserve > 0 ? " (" . $free . " with " . min($reserve, $tuners) . " Reserved for Live TV - see " . upcomingSettingsLink() . ")" : '')
					. "</span></div>"
					. "<p class='up_period_note'>" . ($likely
						? 'More recordings than tuners - the lowest priority rules won\'t record.'
						: 'Recording these leaves ' . max(0, $tuners - $period['Need']) . ' tuner' . ($tuners - $period['Need'] == 1 ? '' : 's')
							. ' for live TV - fewer than the ' . min($reserve, $tuners) . ' wanted.') . "</p><ul>";
				foreach ($period['Airings'] as $i) {
					$airing = $sched['Airings'][$i];
					$e = $airing['Episode'];
					$h .= "<li><span class='up_period_ep_time'>" . htmlspecialchars(upcomingSpan($airing['From'], $airing['To'])) . "</span> "
						. htmlspecialchars(upcomingShowName($e)) . " <span class='re_dim'>(" . htmlspecialchars(upcomingChannelName($e)) . ")</span></li>";
				}
				$h .= "</ul></div>";
			}
		}
		return $h . "</div>";
	}

	// $busy - one of the recordings when the most tuners are in use that day
	function upcomingAiringRow($airing, $busy = false) {
		$e = $airing['Episode'];
		$will = $airing['Status'] == 'will';
		if ($will) {
			$levels = array('' => array('up_will', 'Will record'), 'possible' => array('up_possible', 'Will record - possible conflict'),
				'likely' => array('up_likely', 'Will record - likely conflict'));
			list($class, $text) = $levels[$airing['Level']];
			$cell = "<span class='up_key " . $class . "'></span>" . htmlspecialchars($text);
		} else {
			$cell = htmlspecialchars($airing['Why']);
		}
		$episode = trim(rulesText($e, 'EpisodeNumber') . ' ' . rulesText($e, 'EpisodeTitle'));
		$image = rulesText($e, 'ImageURL');
		return "<tr class='up_row" . ($will ? '' : ' up_wont') . ($busy ? ' up_busy_row up_busy_' . ($airing['Level'] != '' ? $airing['Level'] : 'will') : '') . "'>"
			. "<td class='re_when'>" . htmlspecialchars(upcomingSpan((int)rulesText($e, 'StartTime'), (int)rulesText($e, 'EndTime'))) . "</td>"
			. "<td class='re_ch'><div class='up_channel'>" . upcomingChannelLogo($e)
			. "<span>" . htmlspecialchars(upcomingChannelName($e)) . "</span></div></td>"
			. "<td class='re_ep'><div class='up_show'><img class='nr_thumb' loading='lazy' alt='' src='"
			. htmlspecialchars($image != '' ? $image : './images/no-preview.png', ENT_QUOTES) . "'"
			. " onerror=\"this.onerror=null;this.src='./images/no-preview.png';\"/><span><b>" . htmlspecialchars(rulesText($e, 'Title')) . "</b>"
			. ($episode != '' ? " <span class='up_episode'>" . htmlspecialchars($episode) . "</span>" : '') . "</span></div></td>"
			. "<td class='up_tuners'>" . ($will && $airing['Tuners'] > 0 ? $airing['Tuners'] : '') . "</td>"
			. "<td class='up_status'>" . $cell . "</td></tr>";
	}

	function upcomingShowName($e) {
		$episode = trim(rulesText($e, 'EpisodeNumber') . ' ' . rulesText($e, 'EpisodeTitle'));
		return rulesText($e, 'Title') . ($episode != '' ? ' - ' . $episode : '');
	}

	// the channel logo from the guide, in a box the same size for every line (empty
	// when there is no logo, or it does not load) so the channel names line up
	function upcomingChannelLogo($e) {
		$logo = rulesText($e, 'ChannelImageURL');
		return "<span class='up_ch_logo'>" . ($logo != '' ? "<img loading='lazy' alt='' src='" . htmlspecialchars($logo, ENT_QUOTES) . "'"
			. " onerror=\"this.style.display='none'\"/>" : '') . "</span>";
	}

	function upcomingChannelName($e) {
		return trim(rulesText($e, 'ChannelNumber') . ' ' . rulesText($e, 'ChannelName'));
	}

	// "20:00-21:30", with the day when it ends on another day
	function upcomingSpan($from, $to) {
		$text = date('H:i', $from) . '-' . date('H:i', $to);
		if (date('Ymd', $from) !== date('Ymd', $to)) {
			$text .= ' (' . date('D', $to) . ')';
		}
		return $text;
	}
?>
