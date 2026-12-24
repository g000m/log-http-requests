# g000m fork of Log HTTP Requests

Upstream: https://github.com/FacetWP/log-http-requests

## Branches

| Branch | Purpose |
|---|---|
| `master` | Mirror of `upstream/master`. Never commit here. |
| `fix/*`, `feature/*` | One change each, based on `upstream/master`, PR'd upstream. |
| `fork/auto-update` | Fork-only: GitHub updater, `Update URI`, fork version. Never PR'd. |
| `build` | What gets installed: `upstream/master` + the branches below. Releases are cut from here. |

## Carried on the build branch

| Branch | Upstream PR | Status |
|---|---|---|
| `fix/relative-date-units` | FacetWP/log-http-requests#24 | open |
| `fix/asset-versions` | none yet | not submitted |
| `feature/search` | none yet | not submitted |
| `feature/screen-options` | none yet | not submitted |
| `fix/redact-secrets` | none yet | not submitted |
| `feature/response-headers` | none yet | not submitted (stacked on `fix/redact-secrets`) |
| `feature/header-search` | none yet | not submitted (stacked on `feature/search`, needs `feature/response-headers`) |
| `fork/auto-update` | fork-only | n/a |

## Rebuild the build branch

```sh
git config rerere.enabled true
git fetch upstream origin
git checkout -B build upstream/master
git merge --no-ff origin/fix/relative-date-units origin/fix/asset-versions origin/fix/redact-secrets \
  origin/feature/search origin/feature/screen-options origin/feature/response-headers \
  origin/feature/header-search origin/fork/auto-update
```

## Release an update

Releases are automatic (`.github/workflows/release.yml`):

1. Bump `Version:` **and** `LHR_VERSION` in `log-http-requests.php` on the
   `fork/auto-update` branch (that's where the fork version lives, so rebuilding
   `build` keeps it). Use a fourth segment: `1.5.0.4` -> `1.5.0.5`. After
   upstream ships `1.5.1`, restart at `1.5.1.1`. Digits and dots only: PHP's
   `version_compare` treats `1.5.0-fork.1` as *older* than `1.5.0`.
2. Rebuild `build` (above) and `git push --force-with-lease origin build`.
3. The workflow sees a version with no tag yet, lints, builds
   `log-http-requests.zip` and `plugin-info.json`, and publishes release `v1.5.0.5`.
   Pushes that don't change the version publish nothing.
4. Sites check every 12 hours, or click "Check for updates" on the Plugins page.

You can also push a `v1.5.0.5` tag by hand; the workflow releases it if it
matches the plugin version and is on `build`.
