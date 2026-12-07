#!/bin/bash
# Stand-in for ssh, filled in by E2ETestCase::installSshShim(). Options are
# ignored. The remote command must be `bash -s` (script on stdin), or -N -L.
{ printf 'ssh'; printf ' %q' "$@"; printf '\n'; } >> @LOG@

forward=''
target=''
no_command=0
while [ $# -gt 0 ]; do
    case "$1" in
        --) shift; break ;;
        -N) no_command=1; shift ;;
        -L) forward="$2"; shift 2 ;;
        -[BbcDEeFIiJlmOopQRSWw]) shift 2 ;;
        -*) shift ;;
        *) break ;;
    esac
done
# ssh takes options before and after the host; the host is the first plain word.
target="$1"
[ $# -gt 0 ] && shift
if [ -z "$target" ]; then echo 'ssh shim: no host' >&2; exit 255; fi

if [ "$no_command" = 1 ] && [ -n "$forward" ]; then
    IFS=: read -r -a parts <<< "$forward"
    n=${#parts[@]}
    if [ "$n" -lt 3 ]; then echo "ssh shim: bad -L $forward" >&2; exit 255; fi
    exec @PHP@ @FORWARDER@ "${parts[n-3]}" "${parts[n-2]}" "${parts[n-1]}"
fi

if [ "$*" != 'bash -s' ]; then echo 'ssh shim: only bash -s is supported' >&2; exit 255; fi

# A real remote shell does not get the local environment.
cd @HOME@ && exec env -i HOME=@HOME@ TMPDIR=@TMP@ PATH=@PATH@ /bin/bash -s
