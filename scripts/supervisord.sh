#!/bin/sh
# scripts/supervisord.sh
#
# Copyright (c) 2020 Rik Dunphy
# Copyright (c) 2026 Silicondust USA Inc.
# Released under the MIT License - see LICENSE

# Simple wrapper for supervisord so we prep the container as needed

DEFAULTS_DIR=/HDHomeRunDVR/defaults
REC_DIR=/dvrrec
CONF_DIR=/dvrdata
CONF_DIR_DVR=${CONF_DIR}/dvr
CONF_DIR_NGINX=${CONF_DIR}/http
CONF_DIR_PHP=${CONF_DIR}/php
NGINX_CONF=${CONF_DIR_NGINX}/nginx.conf
NGINX_SRV_CONF=${CONF_DIR_NGINX}/nginx-dvrui.conf
PHP_WWW_CONF=${CONF_DIR_PHP}/www.conf
DVR_USR=dvr
DVR_GRP=dvr
PHP_ETC=/etc/php85
PHP_INI=${CONF_DIR_PHP}/php.ini
DVRUI_VARS=/var/www/html/dvrui/vars.php
DVRUI_TZ_DEFAULT=UTC
DVRUI_ENABLE_DEFAULT=full
NGINX_ETC=/etc/nginx

# The user and group the record engine and the UI run as, from PUID/PGID (set by
# update_user - empty without PUID: the engine runs as root, the UI as the defaults).
# Passed on to hdhomerun.sh as DVR_RUN_USER / DVR_RUN_GROUP
RUN_USR=
RUN_GRP=
# Extra php-fpm options (see supervisord.conf) - --allow-to-run-as-root when the UI
# has to run as root (PUID=0 or PGID=0)
DVRUI_PHP_FPM_FLAGS=

################
#
# Commands Used
#
CMD_LN=/bin/ln
CMD_CP=/bin/cp
CMD_MKDIR=/bin/mkdir
CMD_CHOWN=/bin/chown
CMD_SED=/bin/sed
CMD_ADDUSER=/usr/sbin/useradd
CMD_ADDGROUP=/usr/sbin/groupadd
CMD_MODUSER=/usr/sbin/usermod
CMD_MODGROUP=/usr/sbin/groupmod
CMD_GETENT=/usr/bin/getent
CMD_ID=/usr/bin/id


##################
#
# worker functions for various tasks
#

validate_links() {
    if [ ! -d "/HDHomeRunDVR/data" ] ; then
        echo "INFO: DVR data folder doesn't exist, mapping to ${CONF_DIR}"
        ${CMD_LN} -s ${CONF_DIR} /HDHomeRunDVR/data
    else
        # Location exists - but is it correct...
        echo "INFO: DVR data folder exists already"
        if [ -d "/HDHomeRunDVR/data" ] && [ ! -L "/HDHomeRunDVR/data" ] ; then
            echo "WARN: DVR data folder exists but is not linked as expected"
        fi
        if [ -L "/HDHomeRunDVR/data" ] ; then
            echo "INFO: DVR Data folder is linked"
            LINK_DATA=$(readlink -f /HDHomeRunDVR/data)
            if [[ "${LINK_DATA}" == "${CONF_DIR}" ]] ; then
                echo "INFO: DVR Folder linked to correct folder ${CONF_DIR}"
            else
                echo "WARN: DVR Folder linked to incorrect folder ${LINK_DATA}"
            fi
        fi
    fi

    if [ ! -d "/HDHomeRunDVR/recordings" ] ; then
        echo "INFO: Record recordings folder doesn't exist, mapping to ${REC_DIR}"
        ${CMD_LN} -s ${REC_DIR} /HDHomeRunDVR/recordings
    else
        # Location exists - but is it correct...
        echo "INFO: DVR recordings folder exists already"
        if [ -d "/HDHomeRunDVR/recordings" ] && [ ! -L "/HDHomeRunDVR/recordings" ] ; then
            echo "WARN: DVR recordings folder exists but is not linked as expected"
        fi
        if [ -L "/HDHomeRunDVR/data" ] ; then
            echo "INFO: DVR recordings folder is linked"
            LINK_REC=$(readlink -f /HDHomeRunDVR/recordings)
            if [[ "${LINK_REC}" == "${REC_DIR}" ]] ; then
                echo "INFO: DVR recordings Folder linked to correct folder ${REC_DIR}"
            else
                echo "WARN: DVR recordings Folder linked to incorrect folder ${LINK_REC}"
            fi
        fi
    fi
}

