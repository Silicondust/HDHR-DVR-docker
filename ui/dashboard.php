<?php
/*
 * ui/dashboard.php
 *
 * Copyright (c) 2020 Rik Dunphy
 * Copyright (c) 2026 Silicondust USA Inc.
 * Released under the MIT License - see LICENSE
 */
	require_once("includes/dvrui_ajax.php");
	require_once("vars.php");
	require_once("statusmessage.php");
	require_once("includes/dvrui_common.php");
	require_once("includes/dvrui_recordengine_config.php");
	require_once("includes/dvrui_recordengine_logfile.php");
	require_once("includes/dvrui_recordengine_loglist.php");
	
	function openDashboard() {
		// prep
		ob_start();
		$tab = new DVRUI_AjaxResponse();

		//create output
		$serverConfig = new DVRUI_Engine_Config();
		$htmlStr  = dvruiTemplate('dashboard_page.html');
		$htmlStr = str_replace('<!-- dvrui_dashboard_server_ctrls -->',loadServerCtrlPane(),$htmlStr);
		$htmlStr = str_replace('<!-- dvrui_dashboard_server_params -->',loadServerParamPane($serverConfig),$htmlStr);
		$htmlStr = str_replace('<!-- dvrui_dashboard_storage -->',loadStoragePane($serverConfig),$htmlStr);
		$htmlStr = str_replace('<!-- dvrui_dashboard_hdhr -->',loadHDHRPane(),$htmlStr);
		$htmlStr = str_replace('<!-- dvrui_dashboard_logs -->',loadLogFilePane($serverConfig),$htmlStr);

		//get data
		$result = ob_get_contents();
		ob_end_clean();

	
		//display
		$tab->setHtml("dashboard_box", $htmlStr);
		$tab->output($result);
		return $tab->getString();
	}


	function loadServerCtrlPane() {
		$htmlStr  = dvruiTemplate('dashboard_ctrls.html');
		return $htmlStr;
	}
	
	/*
	 * Storage - the size and free space of the RecordPath, as the container sees it
	 * (the record engine reports the same), and roughly how many hours of recording
	 * the free space holds at typical bit rates
	 */
	function loadStoragePane($serverConfig) {
		$path = $serverConfig->configFileExists() ? (string)$serverConfig->getRecordPath() : '';
		$free = ($path != '' && @is_dir($path)) ? @disk_free_space($path) : false;
		$total = ($path != '' && @is_dir($path)) ? @disk_total_space($path) : false;
		return storagePaneHtml($path, $free, $total);
	}

	// roughly what each kind of video records at
	function storageRates() {
		return array(
			array('HEVC', '', 5),
			array('AVC', '', 10),
			array('MPEG-2', '', 15),
		);
	}

	function storagePaneHtml($path, $free, $total) {
		$h = "<div id='dashboard_storage' title='" . htmlspecialchars('RecordPath: ' . $path, ENT_QUOTES) . "'>"
			. "<div class='ds_title'>Storage</div>";
		if ($free === false || $total === false || $total <= 0) {
			return $h . "<p class='ds_unknown'>Unable to read the free space of the RecordPath"
				. ($path != '' ? " (" . htmlspecialchars($path) . ")" : '') . ".</p></div>";
		}
		$free = min((float)$free, (float)$total);
		$usedPct = (int)round(100 * ($total - $free) / $total);
		$level = ($usedPct >= 95) ? 'full' : (($usedPct >= 80) ? 'low' : 'ok');
		$h .= "<div class='ds_bar ds_" . $level . "' role='meter' aria-label='Storage used' aria-valuemin='0' aria-valuemax='100'"
			. " aria-valuenow='" . $usedPct . "'><div class='ds_used' style='width:" . $usedPct . "%'></div></div>"
			. "<div class='ds_sizes'><span class='ds_free'>" . storageSize($free) . "</span> free of " . storageSize($total)
			. " <span class='ds_pct'>(" . $usedPct . "% used)</span></div>"
			. "<table class='ds_hours'><caption>Enough space for...</caption>";
		foreach (storageRates() as $rate) {
			$hours = $free * 8 / ($rate[2] * 1000000) / 3600;
			$h .= "<tr><th scope='row'>" . htmlspecialchars($rate[0])
				. ($rate[1] != '' ? " <span class='ds_codec'>" . htmlspecialchars($rate[1]) . "</span>" : '')
				. " <span class='ds_rate'>" . $rate[2] . " Mbps</span></th>"
				. "<td>" . storageHours($hours) . "</td></tr>";
		}
		return $h . "</table></div>";
	}

	// 1.72 TB - in 1024s, like the record engine cards
	function storageSize($bytes) {
		$units = array('TB' => pow(1024, 4), 'GB' => pow(1024, 3), 'MB' => pow(1024, 2), 'KB' => 1024);
		foreach ($units as $unit => $size) {
			if ($bytes >= $size) {
				$n = $bytes / $size;
				return number_format($n, $n < 10 ? 2 : ($n < 100 ? 1 : 0)) . ' ' . $unit;
			}
		}
		return number_format($bytes) . ' bytes';
	}

	// 841 hours (35 days)
	function storageHours($hours) {
		if ($hours < 1) {
			return (int)round($hours * 60) . ' min';
		}
		$text = number_format(floor($hours)) . ' hour' . (floor($hours) == 1 ? '' : 's');
		if ($hours >= 48) {
			$text .= " <span class='ds_days'>(" . number_format(floor($hours / 24)) . " days)</span>";
		}
		return $text;
	}

	function loadServerParamPane($serverConfig) {
		$htmlStr  = dvruiTemplate('dashboard_params.html');
		if (!$serverConfig->configFileExists()) {
			return "ERROR: Can't Parse Config File: " . htmlspecialchars($serverConfig->getConfigFileName());
		}
		$params = array(
			// the engine sets the StorageID - shown, not edited
			'dvrui_config_file_name' => array('ro', 'Config File Location', $serverConfig->getConfigFileName()),
			'dvrui_config_recordpath_value' => array('path', 'RecordPath', $serverConfig->getRecordPath()),
			'dvrui_config_recordstreamsmax_value' => array('wr', 'RecordStreamsMax', $serverConfig->getRecordStreamsMax()),
			'dvrui_config_port_value' => array('wr', 'Port', $serverConfig->getServerPort()),
			'dvrui_config_storage_value' => array('ro', 'StorageID', $serverConfig->getStorageId()),
			'dvrui_config_beta' => array('wr', 'BetaEngine', $serverConfig->getBetaEngine()),
		);
		foreach ($params as $marker => $param) {
			list($kind, $name, $value) = $param;
			if ($kind == 'path') {
				$entry = recordPathEntryHtml((string)$value);
			} else {
				$entry = dvruiTemplate($kind == 'ro' ? 'dashboard_ctrls_entry_ro.html' : 'dashboard_ctrls_entry_wr.html');
				$entry = str_replace('<!-- dvrui_param_name -->', htmlspecialchars($name, ENT_QUOTES), $entry);
				$entry = str_replace('<!-- dvrui_param_value -->', htmlspecialchars((string)$value, ENT_QUOTES), $entry);
			}
			$htmlStr = str_replace('<!-- ' . $marker . ' -->', $entry, $htmlStr);
		}
		return $htmlStr;
	}

	/*
	 * RecordPath - a drop-down that browses the container's folders (see
	 * browseFolders and toggleRecordPath in the page's script). Picking a folder
	 * fills it in; the update button saves it with the other parameters.
	 */
	function recordPathEntryHtml($path) {
		return "<div id='server_cfg_entry'><div id='server_params_text'>"
			. "<div id='server_param_name'>RecordPath</div>"
			. "<div id='server_param_detail' class='rp_detail'>"
			. "<button type='button' class='server_param rp_field' id='RecordPath' data-path='" . htmlspecialchars($path, ENT_QUOTES) . "'"
			. " aria-haspopup='dialog' aria-expanded='false' title='Choose the folder the record engine records to'"
			. " onclick='toggleRecordPath()'><span class='rp_value'>" . htmlspecialchars($path) . "</span>"
			. "<span class='rp_caret' aria-hidden='true'>&#x25BE;</span></button>"
			. "<div id='rp_panel' class='rp_panel' role='dialog' aria-label='Choose the RecordPath' hidden></div>"
			. "</div></div></div>";
	}

	// folders not worth showing at the top - they aren't real folders
	function recordPathHidden() {
		return array('/proc', '/sys', '/dev', '/run');
	}

	/* /a/b/../c/ => /a/c - without following links, so /HDHomeRunDVR/recordings
	 * stays as it is rather than becoming /dvrrec */
	function recordPathNormal($path) {
		$parts = array();
		foreach (explode('/', str_replace('\\', '/', (string)$path)) as $part) {
			if ($part === '' || $part === '.') {
				continue;
			}
			if ($part === '..') {
				array_pop($parts);
			} else {
				$parts[] = $part;
			}
		}
		return '/' . implode('/', $parts);
	}

	/*
	 * The folder browser for the RecordPath drop-down - the folders in $path (or
	 * the nearest folder above it that exists), with a link for each folder above
	 * it, and a warning if it isn't on a volume (recordings there would be lost
	 * when the container is recreated)
	 */
	function browseFolders($path = '') {
		$tab = new DVRUI_AjaxResponse();
		$path = recordPathNormal(trim((string)$path) == '' ? '/HDHomeRunDVR/recordings' : $path);
		while ($path != '/' && !@is_dir($path)) {
			$path = recordPathNormal(dirname($path));
		}
		$tab->setHtml('rp_panel', browseFoldersHtml($path, recordPathFolders($path)));
		return $tab->getString();
	}

	/* the folders in $path, sorted (null if it can't be read) */
	function recordPathFolders($path) {
		$names = @scandir($path);
		if ($names === false) {
			return null;
		}
		$folders = array();
		foreach ($names as $name) {
			if ($name === '' || $name[0] == '.') {
				continue;
			}
			$full = rtrim($path, '/') . '/' . $name;
			if (@is_dir($full) && !in_array($full, recordPathHidden())) {
				$folders[] = $name;
			}
		}
		natcasesort($folders);
		return array_values($folders);
	}

	/* is $path on a volume (a mount other than the container's own /) */
	function recordPathOnVolume($path) {
		if (!function_exists('diagReadMounts') || !@is_readable('/proc/mounts')) {
			return true;	// can't tell - don't warn
		}
		$real = @realpath($path);
		$mount = diagMountFor(diagReadMounts(), $real !== false ? $real : $path);
		$f = explode(' ', $mount);
		return !(count($f) >= 2 && $f[1] == '/');
	}

	function browseFoldersHtml($path, $folders) {
		$attr = function($p) { return " data-path='" . htmlspecialchars($p, ENT_QUOTES) . "'"; };
		// the path, each folder in it a link to go back up to it
		$h = "<div class='rp_crumbs'><button type='button' class='rp_crumb" . ($path == '/' ? ' rp_here' : '') . "'"
			. $attr('/') . " onclick='rpOpen(this)'>/</button>";
		$sofar = '';
		$parts = array_values(array_filter(explode('/', $path), 'strlen'));
		foreach ($parts as $i => $part) {
			$sofar .= '/' . $part;
			$h .= ($i > 0 ? "<span class='rp_sep'>/</span>" : '')
				. "<button type='button' class='rp_crumb" . ($i == count($parts) - 1 ? ' rp_here' : '') . "'" . $attr($sofar)
				. " onclick='rpOpen(this)'>" . htmlspecialchars($part) . "</button>";
		}
		$h .= "</div>";
		if (!recordPathOnVolume($path)) {
			$h .= "<p class='rp_warn'>This folder is inside the container, not on a volume - recordings here would be lost"
				. " when the container is recreated. Use the recordings volume (/dvrrec) or another volume.</p>";
		}
		$h .= "<ul class='rp_list'>";
		if ($path != '/') {
			$h .= "<li><button type='button' class='rp_dir rp_up'" . $attr(recordPathNormal(dirname($path)))
				. " onclick='rpOpen(this)'><span class='rp_icon' aria-hidden='true'>&#x2191;</span>Up a folder</button></li>";
		}
		if ($folders === null) {
			$h .= "<li class='rp_none'>Unable to read this folder.</li>";
		} elseif (count($folders) == 0) {
			$h .= "<li class='rp_none'>No folders in here.</li>";
		}
		foreach ((array)$folders as $name) {
			$h .= "<li><button type='button' class='rp_dir'" . $attr(rtrim($path, '/') . '/' . $name) . " onclick='rpOpen(this)'>"
				. "<span class='rp_icon' aria-hidden='true'>&#x1F4C1;</span>" . htmlspecialchars($name) . "</button></li>";
		}
		$h .= "</ul><div class='rp_actions'>"
			. "<button type='button' class='modal_button rp_volume'" . $attr('/HDHomeRunDVR/recordings')
			. " title='/HDHomeRunDVR/recordings - the recordings volume (/dvrrec)' onclick='rpOpen(this)'>Recordings volume</button>"
			. "<button type='button' class='modal_button' onclick='closeRecordPath()'>Cancel</button>"
			. "<button type='button' class='modal_button rp_use'" . $attr($path) . " onclick='rpUse(this)'>Use this folder</button>"
			. "</div>";
		return $h;
	}
	
	function loadHDHRPane() {
		// Discover HDHR Devices
		$hdhr = new DVRUI_HDHRjson();
		
		// Process Devices
		$devices =  $hdhr->device_count();
		$hdhr_data = '';
		for ($i=0; $i < $devices; $i++) {
			$hdhrEntry = dvruiTemplate('hdhrlist_entry.html');
			$hdhr_device_data = "<a href=" . $hdhr->get_device_baseurl($i) . ">" . $hdhr->get_device_id($i) . "</a>";
			// the image and the channels open the Tuner page (see openTuner)
			$openTuner = "openTuner(event, '" . htmlspecialchars(addslashes((string)$hdhr->get_device_id($i)), ENT_QUOTES) . "')";
			$hdhr_lineup_data = "<a href='#' onclick=\"" . $openTuner . "\" title='Show the tuner and its channels'>"
				. $hdhr->get_device_channels($i) . " Channels</a>";
			$hdhrEntry = str_replace('<!--hdhr_img_link-->', " class='hdhr_img_link' title='Show the tuner and its channels' onclick=\"" . $openTuner . "\"", $hdhrEntry);
			$hdhr_name_data = str_replace("HDHomeRun", "HDHomeRun <br>", $hdhr->get_device_modelname($i));
			$hdhrEntry = str_replace('<!--hdhr_device-->',$hdhr_device_data,$hdhrEntry);
			$hdhrEntry = str_replace('<!--hdhr_channels-->',$hdhr_lineup_data,$hdhrEntry);
			$hdhrEntry = str_replace('<!--hdhr_model-->',$hdhr_name_data,$hdhrEntry);
			$hdhrEntry = str_replace('<!--hdhr_tuners-->',$hdhr->get_device_tuners($i) . ' tuners',$hdhrEntry);
			$hdhrEntry = str_replace('<!--hdhr_firmware_name-->',$hdhr->get_device_fwname($i),$hdhrEntry);
			$hdhrEntry = str_replace('<!--hdhr_firmware_ver-->',$hdhr->get_device_firmware($i),$hdhrEntry);
			$hdhrEntry = str_replace('<!--hdhr_image-->',$hdhr->get_device_image($i),$hdhrEntry);
			$hdhr_data .= $hdhrEntry ;	
		}

		// Process Engines - the engine in this container is highlighted
		$serverConfig = new DVRUI_Engine_Config();
		$myStorageID = $serverConfig->getStorageId();
		$engines =  $hdhr->engine_count();
		for ($i=0; $i < $engines; $i++) {
			$hdhrEntry = dvruiTemplate('enginelist_entry.html');
			$isLocal = (strcasecmp($hdhr->get_engine_storageId($i), $myStorageID) == 0);
			$hdhrEntry = str_replace('<!--hdhr_local_class-->', $isLocal ? ' hdhr_entry_local' : '', $hdhrEntry);
			$hdhrEntry = str_replace('<!--hdhr_local_title-->', $isLocal ? " title='Local record engine (this container)'" : '', $hdhrEntry);
			$hdhr_device_data = "<a href=" . $hdhr->get_engine_baseurl($i) . ">" . $hdhr->get_engine_id($i) . "</a>";
			$hdhr_storage_url = "<a href=" . $hdhr->get_engine_storageUrl($i) . ">" . $hdhr->get_engine_storageUrl($i) . "</a>";
			$hdhr_name_data = str_replace("HDHomeRun", "HDHomeRun <br>", $hdhr->get_engine_modelname($i));
			$hdhrEntry = str_replace('<!--hdhr_device-->',$hdhr_device_data,$hdhrEntry);
			$hdhrEntry = str_replace('<!--hdhr_model-->',$hdhr_name_data,$hdhrEntry);
			$hdhrEntry = str_replace('<!--hdhr_firmware-->',$hdhr->get_engine_firmware($i),$hdhrEntry);
			// an engine doesn't always report its free space (e.g. RecordStreamsMax=0) - for
			// the one in this container it's the free space of its RecordPath
			$localFree = null;
			if ($isLocal && !$hdhr->engine_reports_freespace($i)) {
				$path = (string)$serverConfig->getRecordPath();
				$free = ($path != '' && @is_dir($path)) ? @disk_free_space($path) : false;
				$localFree = ($free === false) ? null : $free;
			}
			$hdhrEntry = str_replace('<!--hdhr_freespace-->',$hdhr->get_engine_freespace($i, $localFree),$hdhrEntry);
			// clicking the engine image opens Recordings filtered to this engine (matched by StorageID)
			// - only in the full UI, the minimal one has no Recordings page
			$imgLink = dvruiFullUI() ? " class='hdhr_img_link' title='Show recordings on this engine' onClick=\"openEngineRecordings(event, '"
				. htmlspecialchars(addslashes($hdhr->get_engine_storageId($i)), ENT_QUOTES) . "')\"" : '';
			$hdhrEntry = str_replace('<!--hdhr_img_link-->',$imgLink,$hdhrEntry);
			$hdhrEntry = str_replace('<!--hdhr_storageid-->',$hdhr->get_engine_storageId($i),$hdhrEntry);
			$hdhrEntry = str_replace('<!--hdhr_storageurl-->',$hdhr_storage_url,$hdhrEntry);
			$hdhrEntry = str_replace('<!--hdhr_image-->',$hdhr->get_engine_image($i),$hdhrEntry);
			$hdhr_data .= $hdhrEntry ;	
		}

		return $hdhr_data;
	}
	
	function loadLogFilePane($serverConfig) {
		$htmlStr =  dvruiTemplate('dashboard_logs.html');
		$loglist = buildLogFileList($serverConfig->getRecordPath());
		$htmlStr =  str_replace('<!-- dvrui_loglist -->', $loglist, $htmlStr);
		return $htmlStr;
	}

	function buildLogFileList($logPath) {
		error_log("*** Building Log File List ***");
		$listStr = '';
		$logPathlist = array();
		if (strpos($logPath, ';') !== false) {
			// have multiple entries
			$logPathlist = explode(';',$logPath);
		} else {
			$logPathlist[0] = $logPath;
		}
		
		$logListEntry = dvruiTemplate('loglist_entry.html');
		$listStr = '<ul>';
		foreach ($logPathlist as $path) {
			if ($path != 'null') {
				$logList = new DVRUI_Engine_LogList($path);
				if ($logList->pathExists()) {
					for ($i = $logList->getListLength() - 1 ; $i >= 0 ; $i--) {
						$logfile = basename($logList->getNextLogFile($i),'.log');
						$logfullname = $logList->getNextLogFile($i);
						// show a readable date - the yyyymmdd file name is kept as the tooltip
						$logEntry = str_replace('<!--logfile-name -->',htmlspecialchars(dvruiLogDate($logfile)),$logListEntry);
						$logEntry = str_replace('<!--logfile-title -->',htmlspecialchars($logfile, ENT_QUOTES),$logEntry);
						$logEntry = str_replace('<!--logfile-fname -->',$logfullname,$logEntry);
						$listStr .= $logEntry;
					}
				} else {
					$listStr = "ERROR: recording path is invalid";
					error_log("ERROR: recording path is invalid");
				}
			} 
		}
		$listStr .= '</ul>';
		return $listStr;
	}

	/* Command bar above the log entries - a check box per log type in the file
	 * (with its count) to show/hide that type, and one to select/unselect all.
	 * Types are alphabetical, with 'Other' (lines without a type) last. */
	function logFilterBar($typeCounts, $typeClasses) {
		if (count($typeCounts) == 0) {
			return '';
		}
		$keys = array_keys($typeCounts);
		usort($keys, function($a, $b) {
			if ($a == 'Other' || $b == 'Other') {
				return ($a == 'Other') - ($b == 'Other');
			}
			return strcasecmp($a, $b);
		});
		$bar = "<label class='logfilter_all'><input type='checkbox' id='logfilter_all' checked"
			. " onclick='selectAllLogTypes(this.checked)'/>All</label>";
		foreach ($keys as $key) {
			$bar .= "<label class='logfilter_type " . $typeClasses[$key] . "'>"
				. "<input type='checkbox' class='logfilter_check' value='" . $key . "' checked"
				. " onclick='filterLogTypes()'/>" . $key
				. " <span class='logfilter_count'>(" . $typeCounts[$key] . ")</span></label>";
		}
		return $bar;
	}

	/* The strip above the filter bar - the log file's full path, and a button to
	 * download it (only the log types switched on, when some are switched off) */
	function logFileNameBar($filename) {
		return "<span class='logfile_path' title='" . htmlspecialchars($filename, ENT_QUOTES) . "'>"
			. htmlspecialchars($filename) . "</span>"
			. "<button type='button' class='logfile_download' data-file='" . htmlspecialchars($filename, ENT_QUOTES) . "'"
			. " title='Download the log file' onclick='downloadLogFile(this)'>"
			. "<svg viewBox='0 0 24 24' width='15' height='15' aria-hidden='true'><path fill='none' stroke='currentColor'"
			. " stroke-width='2' stroke-linecap='round' stroke-linejoin='round' d='M12 3v12m-5-5 5 5 5-5M4 20h16'/></svg>"
			. "<span class='logfile_download_label'>Download</span></button>";
	}

	function getLogFile($filename) {
		error_log("*** Parsing Log File ***");
		// prep
		ob_start();
		$tab = new DVRUI_AjaxResponse();
		$configFile = new DVRUI_Engine_Config();

		//create output
		$logfile = new DVRUI_Engine_LogFile($filename);
		$logEntry = dvruiTemplate('logfile_entry.html');
		$htmlStr = '';
		$typeCounts = array();    // filter key => number of entries
		$typeClasses = array();   // filter key => colour class

		for ($i=0; $i < $logfile->getNumEntry(); $i++) {
			$entry = $logfile->getEntryAt($i);
			$entryStr = str_replace('<!--log-time-->',$entry['Timestamp'],$logEntry);

			if ($logfile->isTypeError($i)) {
				$typeClass = 'logTypeError';
			} else if ($logfile->isTypeStatus($i)) {
				$typeClass = 'logTypeStatus';
			} else if ($logfile->isTypePlayback($i)) {
				$typeClass = 'logTypePlayback';
			} else if ($logfile->isTypeRecording($i)) {
				$typeClass = 'logTypeRecording';
			} else if ($logfile->isTypeRecorded($i)) {
				$typeClass = 'logTypeRecorded';
			} else {
				$typeClass = 'logTypeInfo';
			}
			$entryStr = str_replace('<!--logtype-class-->',$typeClass,$entryStr);

			// filter key - the type without its colon, lines without one are 'Other'
			$typeKey = preg_replace('/[^A-Za-z0-9]/', '', $entry['Type']);
			if ($typeKey == '') {
				$typeKey = 'Other';
			}
			if (!isset($typeCounts[$typeKey])) {
				$typeCounts[$typeKey] = 0;
				$typeClasses[$typeKey] = $typeClass;
			}
			$typeCounts[$typeKey]++;
			$entryStr = str_replace('<!--log-typekey-->',$typeKey,$entryStr);

			$entryStr = str_replace('<!--log-type-->',$entry['Type'],$entryStr);
			$entryStr = str_replace('<!--logsubtype-class-->','',$entryStr);
			$entryStr = str_replace('<!--log-subtype-->',$entry['SubType'],$entryStr);
			if ($logfile->infoContainsError($i)) {
				$entryStr = str_replace('<!--logentry-class-->','logInfoError',$entryStr);
			} else {
				$entryStr = str_replace('<!--logentry-class-->','',$entryStr);
			}
			$entryStr = str_replace('<!--log-entry-->',$entry['Info'],$entryStr);
			$htmlStr.= $entryStr;
		}
	
		//get data
		$result = ob_get_contents();
		ob_end_clean();
	
		//display
		// entries first - the filter bar going in re-applies any types switched off
		$tab->setHtml("logfile_box", $htmlStr);
		$tab->setHtml("logfile_name", logFileNameBar($filename));
		$tab->setHtml("logfile_filter", logFilterBar($typeCounts, $typeClasses));
		$tab->output($result);
		return $tab->getString();
	}

	function updateServerConfig($port,$path,$streams,$beta) {
		// prep
		ob_start();
		$tab = new DVRUI_AjaxResponse();
		
		//create output
		$serverConfig = new DVRUI_Engine_Config();

		// the RecordPath has to be a folder that's there (the drop-down only picks those)
		$path = trim((string)$path);
		if ($path == '' || !@is_dir($path)) {
			$result = ob_get_contents();
			ob_end_clean();
			$tab->output($result);
			$tab->message('Unable to save - the RecordPath ' . $path . ' is not a folder in the container', 'error');
			return $tab->getString();
		}

		error_log('Updating Config File: '. $port . ' | ' . $streams . ' | ' . $path . ' | ' . $beta);
		$serverConfig->setRecordPath($path);
		$serverConfig->setRecordStreamsMax($streams);
		$serverConfig->setServerPort($port);
		$serverConfig->setBetaEngine($beta);
		$serverConfig->writeConfigFile();
	
	
		$htmlStr  = dvruiTemplate('dashboard_page.html');
		$htmlStr = str_replace('<!-- dvrui_dashboard_server_ctrls -->',loadServerCtrlPane(),$htmlStr);
		$htmlStr = str_replace('<!-- dvrui_dashboard_server_params -->',loadServerParamPane($serverConfig),$htmlStr);
		$htmlStr = str_replace('<!-- dvrui_dashboard_storage -->',loadStoragePane($serverConfig),$htmlStr);
		$htmlStr = str_replace('<!-- dvrui_dashboard_hdhr -->',loadHDHRPane(),$htmlStr);
		$htmlStr = str_replace('<!-- dvrui_dashboard_logs -->',loadLogFilePane($serverConfig),$htmlStr);
		
	
		//get data
		$result = ob_get_contents();
		ob_end_clean();
		
		//display
		$tab->setHtml("dashboard_box", $htmlStr);
		$tab->output($result);
		$tab->message('Saved the record engine settings', 'ok');
		return $tab->getString();
	}

?>
