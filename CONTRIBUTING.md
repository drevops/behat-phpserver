# Contributing

Thank you for considering a contribution to this project. This guide covers setting up a local environment and running the linting and tests.

## 🛠️ Setup

    composer install

## 🧹 Linting

`composer lint` runs PHPCS, PHPStan, Rector in dry-run mode, and gherkinlint over the feature files. `composer lint-fix` applies the fixes that Rector and PHPCBF can make automatically.

    composer lint
    composer lint-fix

## 🧪 Tests

There are two suites. PHPUnit covers the classes, and Behat exercises both contexts end to end by actually starting the servers.

    composer test
    composer test-bdd

`composer install` sets up Behat 4. To run the suites on Behat 3, switch to it first:

    composer update --with=behat/behat:^3
    composer test-bdd

`composer update --with=behat/behat:^4` switches back to Behat 4.

`composer install` also sets up Guzzle 8. The package supports Guzzle 7 as well, so to check a change against it, switch to it first:

    composer update --with=guzzlehttp/guzzle:^7
    composer test
    composer test-bdd

`composer update --with=guzzlehttp/guzzle:^8` switches back to Guzzle 8. Each `composer update` resolves every package again, so combine both `--with` flags to run Behat 3 on Guzzle 7.

Switch back to Guzzle 8 before you run `composer lint`. The tests use generic types that only Guzzle 8 declares, such as `HandlerStack<...>`, so PHPStan reports them as errors on Guzzle 7.

`composer test-coverage` writes the PHPUnit coverage report to `.logs/phpunit/`. `composer test-bdd` writes the Behat coverage report to `.logs/behat/` whenever pcov or Xdebug is enabled.

The Behat suite binds real ports, so it can fail on machines where those ports are already in use, or where process handling differs. If a run fails to connect, check that ports 8888 and 8889 are free.

## 📬 Submit a change

Follow these rules for every pull request:

- Make the change on a branch in this repository or in your fork.
- Add tests with every feature and every bug fix. A test for a bug fix fails without the fix.
- Run `composer lint`, `composer test` and `composer test-bdd`, and fix what they report.
- Open the pull request against `main`.
- Make every required check pass. The `default-branch` ruleset blocks the merge until they do.

The `default-branch` ruleset requires these checks:

| Check | What it runs |
|---|---|
| `PHP <version>, Behat <major>, Deps <dependencies>, <os>` | Every job of the `Test PHP` matrix: Composer validation, PHPUnit and Behat. The PHP 8.4 Ubuntu jobs with normal dependencies also lint |
| `Security` | The CodeQL and Semgrep scans in the `Audit` workflow |
| `Audit` | The OpenSSF Scorecard job in the `Audit` workflow. It shows as skipped on a pull request |
| `CodeQL`, `Semgrep OSS` | GitHub code scanning results for each scanner |
| `codecov/patch`, `codecov/project` | The Codecov coverage checks |

The ruleset also blocks the merge when CodeQL or Semgrep finds a new security alert of high or critical severity, or a new alert at the error level.

To report a security issue, follow [`SECURITY.md`](SECURITY.md) instead of opening a pull request. To release a version, follow [`RELEASING.md`](RELEASING.md).

## 🔧 Maintenance

This project is generated from the [Scaffold](https://getscaffold.dev/) template and can pull the template's latest CI workflows, linting and test configuration at any time. See [`AGENTS.md`](AGENTS.md) for the update procedure and the manual reconciliation it needs.

To apply the Scaffold repository settings, labels, security settings and rulesets to the GitHub repository, run this command from the repository root. It needs [GitHub CLI](https://cli.github.com) and a token in `SCAFFOLD_GITHUB_TOKEN` with the permissions listed on the [GitHub repository setup](https://getscaffold.dev/github) page:

```bash
curl -fsSL https://getscaffold.dev/install.sh | bash -s -- github --no-github-labels-prune --dry-run
```

Drop `--dry-run` to apply the changes. Then follow [Harden your project](https://getscaffold.dev/harden) for the steps only the repository owner can take.
