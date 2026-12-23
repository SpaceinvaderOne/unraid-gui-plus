#!/usr/bin/env bash
# Build a local, root-owned Unraid package from this source tree.
set -euo pipefail
cd "$(dirname "$0")"
out=${1:?Choose a new output directory}
mkdir "$out"
out=$(cd "$out" && pwd)
plugin=usr/local/emhttp/plugins/gui.plus
version=$(awk -F'"' '/^<!ENTITY version / {print $2}' unraid-plugin/gui.plus.plg)
[[ $version =~ ^[0-9]{4}\.[0-9]{2}\.[0-9]{2}\.[0-9]{4}$ ]]
cp -R source/usr "$out/"
root="$out/$plugin"
printf '%s\n' "$version" > "$root/VERSION"
export GOARCH=amd64 GOOS=linux CGO_ENABLED=0
for worker in banner shareusage netcheck; do
  flags=(); name=$worker
  if [[ $worker == shareusage ]]; then name=share; fi
  if [[ $worker == netcheck ]]; then flags=(-ldflags='-s -w'); fi
  (cd "worker/$worker" && go build -buildvcs=false -trimpath ${flags[@]+"${flags[@]}"} -o "$root/scripts/$name-worker" .)
done
find "$root" -type f -exec chmod 644 {} +
chmod 755 "$root"/scripts/* "$root"/event/*
package="gui.plus-$version-x86_64.txz"
if tar --version | grep -q GNU; then
  tar -C "$out" --exclude='.DS_Store' --exclude='._*' --exclude='.gitkeep' --owner=0 --group=0 -cJf "$out/$package" usr
else
  COPYFILE_DISABLE=1 tar -C "$out" --exclude='.DS_Store' --exclude='._*' --exclude='.gitkeep' --no-mac-metadata --no-xattrs --uid 0 --gid 0 --numeric-owner -cJf "$out/$package" usr
fi
if command -v md5sum >/dev/null; then
  digest=$(md5sum "$out/$package" | awk '{print $1}')
else
  digest=$(md5 -q "$out/$package")
fi
sed -E "s/^(<!ENTITY MD5 +\")[0-9a-f]+/\\1$digest/" unraid-plugin/gui.plus-portable.plg > "$out/gui.plus.plg"
printf 'Package and matching offline installer: %s\n' "$out"
