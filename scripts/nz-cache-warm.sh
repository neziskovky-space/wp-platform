#!/bin/bash
# Re-fill nz-cache after a purge. nz_cache_purge_site() writes cache/nz/.warm-<host> holding the site URL;
# this crawls that site's sitemap serially (1 req/s, max 300 pages) so visitors get cached pages, not PHP renders.
# Server crontab (user martin):
#   */5 * * * * flock -n /tmp/nz-cache-warm.lock /home/martin/nz-cache-warm.sh >> /home/martin/nz-cache-warm.log 2>&1
set -u
dir=/srv/www/wordpress/wp-content/cache/nz
for flag in "$dir"/.warm-*; do
  [ -e "$flag" ] || continue
  home=$(cat "$flag"); rm -f "$flag"   # removed first: a purge during the crawl re-flags the site for the next run
  host=$(echo "$home" | sed -E 's#https?://##; s#/.*##')
  locs() { curl -s -m 20 --resolve "$host:443:127.0.0.1" "$1" | grep -o '<loc>[^<]*' | cut -c6-; }
  top=$(locs "${home}sitemap_index.xml")   # Yoast/Rank Math; core wp-sitemap.xml 301s to it on these sites
  [ -z "$top" ] && top=$(locs "${home}wp-sitemap.xml")
  urls=$( { echo "$home"; echo "$top"; for sm in $(echo "$top" | grep '\.xml$'); do locs "$sm"; done; } \
    | grep -v '\.xml$' | grep "^https://$host/" | grep '/$' | sort -u | head -300)
  for u in $urls; do curl -s -o /dev/null -m 30 --resolve "$host:443:127.0.0.1" "$u"; sleep 1; done
  echo "$(date -Is) warmed $host $(echo "$urls" | grep -c .)"
done
