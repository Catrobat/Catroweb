# Workflow

## Forking Workflow

Don't create branches on the official repository: fork it and open pull requests against `main`, the single integration and production branch. `release/*` branches are created by the release workflow and only bump the version; merging one into `main` deploys. The Scheduled Release workflow also releases and deploys `main` every 6 hours when it changed and its required checks pass ([How to Deploy](../operations/How-To-Deploy.md#scheduled-release)).

## Checking out the newest version of the project

Start from the latest upstream `main` (remote `catroweb`) and reset the project:

```
git checkout main && git pull catroweb main
composer install && yarn install
bin/console catrobat:reset --hard
yarn dev
git checkout -b fix/issue-123-short-description
```

## Creating a Pull Request

**Test everything!** When tests are failing the PR will not be accepted.

Also, make sure that every commit has a clear, descriptive commit message:

Must read: [How to Write a Git Commit Message, by Chris Beams](https://cbea.ms/git-commit/)

```
Line 1: type(scope): fitting summary (< 50 chars)
Line 2: empty line
Lines 3 - X: actual commit message; first focusing on WHY then focusing on WHAT you have changed.
```

Squash your commits, there must be only 1 commit! (X is the number of your commits)

```
git reset --soft HEAD~X &&
git commit
```

When there is only one commit and you just need to change the commit message you can use:

```
git commit --amend
```

Go to GitHub and **create a Pull-Request** from your forked repository into the official repository.

- check that you create the PR from a dedicated feature/fix branch (not `main`)!
- check that the PR targets the `main` branch!
- link the related issue in the PR description (e.g., `Closes #123`)
- "allow edits from maintainers" must be ticked, this allows the maintainers to rebase your PR if needed

## After creating the PR

**The PR has merge-conflicts?**<br/>Resolve them and rebase your PR.

```
git checkout main
git pull catroweb main
git checkout fix/issue-123-short-description
git rebase -i main
```

Resolve the conflicts. E.g. Phpstorm has great tools to resolve such conflicts.

```
git rebase --continue
git push -f
```

**I need to make changes?**<br>After resolving the changes, don't forget to squash your commits and force push the branch.