validate_dvr() {
    if [ ! -d "${CONF_DIR_DVR}" ] ; then
        echo "INFO: DVR config folder doesn't exist, creating..."
        mkdir -p ${CONF_DIR_DVR}
    fi
}

validate_nginx() {
    if [ ! -d "${CONF_DIR_NGINX}" ] ; then
        echo "INFO: NGINX config folder doesn't exist, creating..."
        mkdir -p ${CONF_DIR_NGINX}
    fi
    if [ ! -f "${CONF_DIR_NGINX}/nginx.conf" ] ; then
        echo "INFO: NGINX config file is missing, pulling from defaults..."
        cp ${DEFAULTS_DIR}/nginx.conf ${CONF_DIR_NGINX}/nginx.conf
    fi
    if [ ! -f "${CONF_DIR_NGINX}/nginx-dvrui.conf" ] ; then
        echo "INFO: NGINX DVR Server config file is missing, pulling from defaults..."
        cp ${DEFAULTS_DIR}/nginx-dvrui.conf ${CONF_DIR_NGINX}/nginx-dvrui.conf
    fi
    ${CMD_LN} -fs ${CONF_DIR_NGINX}/nginx.conf ${NGINX_ETC}/nginx.conf
    ${CMD_LN} -fs ${CONF_DIR_NGINX}/nginx-dvrui.conf ${NGINX_ETC}/modules/nginx-dvrui.conf
}

validate_php() {
    if [ ! -d "${CONF_DIR_PHP}" ] ; then
        echo "INFO: PHP config folder doesn't exist, creating..."
        mkdir -p ${CONF_DIR_PHP}
    fi
    if [ ! -f "${CONF_DIR_PHP}/php-fpm.conf" ] ; then
        echo "INFO: PHP FPM config file is missing, pulling from defaults..."
        cp ${DEFAULTS_DIR}/php-fpm.conf ${CONF_DIR_PHP}/php-fpm.conf
    fi
    # The pool config is refreshed from the defaults on every start, so the PUID/PGID
    # user changes (update_php_user) are always applied to a clean copy - e.g. removing
    # PUID later goes back to the default user rather than a dvr user that's gone
    echo "INFO: PHP WWW Server config - refreshing from defaults..."
    cp ${DEFAULTS_DIR}/php-fpm-www.conf ${PHP_WWW_CONF}
    if [ ! -f "${CONF_DIR_PHP}/php.ini" ] ; then
        echo "INFO: PHP ini file is missing, pulling from defaults..."
        cp ${DEFAULTS_DIR}/php.ini-rel ${CONF_DIR_PHP}/php.ini
    fi
    # Migrate a php-fpm.conf persisted from an older (PHP7) image
    if grep -q "php7" ${CONF_DIR_PHP}/php-fpm.conf ; then
        echo "INFO: Migrating PHP FPM config from PHP7 paths..."
        ${CMD_SED} -i -e "s|/etc/php7/|${PHP_ETC}/|g" -e "s|php7-fpm.pid|php-fpm85.pid|g" ${CONF_DIR_PHP}/php-fpm.conf
    fi
    ${CMD_LN} -fs ${CONF_DIR_PHP}/php-fpm.conf ${PHP_ETC}/php-fpm.conf
    ${CMD_LN} -fs ${CONF_DIR_PHP}/www.conf ${PHP_ETC}/php-fpm.d/www.conf
    ${CMD_LN} -fs ${CONF_DIR_PHP}/php.ini ${PHP_ETC}/php.ini
}

# PUID and PGID have to be numbers. PGID defaults to PUID when it isn't set -
# without it the dvr group couldn't be created, and nginx and php-fpm were set to
# a group that didn't exist, so the UI didn't start (DVR-45)
check_ids() {
    if [ -n "${GUID}" ] && [ -z "${PGID}" ] ; then
        echo "WARN: GUID is set, but it isn't used - did you mean PGID?"
    fi
    if ! echo "${PUID}" | grep -Eq '^[0-9]+$' ; then
        echo "ERROR: PUID [${PUID}] is not a number - ignoring PUID and PGID"
        PUID=
        return
    fi
    if [ -z "${PGID}" ] ; then
        echo "WARN: PUID is set but PGID isn't - using PGID=${PUID}. Set PGID to the group you want"
        PGID=${PUID}
    elif ! echo "${PGID}" | grep -Eq '^[0-9]+$' ; then
        echo "ERROR: PGID [${PGID}] is not a number - using PGID=${PUID}"
        PGID=${PUID}
    fi
}

