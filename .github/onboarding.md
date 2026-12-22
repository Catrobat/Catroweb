This step-by-step guide will support you on your way to your first pull request (PR) at Catrobat. To achieve this, we will guide you through the following steps:

1. Workspace Setup
2. Finding your first Issue
3. Implementing your first task using Catrobat's Contribution Workflow

# 1. Workspace Setup

First, we will show you how to set up your working environment and verify the correctness of this setup.

## a. Installing the IDE and Tools

We recommend using [PhpStorm](https://www.jetbrains.com/phpstorm/) as all our contributors do. Please find the IDE version suitable for your operating system on the website and install it on your computer.

## b. Repository Setup

### (I) Git Setup

At Catrobat, we use Git to keep track of changes in our codebase. If you have not installed Git on your computer yet, please follow the [official guide to set up Git](https://docs.github.com/en/get-started/quickstart/set-up-git).

### (II) Catrobat's Forking Workflow

To enable the contribution of people like you, we decided to use a forking workflow. In a nutshell, this works as follows. First, everyone who wants to contribute creates (=forks) a personal copy of our repository (=fork). The contributor then makes changes on his fork and informs the community about the changes via a PR. A core contributor will review the changes in the PR. If the changes are accepted, the core contributor will merge the changes into the original repository of Catrobat.
If you are unfamiliar with Git or have not used it recently, the official guide about [forking a repository](https://docs.github.com/en/get-started/quickstart/fork-a-repo) is a good starting point.

### (III) Setting up your Fork

Now that you know how to work with Git, it is time to set up your fork by executing the following steps. We recommend to use Docker for an easy and seamless setup process:

- [Install Docker](https://docs.docker.com/get-docker/)
- [Fork](https://docs.github.com/en/get-started/quickstart/fork-a-repo#forking-a-repository) the [repository of Catroweb](https://github.com/Catrobat/Catroweb)
- Clone and start it as described in the [Developer Quickstart](../docs/setup/Developer-Quickstart.md)

The Docker image builds the frontend itself, so running the platform needs no local Node. The linters and frontend rebuilds (`yarn ...`) run on the host and need Node with Corepack (Yarn 4.12.0).

## c. Setup Verification

Now you should be able to open <http://localhost:8080/> and see the sharing platform similar to our [current version online](https://share.catrobat.org/app/).

Note: Make sure that you run the commands through [Git Bash in PhpStorm](https://medium.com/code-complete/using-git-bash-with-phpstorm-10f8d54a96da).

# 2. Finding your first Issue

## a. Catrobat's GitHub Issues Workflow

At Catrobat, we use [GitHub Issues](https://github.com/Catrobat/Catroweb/issues) to keep track of all tasks, stories, and bugs in Catroweb.
Each issue describes the problem or feature and any relevant context. Checking open issues before starting helps keep the team aligned and avoids duplicate work.

## b. Choosing a suitable Issue

For hands-on practice with the full Catroweb stack before tackling an open issue, start with the [Introduction Task](../docs/development/Introduction-Task.md) (not meant to be merged, just for learning the codebase).
When you are ready to contribute, browse the open [GitHub Issues](https://github.com/Catrobat/Catroweb/issues) and pick an unassigned issue that fits your skills.

## c. Informing the Community

Before you start working on an issue, leave a short comment on the GitHub issue so everyone knows you are working on it (for example, `"I would like to work on this issue"`). If there is no pull request within 10 days after your comment, the issue is free for others again.

After you have finished your work, create a branch from `main`, commit your changes, and open a pull request on GitHub referencing the issue (e.g., `Closes #<issue-number>`). You can then request a review from a maintainer on the pull request.

# 3. Catrobat's Contribution Workflow

The general workflow of the project involves the following steps:

- Pick and comment on a GitHub Issue
- Create a branch and implement the fix or feature with tests
- Open a pull request linking the issue (`Closes #<issue-number>`)

Please refer to our [contribution guide](https://github.com/Catrobat/Catroweb/blob/main/.github/contributing.md) to receive step-by-step guidance throughout your contribution.
