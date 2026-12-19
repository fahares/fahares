#!/usr/bin/env bash
# The shared IP-to-country database of the host (fahares-server), read by the sites' containers through a read-only
# bind mount of its folder. DB-IP's free «IP to Country Lite» (CC BY 4.0, no account), refreshed monthly by DB-IP;
# this runs weekly from the host user's crontab and replaces the file only with a newer, valid one.
#   47 4 * * 1  $HOME/geoip/geoip-update.sh >>$HOME/geoip/update.log 2>&1
# The file is renamed into place (one inode swap), so a reader never sees half a file; a container that holds the old
# file open keeps reading it until it reopens.
set -euo pipefail

DIR="${GEOIP_DIR:-$HOME/geoip}"
FILE="$DIR/dbip-country-lite.mmdb"
mkdir -p "$DIR"
tmp="$(mktemp -d "$DIR/.update.XXXXXX")"
trap 'rm -rf "$tmp"' EXIT

for month in "$(date -u +%Y-%m)" "$(date -u -d "$(date -u +%Y-%m-15) -1 month" +%Y-%m)"; do
  url="https://download.db-ip.com/free/dbip-country-lite-${month}.mmdb.gz"
  if curl -fsSL --max-time 300 -o "$tmp/db.gz" "$url"; then
    gzip -dc "$tmp/db.gz" > "$tmp/db.mmdb"
    size=$(stat -c %s "$tmp/db.mmdb")
    # a real file is about 8 MB and ends with MaxMind's metadata marker
    if [ "$size" -lt 3000000 ] || ! grep -aq 'MaxMind.com' "$tmp/db.mmdb"; then
      echo "$(date -u +%FT%TZ) $month: not a valid database ($size bytes)"; exit 1
    fi
    if [ -f "$FILE" ] && cmp -s "$tmp/db.mmdb" "$FILE"; then
      echo "$(date -u +%FT%TZ) $month: unchanged"; exit 0
    fi
    chmod 644 "$tmp/db.mmdb"
    mv -f "$tmp/db.mmdb" "$FILE"
    echo "$month" > "$DIR/VERSION"
    chmod 644 "$DIR/VERSION"
    echo "$(date -u +%FT%TZ) $month: installed ($size bytes)"
    exit 0
  fi
done
echo "$(date -u +%FT%TZ) no database could be downloaded"
exit 1