# The host uid that root in the container is: 0 when there's no user namespace
# (root in the container is the host's root), another uid in rootless Podman or
# Docker, or Docker with userns-remap. From /proc/self/uid_map - "0 <host uid> <count>"
host_root_uid() {
    awk '$1 == 0 { print $2; exit }' /proc/self/uid_map 2>/dev/null
}

# PUID=0 - the record engine and the UI run as root, with no dvr user. For rootless
# Podman/Docker, where root in the container is the unprivileged host user that
# started it, so files on the host are owned by that user (GitHub issue #7)
use_root_user() {
    RUN_USR=root
    RUN_GRP=root
    if [ "${PGID}" != "0" ] ; then
        echo "WARN: PUID is 0 - PGID [${PGID}] is ignored, the record engine and the UI run as root:root"
    fi
    hostuid=$(host_root_uid)
    if [ -n "${hostuid}" ] && [ "${hostuid}" != "0" ] ; then
        echo "INFO: PUID=0 - running as root in the container, which is host user [${hostuid}] (rootless)"
    else
        echo "WARN: ****************************************************************"
        echo "WARN: PUID=0 - the record engine and the UI run as root, and this container"
        echo "WARN: is NOT rootless: root in the container is root on the host."
        echo "WARN: PUID=0 is meant for rootless Podman/Docker. Set PUID/PGID to a"
        echo "WARN: normal user, or leave PUID out, unless you really want this."
        echo "WARN: ****************************************************************"
    fi
}

create_dvr_user() {
    echo "INFO: Attempting requested User mapping"
    curruser=`${CMD_ID} -un`
    currgrp=`${CMD_ID} -gn`
    echo "INFO: From ${curruser}:${currgrp} to ${PUID}:${PGID}"
    realgrp=${currgrp}

    # /etc/passwd and /etc/group live in the container layer, so after a restart
    # (not a recreate) the dvr user and group from the first start are still there.
    # Reuse them, and only fix the IDs if they don't match PUID/PGID.
    grpent=`${CMD_GETENT} group ${DVR_GRP}`
    if [ -n "${grpent}" ] ; then
        curgid=`echo "${grpent}" | cut -d: -f3`
        if [ "${curgid}" = "${PGID}" ] ; then
            echo "INFO: Group dvr already exists with GID [${PGID}]"
            realgrp=${DVR_GRP}
        else
            echo "INFO: Group dvr exists with GID [${curgid}], changing to [${PGID}]"
            ${CMD_MODGROUP} -og "${PGID}" ${DVR_GRP}
            resp=$?
            if [ $resp -ne 0 ]; then
                echo "WARN: Changing group to GID [${PGID}] FAILED - sticking with GID [${curgid}]"
                echo "INFO: Response was" $resp
            else
                echo "INFO: Success"
            fi
            realgrp=${DVR_GRP}
        fi
    else
        echo "INFO: Creating Group dvr with GID [${PGID}]"
        ${CMD_ADDGROUP} -og "${PGID}" ${DVR_GRP}
        resp=$?
        if [ $resp -ne 0 ]; then
            echo "WARN: Creating group with GID [${PGID}] FAILED - sticking with ${currgrp}"
            echo "INFO: Response was" $resp
            cat /etc/group
        else
            echo "INFO: Success"
            realgrp=${DVR_GRP}
        fi
    fi

    usrent=`${CMD_GETENT} passwd ${DVR_USR}`
    if [ -n "${usrent}" ] ; then
        curuid=`echo "${usrent}" | cut -d: -f3`
        curugid=`echo "${usrent}" | cut -d: -f4`
        wantgid=`${CMD_GETENT} group "${realgrp}" | cut -d: -f3`
        if [ "${curuid}" = "${PUID}" ] && [ "${curugid}" = "${wantgid}" ] ; then
            echo "INFO: User dvr already exists with UID [${PUID}]"
        else
            echo "INFO: User dvr exists as [${curuid}:${curugid}], changing to [${PUID}] group ${realgrp}"
            ${CMD_MODUSER} -g "${realgrp}" -ou "${PUID}" ${DVR_USR}
            resp=$?
            if [ $resp -ne 0 ]; then
                echo "ERROR: Changing user to UID [${PUID}] FAILED"
                echo "INFO: Response was" $resp
            else
                echo "INFO: Success"
            fi
        fi
    else
        echo "INFO: Creating User dvr with UID [${PUID}]"
        ${CMD_ADDUSER} -Mg "${realgrp}" -ou "${PUID}" ${DVR_USR}
        resp=$?
        if [ $resp -ne 0 ]; then
            echo "ERROR: Creating user with UID [${PUID}] FAILED"
            echo "INFO: Response was" $resp
        else
            echo "INFO: Success"
        fi
    fi

    # Run as the dvr user and the group it was given (root if the dvr group
    # couldn't be made) - only if the user is really there
    if ${CMD_GETENT} passwd ${DVR_USR} > /dev/null ; then
        RUN_USR=${DVR_USR}
        RUN_GRP=${realgrp}
        echo "INFO: The record engine and the UI run as ${RUN_USR}:${RUN_GRP} [`${CMD_ID} -u ${DVR_USR}`:`${CMD_ID} -g ${DVR_USR}`]"
    else
        echo "ERROR: No dvr user - PUID is ignored, the record engine runs as root"
    fi
}

