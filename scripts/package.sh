#!/usr/bin/env bash
# SPDX-License-Identifier: MIT
# Copyright (c) 2026 Joystery Ltd
#
# scripts/package.sh build <X.Y.Z> <folder>   makes what Composer will download for a version, from the last commit
# scripts/package.sh try <X.Y.Z>              installs a version from Packagist in a new project and runs a program with it
#
# For Packagist the tag is the release: GitHub makes the download from the files of the tag, without those that
# .gitattributes leaves out. `build` makes the same file with git, looks at what is in it, and installs it the same way.
set -euo pipefail

package=beepyio/beepy-laravel

fail() { echo "package: $1" >&2; exit 1; }

# Installs the version in the project that stands in the current folder, and runs a program with it.
try() {
  composer require --quiet --no-interaction --no-plugins --no-scripts "$package:$version" || fail "$package $version cannot be installed"
  cat > program.php <<'PROGRAM'
<?php
require 'vendor/autoload.php';
Beepy\Laravel\BeepyMessage::create('Hello')->toArray();
new Beepy\Beepy('bpy_test_example');
echo Beepy\Laravel\Version::VERSION;
PROGRAM
  got="$(php program.php)"
  [ "$got" = "$version" ] || fail "$package $version says that it is $got"
  echo "$package $version can be installed"
}

build() {
  local folder="$1" file holds
  mkdir -p "$folder"
  file="$(cd "$folder" && pwd)/beepy-laravel-$version.zip"
  git archive --format=zip --prefix="beepy-laravel-$version/" --output="$file" HEAD
  unzip -l "$file"
  holds="$(unzip -Z1 "$file" | cut -d / -f 2 | sed '/^$/d' | LC_ALL=C sort -u | tr '\n' ' ')"
  [ "$holds" = "LICENSE README.md composer.json config src " ] || fail "the download holds: $holds"
  # What Packagist will say about this version: composer.json, the version of the tag, and where the file is.
  # shellcheck disable=SC2016 # the variables are PHP's
  unzip -p "$file" "beepy-laravel-$version/composer.json" | php -r '
    $package = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $package += ["version" => $argv[1], "dist" => ["type" => "zip", "url" => "file://" . $argv[2]]];
    $only = ["type" => "package", "package" => $package];
    echo json_encode(["repositories" => [$only]], JSON_THROW_ON_ERROR);
  ' -- "$version" "$file" > "$work/user/composer.json"
  cd "$work/user"
  try
}

command="${1:-}" version="${2:-}"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "\"$version\" is not X.Y.Z"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
mkdir "$work/user"
export COMPOSER_HOME="$work/composer" COMPOSER_CACHE_DIR="$work/cache" # nothing from an earlier try
case "$command" in
  build) build "${3:?the folder is missing}" ;;
  try) cd "$work/user" && echo '{}' > composer.json && try ;;
  *) fail "say build or try" ;;
esac
