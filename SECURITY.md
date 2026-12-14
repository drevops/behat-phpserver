# Security policy

Follow this policy to report a security issue in this package.

## ✅ Supported versions

Security fixes go into the latest `3.x` release, and into the latest `2.x` release until 31 December 2026. Before you report an issue, confirm that it affects a supported version or `main`.

| Version | Supported                                 |
|---------|-------------------------------------------|
| 3.x     | :white_check_mark:                        |
| 2.x     | :white_check_mark: until 31 December 2026 |
| < 2.0   | :x:                                       |

## 🚨 Report a vulnerability

Report a vulnerability privately, so it stays hidden until a fix is out. Use either channel:

- Open a [private security advisory](https://github.com/drevops/behat-phpserver/security/advisories/new). The same form opens from **Report a vulnerability** on the repository's **Security** tab.
- Email <security@drevops.com>.

Keep the details out of public issues, pull requests and discussions.

Include the following in your report:

- The affected version, or the commit on `main`
- The affected component and the source files involved
- What an attacker can do with the issue
- The steps to reproduce it, with any configuration it needs and a proof of concept when you have one
- Any fix or workaround you know of

## ⏱️ What happens after you report

You get an acknowledgement within 5 working days, and an assessment with the next steps within 10 working days. When the issue is confirmed, the maintainers agree a disclosure date with you and prepare the fix in a private fork.

The issue is disclosed in a GitHub security advisory, published with the release that fixes it. The advisory credits you unless you ask to stay anonymous, and it carries a CVE identifier when the issue needs one.

## 🎯 Scope

This package starts PHP's built-in web server and a mock API server to support automated tests. Both servers are for local and CI test environments only. They aren't hardened for a public network or for untrusted input, so reports that depend on exposing them to an untrusted network are out of scope.