# nginx's workers run as the PUID user, or nginx without PUID. nginx.conf is kept
# in /dvrdata, so its user line is set on every start, whatever an earlier start
# set it to - so changing or removing PUID later takes effect
update_nginx_user() {
    if [ -n "${RUN_USR}" ] ; then
        NGINX_USER="${RUN_USR} ${RUN_GRP}"
    else
        NGINX_USER="nginx"
    fi
    echo "INFO: NGINX workers run as [${NGINX_USER}]"
    ${CMD_SED} -i -E "s|^([[:space:]]*)user[[:space:]]+[^;]*;|\1user ${NGINX_USER};|" ${NGINX_CONF}
}

# The PHP pool runs as the PUID user (the defaults, nobody, without PUID - www.conf
# is refreshed from the defaults on every start). php-fpm won't run a pool as root
# (user or group) unless it's started with --allow-to-run-as-root
update_php_user() {
    if [ -z "${RUN_USR}" ] ; then
        echo "INFO: The UI's PHP runs as the default user"
        return
    fi
    echo "INFO: The UI's PHP runs as ${RUN_USR}:${RUN_GRP}"
    ${CMD_SED} -i -E \
        -e "s|^user[[:space:]]*=.*|user = ${RUN_USR}|" \
        -e "s|^group[[:space:]]*=.*|group = ${RUN_GRP}|" \
        -e "s|^listen\.group[[:space:]]*=.*|listen.group = ${RUN_GRP}|" \
        ${PHP_WWW_CONF}
    php_uid=`${CMD_ID} -u "${RUN_USR}"`
    php_gid=`${CMD_GETENT} group "${RUN_GRP}" | cut -d: -f3`
    if [ "${php_uid}" = "0" ] || [ "${php_gid}" = "0" ] ; then
        echo "WARN: The UI's PHP runs as root or in root's group (uid ${php_uid}, gid ${php_gid}) - starting php-fpm with --allow-to-run-as-root"
        DVRUI_PHP_FPM_FLAGS=--allow-to-run-as-root
    fi
}

# The UI's files and nginx's working folder belong to the PUID user
fix_permissions() {
    if [ -n "${RUN_USR}" ] ; then
        echo "INFO: Setting the owner of the UI files to ${RUN_USR}:${RUN_GRP}"
        ${CMD_CHOWN} -R "${RUN_USR}:${RUN_GRP}" /var/lib/nginx
        ${CMD_CHOWN} -R "${RUN_USR}:${RUN_GRP}" /var/www/html/dvrui
    fi
}

# Check we have valid configuration - and create/patch up files if missing
# (the NGINX and PHP config only when the UI is enabled)
validate_config() {
    validate_links
    validate_dvr
    if [ "${DVRUI_WEB_AUTOSTART}" = "true" ] ; then
        validate_nginx
        validate_php
    fi
}

