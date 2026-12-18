# AGENTS.md

Fork of [FacetWP/log-http-requests](https://github.com/FacetWP/log-http-requests), a WordPress plugin that logs WP HTTP API requests. The fork carries fixes and features that are waiting on upstream PRs, and it updates itself from GitHub releases. See `FORK.md` for the branch table, PR status and the release steps.

## Remotes

- `origin`: `git@github.com:g000m/log-http-requests.git`. Push over SSH; the HTTPS keychain login is a different account.
- `upstream`: `https://github.com/FacetWP/log-http-requests.git`. Fetch only.

## Branches: where each change goes

| Change | Branch |
|---|---|
| Fix or feature that upstream could accept | New `fix/*` or `feature/*` from `upstream/master` |
| Fork-only work: updater, version, CI, docs like this file | `fork/auto-update` |
| Anything else | Not `build` and not `master` |

- **`master`** mirrors upstream. Only fast-forward it: `git push origin upstream/master:master`.
- **`build`** is the default branch. It is generated, never edited directly. Rebuild it with the command in `FORK.md`, add any new branch to that merge list and to the table in `FORK.md`, then run `git push --force-with-lease origin build`.

## Rules for upstream branches

- One concern per branch. Keep the diff minimal and match the existing style: 4-space indents, `[]` arrays, and escaping with `esc_*` and `prepare()`.
- Keep fork files out: `lib/`, `fork-updater.php`, the `Update URI` header, version bumps, `.github/`, `FORK.md` and `AGENTS.md`.
- Rebase onto `upstream/master`, don't merge it in. Push with `--force-with-lease`.
- Never open PRs or post comments on FacetWP unless the user asks.

## Versions and releases

- The fork version is in `log-http-requests.php` in two places: the `Version:` header and `LHR_VERSION`. Change it only on `fork/auto-update`, and keep both values identical.
- Format is upstream version plus a fourth segment, e.g. `1.5.0.2`, then `1.5.1.1` once upstream ships 1.5.1. Use digits and dots only, because PHP's `version_compare` treats `1.5.0-x` as older than `1.5.0`.
- Pushing `build` with a new version makes `.github/workflows/release.yml` tag the commit, build `log-http-requests.zip` and `plugin-info.json`, and publish the release. Sites update from that release. Publishing one is user-facing, so confirm with the user before you bump the version.

## Gotchas

- `lib/plugin-update-checker/` is vendored PUC v6.0. Don't edit it; to upgrade, replace the whole directory.
- Update checks read `releases/latest/download/plugin-info.json`, a release file that the workflow builds; this avoids the GitHub API and its rate limit. Don't point PUC at the bare repo URL: that switches it to API mode, which can fall back to `master` (plain upstream) and replace the fork.
- WP-CLI loads plugins inside a function, so file-scope variables aren't global. Use `$GLOBALS`.
- `sanitize_text_field()` strips `%XX` sequences, which breaks URL search. Use `wp_unslash()` together with `prepare()` and `esc_like()`.
- JS objects iterate integer keys in ascending order. That is what caused upstream's "every age in seconds" bug.

## Testing

There is no test suite. Run at least:

```sh
find . -name '*.php' -not -path './lib/*' -exec php -l {} \;
node --check assets/js/admin.js
```

For behaviour checks, use a throwaway WordPress Studio site: `studio site create --path <scratch dir>`, then `git archive build | tar -x -C <site>/wp-content/plugins/log-http-requests`. Delete the site afterwards.
