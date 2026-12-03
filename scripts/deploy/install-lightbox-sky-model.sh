#!/usr/bin/env bash
# Run as the deployment account. A pinned local copy can be used for offline provisioning.
set -euo pipefail
umask 027

model="${LIGHTBOX_AI_SKY_MODEL_PATH:-/var/www/backend/storage/app/private/lightbox-models/skyseg.onnx}"
directory="$(dirname -- "$model")"
sha256=ab9c34c64c3d821220a2886a4a06da4642ffa14d5b30e8d5339056a089aa1d39
bytes=175997079
url='https://huggingface.co/JianyuanWang/skyseg/resolve/3ba8c6df1d9ba9ff26f637c7ba9568ac11a9aa7f/skyseg.onnx'
source_file=''
if [[ "$#" == 2 && "$1" == --source ]]; then
    source_file=$2
elif (( $# )); then
    echo 'Usage: install-lightbox-sky-model.sh [--source /path/to/skyseg.onnx]' >&2
    exit 2
fi

verified() {
    [[ -f "$1" && ! -L "$1" && "$(stat -c %s -- "$1")" == "$bytes" ]] || return 1
    local sum
    sum="$(sha256sum -- "$1")" || return 1
    [[ "${sum%% *}" == "$sha256" ]]
}

if [[ -e "$directory" || -L "$directory" ]]; then
    if [[ ! -d "$directory" || -L "$directory" || "$(stat -c '%u:%G:%a' -- "$directory")" != "$(id -u):www-data:2750" ]]; then
        echo 'The existing private model directory must belong to the installer account and www-data, with mode 2750.' >&2
        exit 1
    fi
else
    install -d -m 2750 -g www-data -- "$directory"
fi
work="$(mktemp -d -- "$directory/.sky-model.XXXXXXXX")"
trap 'rm -f -- "$work/model" "$work/notice"; rmdir -- "$work"' EXIT

if verified "$model"; then
    if [[ "$(stat -c '%G:%a' -- "$model")" != 'www-data:640' ]]; then
        cp -- "$model" "$work/model"
    fi
else
    if [[ -n "$source_file" ]]; then
        cp -- "$source_file" "$work/model"
    else
        curl --proto '=https' --proto-redir '=https' --fail --silent --show-error --location \
            --retry 3 --connect-timeout 15 --max-time 600 --output "$work/model" "$url"
    fi
fi
if [[ -f "$work/model" ]]; then
    verified "$work/model" || { echo 'Sky model size or SHA-256 mismatch.' >&2; exit 1; }
    chgrp www-data -- "$work/model"
    chmod 0640 -- "$work/model"
fi

cat > "$work/notice" <<'NOTICE'
Sky-Segmentation-and-Post-processing
https://github.com/xiongzhu666/Sky-Segmentation-and-Post-processing/tree/1f7811b32b64ddc957269defff84bc87a3f0b74f
Model mirror: https://huggingface.co/JianyuanWang/skyseg/tree/3ba8c6df1d9ba9ff26f637c7ba9568ac11a9aa7f

MIT License

Copyright (c) 2021 xiongzhu666

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
NOTICE

if [[ ! -f "$directory/skyseg.LICENSE" || -L "$directory/skyseg.LICENSE" || "$(stat -c '%G:%a' -- "$directory/skyseg.LICENSE")" != 'www-data:640' ]] || ! cmp -s -- "$work/notice" "$directory/skyseg.LICENSE"; then
    chgrp www-data -- "$work/notice"
    chmod 0640 -- "$work/notice"
    mv -fT -- "$work/notice" "$directory/skyseg.LICENSE"
fi
if [[ -f "$work/model" ]]; then
    mv -fT -- "$work/model" "$model"
fi
printf 'Verified sky model %s (%s bytes, SHA-256 %s)\n' "$model" "$bytes" "$sha256"
