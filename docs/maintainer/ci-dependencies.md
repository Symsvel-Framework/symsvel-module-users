# CI and dependency maintenance

The QA workflow runs on pushes to dev and main, pull requests targeting either branch (opened, synchronize, reopened), and manual dispatch. Superseded runs for the same ref are cancelled. Feature-branch pushes no longer duplicate PR checks. A dev-to-main promotion may deliberately test both the branch and PR merge ref. Existing QA and release checks remain in place.

Weekly grouped Dependabot version updates target dev for Composer and GitHub Actions. Internal SymSvel packages and major upgrades require coordinated maintainer review. No automatic merge. Composer audit is blocking, and the host npm dependencies are audited in their own QA. Configuration takes effect on the default branch; validate its acceptance and first run after promotion. Security updates target the default branch and have separate PR limits. Coordinate automation with the one-open-PR-per-repository rule. CI and local CT remain distinct validation gates.
