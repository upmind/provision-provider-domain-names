# Releasing

How maintainers cut a release of this package.

## Release lines

| Branch      | Versioning                  | Example                |
|-------------|-----------------------------|------------------------|
| `main`      | [SemVer](https://semver.org/): `vMAJOR.MINOR.PATCH` | `v2.34.1` → `v2.35.0` |
| `v2.12-dev` | Legacy line (CI runs PHP 7.4). Patch version only, whatever the change: `v2.12.N` | `v2.12.93` → `v2.12.94` |

On `main`, bump MINOR for new functionality (a new provider, a new provider function) and PATCH for fixes.

Changes that should also reach the legacy line are backported to `v2.12-dev` in a separate PR, usually titled `v2.12 - <original title>`.

## Changelog

Every PR adds a line under `## Unreleased` at the top of [CHANGELOG.md](CHANGELOG.md), on each branch it targets.

At release time the `## Unreleased` heading becomes the version heading:

```markdown
## [v2.35.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.35.0) - 2026-12-02
```

## Procedure

1. **Release PR.** Branch `release-vX.Y.Z` off `main`, replace the `## Unreleased` heading as shown above, commit as `Update CHANGELOG for vX.Y.Z`, and open a PR titled `Release vX.Y.Z`. For a single-change release, you can instead add the version heading in the feature PR itself.
2. **Merge** the release PR once CI passes.
3. **Tag and publish.** Create a GitHub release with:
   - tag `vX.Y.Z`, targeting the branch (the tag lands on the merge commit)
   - title `vX.Y.Z`
   - body: the bullet points from that version's changelog section

   ```sh
   gh release create vX.Y.Z --target main --title vX.Y.Z --notes-file notes.md
   ```
4. **Legacy line.** If the changes were backported, repeat steps 1–3 for `v2.12-dev` with the next `v2.12.N`, and pass `--latest=false` so the legacy release does not take the "Latest" badge from `main`:

   ```sh
   gh release create v2.12.N --target v2.12-dev --title v2.12.N --notes-file notes.md --latest=false
   ```
