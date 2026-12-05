<?php
/*
 * ui/vars.php
 *
 * Copyright (c) 2020 Rik Dunphy
 * Copyright (c) 2026 Silicondust USA Inc.
 * Released under the MIT License - see LICENSE
 */
final class DVRUI_Vars 
{
	const DVRUI_version	="3.8.1-rc";
	const DVRUI_name    ="HDHomeRun DVR Manager";
	const DVRUI_author	="Rik Dunphy";
	const DVRUI_email   ="rikd@silicondust.com";
	const DVRUI_git     ="https://github.com/Silicondust/HDHR-DVR-docker";
	const DVR_pkgPath   ="/HDHomeRunDVR/data";
	const DVR_bin       ="hdhomerun_record";
	const DVR_sh        ="";
	const DVR_config    ="dvr.conf";
	const DVR_defaultPort ="59090";
	const DVRUI_apiurl  ="https://api.hdhomerun.com/";
	// discovery defaults - changed on the Settings page, which saves to DVRUI_Settings
	const DVRUI_mdnsDiscover = true;    // look up hdhomerun.local with mDNS (IPv4, and IPv6 if enabled)
	const DVRUI_ipv6Discover = true;    // UDP multicast (and mDNS) discovery over IPv6, when the container has IPv6
	const DVRUI_cloudDiscover = true;
	// Cloud discovery lists the devices that registered from this network's public
	// address - over IPv4 or IPv6, whichever they used - so both are asked.
	// api.hdhomerun.com answers over either, so it only lists the one used.
	const DVRUI_cloudDiscoverIPv4 = "https://ipv4-api.hdhomerun.com/discover";
	const DVRUI_cloudDiscoverIPv6 = "https://ipv6-api.hdhomerun.com/discover";
	const DVRUI_startPadding = 60;      // seconds - the padding the New Rule dialog starts with
	const DVRUI_endPadding = 60;
	const DVRUI_sportsEndPadding = 1800; // seconds - end padding for sports (games run over)
	const DVRUI_newRuleRecord = 'all';   // all, recent (current season) or new (new episodes only)
	const DVRUI_newRulePriority = 'lowest'; // lowest or highest - where a new rule goes
	const DVRUI_newRuleKeep = 0;          // recordings a new rule keeps (KeepAtMostEpisodes) - 0 keeps them all
	const DVRUI_liveTvTuners = 1;      // Upcoming page: tuners to leave free for live TV - more recordings than the rest is a possible conflict
	const DVRUI_backToBackTuners = false; // Upcoming page: back-to-back recordings on a channel each take a tuner (off: they share one)
	const DVRUI_apiCacheSecs = 30;     // seconds to reuse SiliconDust server (api.hdhomerun.com) answers - 0 is off
	const DVRUI_Settings = "/HDHomeRunDVR/data/dvrui_settings.json";
	const DVRUI_TZ      ='';
	const DVRUI_ENABLE  ='full';   // full, minimal (Dashboard and Diagnostics) - set from DVRUI_ENABLE at container start
	const DVRUI_Log     ="/HDHomeRunDVR/data/dvrui.log";
	const DVRUI_DEBUG   = true;
}
?>
