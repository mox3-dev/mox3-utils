#!/bin/bash
# Forwards a port as one process, then, once <dir>/go exists, as another, and then makes <dir>/ready.
# switching-forwarder.sh <dir> <php> <forwarder.php> <port> <name> <remotePort> <name2> <remotePort2>
dir=$1 php=$2 forwarder=$3 port=$4
pid=
trap '[ -n "$pid" ] && kill "$pid" 2>/dev/null; exit' TERM EXIT

forward() { # a name for the process, as ps and the listener check see it
    (exec -a "$1" "$php" "$forwarder" "$port" 127.0.0.1 "$2") &
    pid=$!
    until (: < "/dev/tcp/127.0.0.1/$port") 2>/dev/null; do
        kill -0 "$pid" 2>/dev/null || exit 1
        sleep 0.05
    done
}

forward "$5" "$6"
touch "$dir/started"
while [ ! -e "$dir/go" ]; do sleep 0.05; done
kill "$pid"; wait "$pid" 2>/dev/null
forward "$7" "$8"
touch "$dir/ready"
wait "$pid"
