#!/bin/bash
# Fetch an episode and turn it into IMA sound for the Newton app. Started by newtonapp.php.
#   newton-encode.sh URL OUTPUT-PREFIX FILE-WE-ALREADY-HAVE-OR-EMPTY SAMPLES-PER-SECOND
# Writes PREFIXaifc (grows while converting) and PREFIXstate ("state<tab>seconds<tab>message").
#
# Needs curl and ffmpeg. If they are in an unusual place, newton-config.sh next to this
# script can set PATH.

url="$1"; out="$2"; have="$3"; rate="${4:-10752}"
here="$(cd "$(dirname "$0")" && pwd)"
export PATH="/usr/local/bin:/usr/bin:/bin:$PATH"
[ -f "$here/newton-config.sh" ] && . "$here/newton-config.sh"

total=0
state() { printf '%s\t%s\t%s\n' "$1" "$total" "$2" > "${out}state.new" && mv -f "${out}state.new" "${out}state"; }
source="${out}source"
beat=
finish() { [ -n "$beat" ] && kill "$beat" 2>/dev/null; rm -f "$source"; }
trap finish EXIT
fail() { [ -n "$beat" ] && kill "$beat" 2>/dev/null; beat=; state failed "$1"; exit 1; }

command -v ffmpeg > /dev/null || fail "The server has no ffmpeg"

# newtonapp.php takes a state file that stops changing for a job that died
( while sleep 10; do touch -c "${out}state"; done ) > /dev/null 2>&1 &
beat=$!

state loading "Getting the episode"
if [ -n "$have" ]; then
	source_file="$have"
else
	source_file="$source"
	curl --silent --fail --location --max-redirs 10 --proto '=http,https' --proto-redir '=http,https' \
		--connect-timeout 20 --max-time 900 --max-filesize 314572800 \
		--user-agent 'webOSPodcastDirectory/1.0' --output "$source" -- "$url" || fail "The episode could not be loaded"
fi

total=$(ffprobe -v error -select_streams a:0 -show_entries format=duration -of default=nw=1:nk=1 "file:$source_file" 2>/dev/null)
total=${total%%.*}
case "$total" in ''|*[!0-9]*) total=0; fail "This episode has no sound to play";; esac
state converting ""

# For a small speaker: no rumble, and even loudness, but not so even that pauses get noisy
ffmpeg -nostdin -v error -i "file:$source_file" -map 0:a:0 -ac 1 -ar "$rate" \
	-af 'highpass=f=120,dynaudnorm=f=400:g=21:m=4:p=0.9' -map_metadata -1 -c:a adpcm_ima_qt -flush_packets 1 -f aiff - > "${out}aifc" \
	|| fail "The episode could not be converted"

[ -s "${out}aifc" ] || fail "The episode has no sound"
state ready ""
