# Releasing

Follow this guide to release a new version of this package. It's for maintainers with write access to the repository. To change the code, follow [`CONTRIBUTING.md`](CONTRIBUTING.md).

## 📦 What a release publishes

A release publishes a version tag and its release notes. It attaches no assets. Composer installs the package straight from the tag through [Packagist](https://packagist.org/packages/drevops/behat-phpserver).

A version tag is 3 numbers with no `v`, such as `1.2.3`, on a commit on `main`. The `tags` ruleset lets only the maintain and admin roles create a tag. Releases after `3.0.0` are immutable, so their tags can't move or be deleted. Its title and notes stay editable.

The `Draft release notes` workflow keeps a draft release up to date, with notes for every pull request merged into `main`.

## 🚀 Release a version

A release starts on the repository's **Releases** page. Publishing the draft creates its tag.

To release a version:

1. On the **Releases** page, click **Edit** on the draft release.
2. Set the tag to the new version on `main`, such as `1.2.3`.
3. Optional: Edit the release notes.
4. Click **Publish release**. GitHub creates the tag.
5. Confirm that the release shows as **Immutable** and that [Packagist](https://packagist.org/packages/drevops/behat-phpserver) lists the new version.

## 🔧 Change the release process

To change how this package releases, change the workflows in `.github/workflows` and update this guide in the same pull request. Keep these parts of the guide current:

- Where a release starts
- What a release publishes, and where
- The settings a release needs
- The checks that confirm a release worked

The [Scaffold release documentation](https://getscaffold.dev/ci/release) explains each release workflow in depth.