# Check the UID/GID env settings - the user is for the record engine too, NGINX/PHP
# only need updating when the UI is enabled. PGID is only used along with PUID:
#   no PUID - the engine runs as root, the UI as the defaults (nginx, nobody)
#   PUID=0  - everything runs as root (rootless Podman/Docker)
#   PUID=n  - everything runs as a dvr user with uid PUID and gid PGID
update_user() {
    if [ -n "${PUID}" ] ; then
        check_ids
    elif [ -n "${PGID}" ] || [ -n "${GUID}" ] ; then
        echo "WARN: PGID/GUID is set without PUID - it isn't used"
    fi
    if [ -n "${PUID}" ] ; then
        if [ "${PUID}" = "0" ] ; then
            use_root_user
        else
            create_dvr_user
        fi
    fi
    # for hdhomerun.sh, which runs the record engine
    export DVR_RUN_USER="${RUN_USR}"
    export DVR_RUN_GROUP="${RUN_GRP}"
    if [ "${DVRUI_WEB_AUTOSTART}" = "true" ] ; then
        update_nginx_user
        update_php_user
        fix_permissions
    fi
}

# Check the UI Port env setting - NGinx listens on DVRUI_PORT, or 80 if it isn't set.
# The NGinx config is kept in /dvrdata, so this sets the port it has now (whatever
# an earlier start set it to), not just the default's 80 - so changing or removing
# DVRUI_PORT later takes effect
update_nginx_port() {
    UI_PORT=80
    if [ -n "${DVRUI_PORT}" ] ; then
        if echo "${DVRUI_PORT}" | grep -Eq '^[0-9]+$' && [ "${DVRUI_PORT}" -ge 1 ] && [ "${DVRUI_PORT}" -le 65535 ] ; then
            UI_PORT=${DVRUI_PORT}
            echo "INFO: Updating the NGINX Port for UI to ${UI_PORT}"
        else
            echo "ERROR: DVRUI_PORT [${DVRUI_PORT}] is not a port number (1-65535) - using 80"
        fi
    else
        echo "WARN: NGINX Port for the UI will default to 80"
        echo "  please set DVRUI_PORT to free port number if you need to run something else on 80"
    fi
    ${CMD_SED} -i -E "s|listen[[:space:]]+[0-9]+([[:space:]]+default_server)|listen ${UI_PORT}\1|g" ${NGINX_SRV_CONF}
}

# Check the UI Timezone env setting
# If set - update DVRUI_TZ in the UI vars.php and date.timezone in php.ini
update_php_tz() {
    if [ -z "${DVRUI_TZ}" ] ; then
        echo "INFO: DVRUI_TZ not set - PHP Timezone for the UI will default to ${DVRUI_TZ_DEFAULT}"
        DVRUI_TZ=${DVRUI_TZ_DEFAULT}
    fi
    # Only allow valid timezone identifier characters - value is written into PHP source
    if ! echo "${DVRUI_TZ}" | grep -Eq '^[A-Za-z0-9_+/-]+$' ; then
        echo "ERROR: DVRUI_TZ [${DVRUI_TZ}] is not a valid timezone identifier - using ${DVRUI_TZ_DEFAULT}"
        DVRUI_TZ=${DVRUI_TZ_DEFAULT}
    fi
    echo "INFO: Updating the PHP Timezone for UI to ${DVRUI_TZ}"
    ${CMD_SED} -i -E "s|(const DVRUI_TZ[[:space:]]*=[[:space:]]*)['\"][^'\"]*['\"]|\1'${DVRUI_TZ}'|" ${DVRUI_VARS}
    ${CMD_SED} -i -E "s|^;?[[:space:]]*date\.timezone[[:space:]]*=.*$|date.timezone = ${DVRUI_TZ}|" ${PHP_INI}
}

# Check the UI Enable env setting - none, minimal or full (default)
#   none    - no UI at all: nginx and php-fpm aren't started, just the record engine
#   minimal - the UI shows the Dashboard and Diagnostics only
#   full    - the whole UI
# Written to DVRUI_ENABLE in the UI vars.php; DVRUI_WEB_AUTOSTART tells supervisord
# whether to start nginx and php-fpm (see supervisord.conf)
update_ui_enable() {
    DVRUI_ENABLE=$(echo "${DVRUI_ENABLE}" | tr '[:upper:]' '[:lower:]')
    if [ -z "${DVRUI_ENABLE}" ] ; then
        DVRUI_ENABLE=${DVRUI_ENABLE_DEFAULT}
    fi
    case "${DVRUI_ENABLE}" in
        none|minimal|full) ;;
        *)
            echo "ERROR: DVRUI_ENABLE [${DVRUI_ENABLE}] is not one of none, minimal or full - using ${DVRUI_ENABLE_DEFAULT}"
            DVRUI_ENABLE=${DVRUI_ENABLE_DEFAULT}
            ;;
    esac
    if [ "${DVRUI_ENABLE}" = "none" ] ; then
        echo "INFO: DVRUI_ENABLE is none - the UI and its web server (nginx, php-fpm) are disabled"
        export DVRUI_WEB_AUTOSTART=false
    else
        echo "INFO: DVRUI_ENABLE is ${DVRUI_ENABLE} - starting the UI"
        export DVRUI_WEB_AUTOSTART=true
    fi
    ${CMD_SED} -i -E "s|(const DVRUI_ENABLE[[:space:]]*=[[:space:]]*)['\"][^'\"]*['\"]|\1'${DVRUI_ENABLE}'|" ${DVRUI_VARS}
}

