⚠️ **New here?**  
If you haven’t heard about Catrobat, what we do, or how you can contribute, start with our  
[step-by-step guide](https://github.com/Catrobat/Catroid/blob/develop/README.md).

💡 _If any step in the following process is unclear, misleading, or incorrect, feel free to open a pull request with improvements._

# Catroweb

[![Better Stack Badge](https://uptime.betterstack.com/status-badges/v1/monitor/2n8pf.svg)](https://uptime.betterstack.com/?utm_source=status_badge)

Catroweb is the name of the **Pocket Code sharing platform**, where our community uploads and shares projects.  
If you uploaded your game in a previous step, it should already be visible to other users.

They can download and remix your masterpiece, while the platform also provides features typical of a social network.

You can find our API specifications here:  
👉 https://developer.catrobat.org/Catroweb/

## Services

Public production services that make up the Catroweb platform:

| Service          | URL                                                                         | What it is                                                         |
| ---------------- | --------------------------------------------------------------------------- | ------------------------------------------------------------------ |
| Sharing platform | [share.catrobat.org](https://share.catrobat.org)                            | Main app — browse, upload and remix projects                       |
| API docs         | [developer.catrobat.org/Catroweb](https://developer.catrobat.org/Catroweb/) | OpenAPI reference for the public HTTP API                          |
| CAPTCHA          | [cap.catrobat.org](https://cap.catrobat.org)                                | Self-hosted CAPTCHA challenge endpoint used by forms               |
| Dependency Track | [deptrack.catrobat.org](https://deptrack.catrobat.org)                      | OWASP Dependency-Track — SBOMs from CI land here for vuln tracking |

Live service health is on the [Better Stack status page](https://uptime.betterstack.com/?utm_source=status_badge) (also linked via the badge at the top).

## Team Culture

We work as a team and expect everyone to follow shared rules and best practices to ensure high-quality code.  
We support each other, but also expect newcomers to proactively familiarize themselves with our coding principles.

Focus on, Test-Driven Development, Clean Code and quality Code Reviews.

## Technologies

Below is an overview of the main technologies used in Catroweb.  
Your tech stack should cover **most** of them — but don’t worry if something is new. You can learn along the way (The web is your friend 😉).

### Languages

[![HTML](http://img.shields.io/badge/HTML-darkblue)](https://www.w3schools.com/html/)
[![CSS](https://img.shields.io/badge/CSS-darkblue)](https://developer.mozilla.org/en-US/docs/Web/CSS)
[![PHP](https://img.shields.io/badge/PHP-with_Symfony-green?labelColor=darkblue)](https://www.php.net/)
[![JavaScript](https://img.shields.io/badge/JavaScript-darkblue)](https://www.w3schools.com/js/)
[![SQL](https://img.shields.io/badge/SQL-darkblue)](https://www.w3schools.com/sql/)

### Tooling & Infrastructure (IDE, Version Control, Issue Tracking, ...)

[![PhpStorm](https://img.shields.io/badge/PhpStorm-recommended-green?labelColor=purple)](https://www.jetbrains.com/phpstorm/)
[![Symfony](https://img.shields.io/badge/Symfony-purple)](https://symfony.com/)
[![Git](https://img.shields.io/badge/Git-purple)](https://git-scm.com/)
[![GitHub Issues](https://img.shields.io/badge/GitHub-Issues-black)](https://github.com/Catrobat/Catroweb/issues)
[![Docker](https://img.shields.io/badge/Docker-purple)](https://www.docker.com/)
[![API Documentation](https://img.shields.io/badge/API-blue)](https://developer.catrobat.org/Catroweb/)

### Communication

[![Slack](https://img.shields.io/badge/Slack-green)](https://slack.com/)

## Start Contribution

If you feel confident that your tech stack matches our requirements, we invite you to start contributing 🎉

👉 [.github/onboarding.md](./.github/onboarding.md)

## Documentation

Core project docs are maintained in-repo:

- [docs/README.md](./docs/README.md)
- [docs/setup/Developer-Quickstart.md](./docs/setup/Developer-Quickstart.md)
- [docs/architecture/Architecture-Overview.md](./docs/architecture/Architecture-Overview.md)

The user documentation (guides at `/app/docs`, written for app users, not developers) lives in [`user-docs/`](./user-docs/README.md). Its content is licensed under CC BY-SA 4.0 ([`user-docs/LICENSE`](./user-docs/LICENSE)); that license covers `user-docs/` only, the rest of Catroweb stays under the AGPL-3.0 ([`LICENSE`](./LICENSE)).

The Docker image builds the frontend itself (Node 26, Yarn 4.12.0 via Corepack). For `yarn` commands (linters, `yarn run dev`) install Node and Yarn on the host.

## Operations & Infrastructure

Production deployment configuration for the Catrobat ecosystem (web platform infra, monitoring stacks, reverse proxy, CI/CD) is maintained in the private companion repo [`Catrobat/infrastructure`](https://github.com/Catrobat/infrastructure).

Open-source-friendly operations docs live in [`docs/operations/`](./docs/operations/README.md).

## Issues

Found a bug?

**⚠️ Is this a Pocket Code or Pocket Paint Android app bug?**
Please report app crashes, memory issues, or physics glitches in the Catroid repository:
👉 https://github.com/Catrobat/Catroid/issues

**For Catroweb (Web Platform) bugs:**

1. Please check the existing issues first to avoid duplicates:  
   👉 https://github.com/Catrobat/Catroweb/issues
2. If it hasn’t been reported yet, open a new issue using the bug report template:  
   👉 https://github.com/Catrobat/Catroweb/issues/new/choose

> **Note on Scratch2Catrobat:** The Scratch to Catrobat converter is currently unmaintained and abandoned. Feature requests or bug reports related to converting Scratch projects will not be addressed at this time.
