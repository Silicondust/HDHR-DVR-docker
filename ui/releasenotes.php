<?php
/*
 * ui/releasenotes.php
 *
 * Copyright (c) 2020 Rik Dunphy
 * Copyright (c) 2026 Silicondust USA Inc.
 * Released under the MIT License - see LICENSE
 */
	require_once("vars.php");
	require_once("includes/dvrui_ajax.php");

	/*
	 * Release notes - shown the first time a browser opens a new version of the UI
	 * (the page remembers the last version it showed in a cookie - see
	 * checkReleaseNotes in hdhomerundvr_ui.js), or when the version in the header
	 * is clicked.
	 *
	 * The notes are ui/release_notes/<version>.md - the GitHub release notes for
	 * that version, as they are. The Images and Upgrading sections are left out
	 * here, as the dialog has its own note about moving to ghcr.io.
	 */
	define('RELEASE_NOTES_DIR', __DIR__ . '/release_notes');
	define('RELEASE_NOTES_MAX', 5);	// at most this many versions in one go
	define('RELEASE_NOTES_README', 'https://github.com/Silicondust/HDHR-DVR-docker#moving-from-docker-hub');
	define('RELEASE_NOTES_RELEASES', 'https://github.com/Silicondust/HDHR-DVR-docker/releases');

	/*
	 * $since is the version this browser last saw. Returns the dialog with the notes
	 * of every version after it, up to this one - or nothing if it has seen this
	 * version (or a newer one). '' (never seen, or the header was clicked) shows the
	 * notes for this version.
	 */
	function openReleaseNotes($since = '') {
		$tab = new DVRUI_AjaxResponse();
		$since = trim((string)$since);
		$current = DVRUI_Vars::DVRUI_version;
		if ($since != '' && releaseNotesValid($since) && version_compare($since, $current, '>=')) {
			$tab->setHtml('release_notes_dialog', '');
			return $tab->getString();
		}
		$versions = releaseNotesVersions(releaseNotesValid($since) ? $since : '', $current);
		$tab->setHtml('release_notes_dialog', releaseNotesHtml($versions, $current));
		return $tab->getString();
	}

	/* a version number like 3.7.0, or a test build's like 3.8.0-rc (before 3.8.0 in
	 * version_compare, after 3.7.0) */
	function releaseNotesValid($version) {
		return preg_match('/^\d+(\.\d+){1,3}(-rc)?$/', (string)$version) === 1;
	}

	/* the versions with notes after $since (all of them up to $current when '') and
	 * up to $current, newest first - just $current when $since is '' */
	function releaseNotesVersions($since, $current) {
		$versions = array();
		foreach ((array)glob(RELEASE_NOTES_DIR . '/*.md') as $file) {
			$v = basename($file, '.md');
			if (!releaseNotesValid($v) || version_compare($v, $current, '>')) {
				continue;
			}
			if ($since == '' ? version_compare($v, $current, '==') : version_compare($v, $since, '>')) {
				$versions[] = $v;
			}
		}
		usort($versions, function($a, $b) { return version_compare($b, $a); });
		return array_slice($versions, 0, RELEASE_NOTES_MAX);
	}

	function releaseNotesHtml($versions, $current) {
		$h = "<div class='modal_overlay' id='release_notes' onclick='if (event.target == this) closeReleaseNotes()'>"
			. "<div class='modal_box release_notes' role='dialog' aria-modal='true' aria-labelledby='rn_title'>"
			. "<h3 class='modal_title' id='rn_title'>What's new in " . htmlspecialchars(DVRUI_Vars::DVRUI_name)
			. " " . htmlspecialchars($current) . "</h3>"
			. "<div class='rn_ghcr'><strong>The image has moved to the GitHub Container Registry.</strong> "
			. "If your container uses <code>demonrik/hdhrdvr-docker</code> from Docker Hub, change it to "
			. "<code>ghcr.io/silicondust/hdhrdvr-docker</code>. Docker Hub is still updated for now, but please move. "
			. "See <a href='" . RELEASE_NOTES_README . "' target='_blank' rel='noopener'>Moving from Docker Hub</a>.</div>"
			. "<div class='rn_notes'>";
		if (count($versions) == 0) {
			$h .= "<p class='rn_none'>There are no release notes for this version.</p>";
		}
		foreach ($versions as $v) {
			$md = @file_get_contents(RELEASE_NOTES_DIR . '/' . $v . '.md');
			$h .= "<section class='rn_version'>";
			if (count($versions) > 1) {
				$h .= "<h3 class='rn_version_title'>" . htmlspecialchars($v) . "</h3>";
			}
			$h .= releaseNotesMarkdown(releaseNotesTrim((string)$md)) . "</section>";
		}
		$h .= "</div>"
			. "<div class='modal_buttons'>"
			. "<a class='rn_all' href='" . RELEASE_NOTES_RELEASES . "' target='_blank' rel='noopener'>All releases</a>"
			. "<button type='button' class='modal_button' onclick='closeReleaseNotes()'>Close</button>"
			. "</div></div></div>";
		return $h;
	}

	/* leave out the Images and Upgrading sections (to the next ## heading) */
	function releaseNotesTrim($md) {
		$out = array();
		$skip = false;
		foreach (explode("\n", str_replace("\r", '', $md)) as $line) {
			if (preg_match('/^##\s+(.*)$/', $line, $m)) {
				$skip = in_array(strtolower(trim($m[1])), array('images', 'upgrading'));
			}
			if (!$skip) {
				$out[] = $line;
			}
		}
		return implode("\n", $out);
	}

	/*
	 * The Markdown the release notes use, as HTML: # headings, paragraphs, - and 1.
	 * lists (nested by indenting), ``` code blocks, `code`, **bold**, *italic* and
	 * [links](url). Anything else is shown as text.
	 */
	function releaseNotesMarkdown($md) {
		$h = '';
		$para = array();
		$lists = array();	// open lists: array(indent, 'ul'|'ol')
		$code = null;
		$flushPara = function() use (&$para, &$h) {
			if (count($para) > 0) {
				$h .= '<p>' . releaseNotesInline(implode(' ', $para)) . '</p>';
				$para = array();
			}
		};
		$closeLists = function($indent) use (&$lists, &$h) {
			while (count($lists) > 0 && $lists[count($lists) - 1][0] >= $indent) {
				$h .= '</li></' . array_pop($lists)[1] . '>';
			}
		};
		foreach (explode("\n", $md) as $line) {
			if ($code !== null) {
				if (preg_match('/^\s*```/', $line)) {
					$h .= '<pre><code>' . htmlspecialchars(implode("\n", $code)) . '</code></pre>';
					$code = null;
				} else {
					$code[] = $line;
				}
				continue;
			}
			if (preg_match('/^\s*```/', $line)) {
				$flushPara();
				$closeLists(0);
				$code = array();
			} elseif (trim($line) == '') {
				$flushPara();
			} elseif (preg_match('/^(#{1,6})\s+(.*)$/', $line, $m)) {
				$flushPara();
				$closeLists(0);
				// # and ## are smaller than the dialog title
				$level = min(6, strlen($m[1]) + 2);
				$h .= '<h' . $level . '>' . releaseNotesInline($m[2]) . '</h' . $level . '>';
			} elseif (preg_match('/^(\s*)([-*]|\d+\.)\s+(.*)$/', $line, $m)) {
				$flushPara();
				$indent = strlen(str_replace("\t", '    ', $m[1]));
				$type = preg_match('/^\d/', $m[2]) ? 'ol' : 'ul';
				$closeLists($indent + 1);
				$top = count($lists) > 0 ? $lists[count($lists) - 1] : null;
				if ($top !== null && $top[0] == $indent && $top[1] != $type) {
					$closeLists($indent);
					$top = null;
				}
				if ($top !== null && $top[0] == $indent) {
					$h .= '</li><li>';
				} else {
					$lists[] = array($indent, $type);
					$h .= '<' . $type . '><li>';
				}
				$h .= releaseNotesInline($m[3]);
			} elseif (count($lists) > 0 && preg_match('/^\s+\S/', $line)) {
				// more of the list item above
				$h .= ' ' . releaseNotesInline(trim($line));
			} else {
				$closeLists(0);
				$para[] = trim($line);
			}
		}
		if ($code !== null) {
			$h .= '<pre><code>' . htmlspecialchars(implode("\n", $code)) . '</code></pre>';
		}
		$flushPara();
		$closeLists(0);
		return $h;
	}

	/* `code`, **bold**, *italic* and [links](http...) in a line of text */
	function releaseNotesInline($text) {
		$parts = preg_split('/(`[^`]*`)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
		$h = '';
		foreach ($parts as $i => $part) {
			if ($i % 2 == 1) {
				$h .= '<code>' . htmlspecialchars(substr($part, 1, -1)) . '</code>';
				continue;
			}
			$s = htmlspecialchars($part, ENT_QUOTES);
			$s = preg_replace_callback('/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/', function($m) {
				return "<a href='" . $m[2] . "' target='_blank' rel='noopener'>" . $m[1] . '</a>';
			}, $s);
			$s = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $s);
			$s = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/', '<em>$1</em>', $s);
			$h .= $s;
		}
		return $h;
	}
?>