# The group that can use the supervisorctl socket - the PHP pool's group, so
# the UI can restart the record engine to update it (root when there's no UI)
update_ctl_group() {
    DVRUI_CTL_GROUP=root
    if [ "${DVRUI_WEB_AUTOSTART}" = "true" ] && [ -f "${PHP_WWW_CONF}" ] ; then
        PHP_GROUP=$(${CMD_SED} -n -E 's/^[[:space:]]*group[[:space:]]*=[[:space:]]*([^[:space:];]+).*/\1/p' ${PHP_WWW_CONF} | head -n 1)
        if [ -n "${PHP_GROUP}" ] && ${CMD_GETENT} group "${PHP_GROUP}" > /dev/null ; then
            DVRUI_CTL_GROUP=${PHP_GROUP}
        fi
    fi
    echo "INFO: Engine control (supervisorctl) group is ${DVRUI_CTL_GROUP}"
    export DVRUI_CTL_GROUP
}

# The UI settings file (Settings page) - created if it's missing and owned by the
# PHP user, so the UI can save it whoever owns /dvrdata
update_ui_settings() {
    DVRUI_SETTINGS=${CONF_DIR}/dvrui_settings.json
    if [ ! -f "${DVRUI_SETTINGS}" ] ; then
        echo "INFO: Creating the UI settings file ${DVRUI_SETTINGS}"
        echo "{}" > ${DVRUI_SETTINGS}
    fi
    PHP_USER=$(${CMD_SED} -n -E 's/^[[:space:]]*user[[:space:]]*=[[:space:]]*([^[:space:];]+).*/\1/p' ${PHP_WWW_CONF} | head -n 1)
    PHP_GROUP=$(${CMD_SED} -n -E 's/^[[:space:]]*group[[:space:]]*=[[:space:]]*([^[:space:];]+).*/\1/p' ${PHP_WWW_CONF} | head -n 1)
    if [ -n "${PHP_USER}" ] && ${CMD_GETENT} passwd "${PHP_USER}" > /dev/null ; then
        ${CMD_CHOWN} "${PHP_USER}" ${DVRUI_SETTINGS}
        if [ -n "${PHP_GROUP}" ] && ${CMD_GETENT} group "${PHP_GROUP}" > /dev/null ; then
            ${CMD_CHOWN} ":${PHP_GROUP}" ${DVRUI_SETTINGS}
        fi
    fi
    chmod 664 ${DVRUI_SETTINGS}
}

# start the supervisord
start_supervisord() {
    /usr/bin/supervisord -c /etc/supervisor.d/supervisord.conf
}

# Main Loop
CNTR_VER=`cat /HDHomeRunDVR/VERSION`
CNTR_MARCH=`uname -m`
echo ""
echo "************************************************"
echo ""
echo "           Starting DVR Container"
echo "           VERSION: ${CNTR_VER} [${CNTR_MARCH}]" 
echo ""
echo "************************************************"
echo ""

# DVRUI_ENABLE first - with none, the UI setup (and DVRUI_PORT, DVRUI_TZ) is skipped
update_ui_enable
validate_config
update_user
if [ "${DVRUI_WEB_AUTOSTART}" = "true" ] ; then
    update_nginx_port
    update_php_tz
    update_ui_settings
else
    echo "INFO: UI disabled - DVRUI_PORT and DVRUI_TZ are not used"
fi
update_ctl_group
# supervisord.conf uses it, so it's set even when it's empty or the UI is off
export DVRUI_PHP_FPM_FLAGS
start_supervisord

