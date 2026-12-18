# Contributing

Install dependencies and run the complete local contract:

```bash
composer install
composer verify
```

Before installing dependencies, inspect `composer.json` and `composer.lock`, run
`composer install --dry-run`, and confirm that your PHP version and extensions
match the lockfile. Outside PAM, PHPStan and the tests load the runtime's PHP
classes (`Pam\*`) from `PAM_RUNTIME_DIR`, or from the release that
`tests/tools/fetch-pam-runtime.sh` downloads. A change that needs a runtime
change lands in [push-in/pam](https://github.com/push-in/pam) first; its
Required PAM Octane gate runs this package's `composer verify` against the
runtime of each commit.

Changes to request isolation, streaming or error handling must include a
regression test. Performance claims must use the same application, PHP version,
worker count, response bytes and hardware for every compared runtime.

Use GitHub Discussions for usage questions. File reproducible defects in the
main PAM issue tracker and report vulnerabilities through private GitHub
Security Advisories.

## Releasing

Releases are tags of this repository; Packagist reads them through its
GitHub hook.

1. Replace `Unreleased` in `CHANGELOG.md` with `X.Y.Z - YYYY-MM-DD`, in a pull
   request with green CI.
2. After the merge, tag that commit `vX.Y.Z` and push the tag.
3. Confirm that `pushinbr/pam-octane` X.Y.Z is on Packagist
   (`composer show pushinbr/pam-octane X.Y.Z --all`).
4. In push-in/pam, dispatch `PAM Octane public release smoke` for X.Y.Z.
5. Raise the pin in push-in/pam: `pinned_ref` and `pinned_commit` in
   `scripts/pam-octane-checkout.sh`, in a pull request of its own, so the
   runtime CI tests the new release from then on.
