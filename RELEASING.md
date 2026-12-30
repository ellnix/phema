# Releasing

Releases are made by hand. Set the version once, then copy the commands:

```bash
VERSION=0.1.0
```

**A published tag never moves.** Do not delete, re-create or force-push it. If a release is wrong, fix it and release a new version. Packagist does not accept a changed tag for a stable version.

While the major version is `0`, a breaking change needs a new minor version: an application that requires `^0.1` only receives `0.1.x`.

## Only for the first release

Do this once, before step 3.

1. Submit `https://github.com/ellnix/phema` at <https://packagist.org/packages/submit>.
2. In the GitHub repository, open **Settings → Webhooks → Add webhook**:
    - Payload URL: `https://packagist.org/api/github?username=YOUR_PACKAGIST_USERNAME`
    - Content type: `application/json`
    - Secret: your **safe** API token from your Packagist profile, not the main token
    - Events: just the `push` event

## Every release

### 1. Check that CI is green on the commit to release

```bash
git switch main
git pull --ff-only
gh run list --workflow tests.yml --commit "$(git rev-parse HEAD)"
```

### 2. Move the changelog entries under the version

In `CHANGELOG.md`, put `## [X.Y.Z] - YYYY-MM-DD` between `## [Unreleased]` and its entries, so that `## [Unreleased]` is left empty above it. Then add or update the links at the end of the file.

For the first release:

```markdown
[Unreleased]: https://github.com/ellnix/phema/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/ellnix/phema/releases/tag/v0.1.0
```

For a later one, point `[Unreleased]` at the new tag and add a line that compares it with the one before:

```markdown
[Unreleased]: https://github.com/ellnix/phema/compare/v0.2.0...HEAD
[0.2.0]: https://github.com/ellnix/phema/compare/v0.1.0...v0.2.0
```

Get this change onto `main`, then repeat step 1: the tag goes on this new commit.

### 3. Create and push the tag

```bash
git tag -a "v$VERSION" -m "v$VERSION"
git push origin "v$VERSION"
```

### 4. Publish the GitHub release

Its notes are that version's section of the changelog:

```bash
awk -v heading="## [$VERSION]" \
    'index($0, heading) == 1 { found = 1; next } /^## \[/ || /^\[[^]]+\]: / { found = 0 } found' \
    CHANGELOG.md |
    gh release create "v$VERSION" --verify-tag --title "v$VERSION" --notes-file -
```

### 5. Check that Packagist shows the version

```bash
composer show --all ellnix/phema
```

The `versions` line should list it. If it does not, look at the recent deliveries of the webhook on GitHub, or press **Update** on <https://packagist.org/packages/ellnix/phema>.

### 6. Install it in new applications

Do this in an empty directory, once for Laravel 12 and once for Laravel 13:

```bash
LARAVEL=12 # then 13

composer create-project "laravel/laravel:^$LARAVEL.0" "phema-$LARAVEL"
cd "phema-$LARAVEL"
composer require "ellnix/phema:$VERSION"

php artisan list phema
php artisan phema:dump

# Load the file into empty databases, not into the one it was dumped from.
touch database/load.sqlite database/setup.sqlite
DB_DATABASE="$PWD/database/load.sqlite" php artisan phema:load
DB_DATABASE="$PWD/database/setup.sqlite" php artisan phema:setup
DB_DATABASE="$PWD/database/setup.sqlite" php artisan phema:setup:fresh

cd ..
```

### 7. Look at what the archive contains

```bash
git archive --format=tar "v$VERSION" | tar -t
```

It should hold `LICENSE`, `README.md`, `composer.json`, `config/` and `src/`, and nothing else. Anything else needs an `export-ignore` line in `.gitattributes`, from the next version on.
