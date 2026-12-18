# g000m fork of Log HTTP Requests

Upstream: https://github.com/FacetWP/log-http-requests

## Branches

| Branch | Purpose |
|---|---|
| `master` | Mirror of `upstream/master`. Never commit here. |
| `fix/*`, `feature/*` | One change each, based on `upstream/master`, PR'd upstream. |
| `fork/auto-update` | Fork-only: GitHub updater, `Update URI`, fork version. Never PR'd. |
| `prod` | What gets installed: `upstream/master` + the branches below. Releases are cut from here. |

## Carried on prod

| Branch | Upstream PR | Status |
|---|---|---|
| `fix/relative-date-units` | FacetWP/log-http-requests#24 | open |
| `feature/search` | none yet | not submitted |
| `fork/auto-update` | fork-only | n/a |

## Rebuild prod

```sh
git config rerere.enabled true
git fetch upstream origin
git checkout -B prod upstream/master
git merge --no-ff origin/fix/relative-date-units origin/feature/search origin/fork/auto-update
```

## Release an update

1. On `prod`, bump `Version:` and `LHR_VERSION` in `log-http-requests.php`
   using a fourth segment: `1.5.0.1` -> `1.5.0.2`. After upstream ships
   `1.5.1`, restart at `1.5.1.1`. Do not use `-suffix` versions: PHP's
   `version_compare` treats `1.5.0-fork.1` as *older* than `1.5.0`.
2. Push `prod`, then publish a GitHub release (not a pre-release) whose tag
   points at that commit, e.g. `gh release create v1.5.0.2 --target prod`.
3. Sites check every 12 hours, or click "Check for updates" on the Plugins page.
