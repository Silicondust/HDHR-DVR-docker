<?php
/*
 * ui/settings.php
 *
 * Copyright (c) 2020 Rik Dunphy
 * Copyright (c) 2026 Silicondust USA Inc.
 * Released under the MIT License - see LICENSE
 */
	require_once("includes/dvrui_ajax.php");
	require_once("includes/dvrui_settings.php");
	require_once("includes/dvrui_common.php");
	require_once("statusmessage.php");

	/*
	 * Settings page - the UI settings (dvrui_settings.php), grouped, each with a
	 * switch that saves as soon as it is changed
	 */
	function openSettingsPage() {
		ob_start();
		$tab = new DVRUI_AjaxResponse();
		$html = settingsPageHtml('');
		$result = ob_get_contents();
		ob_end_clean();
		$tab->setHtml("settings_box", $html);
		$tab->setHtml("settings_nav", settingsNavHtml());
		$tab->output($result);
		return $tab->getString();
	}

	/* a setting was changed - $value is '1' (on) or '0' (off) for a switch, the number,
	 * or the choice for a drop-down */
	function saveSetting($name, $value) {
		ob_start();
		$tab = new DVRUI_AjaxResponse();
		$name = (string)$name;
		$value = trim((string)$value);
		$defs = dvruiSettingsDefs();
		if (!isset($defs[$name])) {
			$error = 'Unable to save - that is not a setting';
		} elseif (dvruiSettingChoices($name) !== null) {
			$error = dvruiSaveSetting($name, $value);
			if ($error != '') {
				$error = 'Unable to save - that is not one of the choices for ' . $defs[$name][1];
			}
		} elseif (($number = dvruiSettingNumber($name)) !== null) {
			$error = dvruiSaveSetting($name, $value);
			if ($error != '') {
				$error = 'Unable to save - ' . $defs[$name][1] . ' must be a whole number from '
					. $number[0] . ' to ' . $number[1];
			}
		} elseif (!in_array($value, array('0', '1'), true)) {
			$error = 'Unable to save - that is not a setting';
		} else {
			$error = dvruiSaveSetting($name, $value === '1');
		}
		$message = ($error != '') ? $error
			: $defs[$name][1] . ' is ' . dvruiSettingText($name);
		$html = settingsPageHtml($error);
		$result = ob_get_contents();
		ob_end_clean();
		$tab->setHtml("settings_box", $html);
		$tab->output($result);
		$tab->message($message, ($error != '') ? 'error' : 'ok');
		return $tab->getString();
	}

	/*
	 * Reload button - forget the cached SiliconDust server answers (see
	 * getJsonFromApi), so the page it then reloads fetches them fresh and
	 * fills the cache again
	 */
	function clearApiCache() {
		dvruiApiCacheClear();
		$tab = new DVRUI_AjaxResponse();
		return $tab->getString();
	}

	function settingsPageHtml($error) {
		$writable = dvruiSettingsWritable();
		$h = '';
		if ($error != '') {
			$h .= "<p class='settings_error'>" . htmlspecialchars($error) . "</p>";
		} elseif (!$writable) {
			$h .= "<p class='settings_error'>The settings can't be changed - " . htmlspecialchars(dvruiSettingsFile())
				. " can't be written by the UI. Restart the container to fix its permissions.</p>";
		}

		$groups = array();
		foreach (dvruiSettingsDefs() as $name => $def) {
			$groups[$def[0]][$name] = $def;
		}
		foreach ($groups as $group => $settings) {
			$h .= "<div class='settings_section' id='" . settingsSectionId($group) . "'><h4 class='settings_group_title'>" . htmlspecialchars($group) . "</h4>"
				. "<div class='settings_group'>";
			foreach ($settings as $name => $def) {
				$id = 'setting_' . $name;
				$choices = dvruiSettingChoices($name);
				if ($choices !== null) {
					// a drop-down under the description - saved when it is changed
					$h .= "<div class='setting'><div class='setting_text'>"
						. "<label class='setting_label' for='" . $id . "'>" . htmlspecialchars($def[1]) . "</label>"
						. "<p class='setting_help'>" . htmlspecialchars($def[2]) . "</p>"
						. "<select class='setting_select' id='" . $id . "' data-setting='" . htmlspecialchars($name, ENT_QUOTES) . "'"
						. ($writable ? '' : ' disabled') . " onchange='changeSetting(this)'>";
					foreach ($choices as $value => $label) {
						$h .= "<option value='" . htmlspecialchars($value, ENT_QUOTES) . "'"
							. ((string)dvruiSetting($name) === (string)$value ? ' selected' : '') . ">" . htmlspecialchars($label) . "</option>";
					}
					$h .= "</select></div></div>";
					continue;
				}
				$number = dvruiSettingNumber($name);
				if ($number !== null) {
					// a number box - saved when it is changed (Enter, or leaving the box), with
					// up/down buttons above and below it (see settingStep)
					$value = (int)dvruiSetting($name);
					$label = htmlspecialchars($def[1], ENT_QUOTES);
					$h .= "<div class='setting'>"
						. "<span class='setting_number'><span class='setting_stepper'>"
						. "<button type='button' class='setting_step setting_step_up' aria-label='Increase " . $label . "' title='Increase'"
						. (($writable && $value < (int)$number[1]) ? '' : ' disabled') . " onclick='settingStep(this, 1)'>&#x25B2;</button>"
						. "<input type='number' id='" . $id . "'"
						. " data-setting='" . htmlspecialchars($name, ENT_QUOTES) . "'"
						. " min='" . (int)$number[0] . "' max='" . (int)$number[1] . "' step='1'"
						. " value='" . $value . "'" . ($writable ? '' : ' disabled')
						. " onchange='changeSetting(this)'/>"
						. "<button type='button' class='setting_step setting_step_down' aria-label='Decrease " . $label . "' title='Decrease'"
						. (($writable && $value > (int)$number[0]) ? '' : ' disabled') . " onclick='settingStep(this, -1)'>&#x25BC;</button>"
						. "</span><span class='setting_unit'>" . htmlspecialchars($number[2]) . "</span></span>"
						. "<div class='setting_text'><label class='setting_label' for='" . $id . "'>" . htmlspecialchars($def[1]) . "</label>"
						. "<p class='setting_help'>" . htmlspecialchars($def[2]) . "</p></div></div>";
					continue;
				}
				$on = dvruiSetting($name);
				$h .= "<div class='setting'>"
					. "<label class='setting_switch' for='" . $id . "'>"
					. "<input type='checkbox' id='" . $id . "' data-setting='" . htmlspecialchars($name, ENT_QUOTES) . "'"
					. ($on ? ' checked' : '') . ($writable ? '' : ' disabled')
					. " onchange='changeSetting(this)'/><span class='setting_slider'></span></label>"
					. "<div class='setting_text'><label class='setting_label' for='" . $id . "'>" . htmlspecialchars($def[1]) . "</label>"
					. "<p class='setting_help'>" . htmlspecialchars($def[2]) . "</p></div></div>";
			}
			$h .= "</div></div>";
		}
		$h .= "<p class='settings_note'>Settings are saved in " . htmlspecialchars(dvruiSettingsFile())
			. " and take effect on the next page or Reload.</p>";
		return $h;
	}

	/* the id of a group's section, for the sidebar to move to */
	function settingsSectionId($group) {
		return 'settings_sec_' . trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($group)), '_');
	}

	/*
	 * The sidebar - a button for each group of settings (like the Diagnostics one),
	 * which moves the page to that group (see settingsGoTo in the page's script)
	 */
	function settingsNavHtml() {
		// short names and icons for the groups - a new group gets a gear
		$known = array(
			'Discovery' => array('Discovery', '<circle cx="10.5" cy="10.5" r="6.5"/><path d="m15.5 15.5 5 5"/>'),
			'Recording Rule Defaults' => array('Rule Defaults', '<rect x="5" y="4" width="14" height="17" rx="1.5"/>'
				. '<path d="M9 4V3h6v1M8.5 10l1.5 1.5L12.5 9M14 10.5h2M8.5 15.5l1.5 1.5 2.5-2.5M14 16h2"/>'),
			'Upcoming' => array('Upcoming', '<rect x="3.5" y="5" width="17" height="15" rx="1.5"/>'
				. '<path d="M3.5 10h17M8 3v4M16 3v4M7.5 14h2M11 14h2M14.5 14h2M7.5 17h2M11 17h2"/>'),
			'Optimizations' => array('Optimize', '<path d="M13 3 5 13.5h6L10 21l8-10.5h-6z"/>'),
		);
		$gear = '<circle cx="12" cy="12" r="3"/><path d="M12 2.5v3M12 18.5v3M2.5 12h3M18.5 12h3'
			. 'M5.3 5.3l2.1 2.1M16.6 16.6l2.1 2.1M5.3 18.7l2.1-2.1M16.6 7.4l2.1-2.1"/>';
		$groups = array();
		foreach (dvruiSettingsDefs() as $def) {
			$groups[$def[0]] = true;
		}
		$h = '';
		foreach (array_keys($groups) as $i => $group) {
			$label = isset($known[$group]) ? $known[$group][0] : $group;
			$icon = isset($known[$group]) ? $known[$group][1] : $gear;
			$h .= "<button type='button' class='diag_nav" . ($i == 0 ? ' active' : '') . "' data-section='" . settingsSectionId($group) . "'"
				. " title='" . htmlspecialchars($group, ENT_QUOTES) . "' aria-label='" . htmlspecialchars($group, ENT_QUOTES) . "'"
				. " onclick='settingsGoTo(this)'><svg viewBox='0 0 24 24' aria-hidden='true'>" . $icon . "</svg>"
				. "<span class='diag_nav_label'>" . htmlspecialchars($label) . "</span></button>";
		}
		return $h;
	}
?>
