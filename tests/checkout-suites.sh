#!/usr/bin/env bash
# Checks out the testsuite submodules at their pinned commits, with only the
# files the tests read, where `git submodule update --init` fetches whole
# repositories (hundreds of MB). Run it again after a pinned commit changes: it
# fetches just that commit.
set -euo pipefail
cd "$(dirname "$0")/.."

for s in spec/3.0:/test/ spec/threads:/test/core/threads/ wasi-testsuite:/tests/*/testsuite/wasm32-wasip1/ \
  wasmtime-testsuite:/tests/misc_testsuite/ wasmer-testsuite:/tests/wast/wasmer/; do
  p=tests/${s%%:*}
  if [ ! -e "$p/.git" ]; then
    git submodule -q init "$p"
    git clone -q --depth 1 --filter=blob:none --sparse --no-checkout "$(git config "submodule.$p.url")" "$p"
    git -C "$p" sparse-checkout set --no-cone "${s#*:}"
    # into .git/modules/, as `git submodule update` clones
    git submodule absorbgitdirs "$p"
  fi
  git -C "$p" fetch -q --depth 1 --filter=blob:none origin "$(git rev-parse ":$p")"
  git -C "$p" checkout -q --detach FETCH_HEAD
done
