#!/bin/sh
### BEGIN INIT INFO
# Provides:          valet-supervisor
# Required-Start:    $local_fs $network
# Required-Stop:     $local_fs $network
# Default-Start:     2 3 4 5
# Default-Stop:      0 1 6
# Short-Description: Valet Linux+ Supervisor
# Description:       Runs the Supervisor jobs of Valet Linux+ as the user
### END INIT INFO

RUN_AS="VALET_USER"
RUN_GROUP="VALET_GROUP"
RUN_HOME="VALET_USER_HOME"
DAEMON="SUPERVISORD_BIN"
CONF="VALET_SUPERVISOR_PATH/supervisord.conf"
PIDFILE="VALET_SUPERVISOR_PATH/supervisord.pid"

# --user: the pidfile belongs to the user, and start-stop-daemon refuses to match only a non-root pidfile.
# --chuid does not set HOME/USER, so the daemon starts from a clean environment like under systemd.
start() {
    start-stop-daemon --start --quiet --user "$RUN_AS" --chuid "$RUN_AS:$RUN_GROUP" --pidfile "$PIDFILE" \
        --startas /usr/bin/env -- -i HOME="$RUN_HOME" USER="$RUN_AS" LOGNAME="$RUN_AS" \
        PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin PYTHONWARNINGS=ignore \
        "$DAEMON" -c "$CONF"
}

stop() {
    start-stop-daemon --stop --quiet --user "$RUN_AS" --pidfile "$PIDFILE" --retry TERM/90/KILL/5
}

status() {
    if [ -f "$PIDFILE" ] && kill -0 "$(cat "$PIDFILE")" 2>/dev/null; then
        echo "valet-supervisor is running"
    else
        echo "valet-supervisor is stopped"
        return 3
    fi
}

case "$1" in
    start)
        start
    ;;
    stop)
        stop
    ;;
    restart)
        stop
        start
    ;;
    status)
        status
    ;;
    *)
        echo "Usage: $0 {start|stop|restart|status}"
        exit 2
    ;;
esac
