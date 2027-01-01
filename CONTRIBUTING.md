# Contributing to Appdata Cleanup NG

This page says where a change goes and what it needs before it is reviewed.

## Report a bug, or ask for a feature

- **A bug:** open an [issue](https://github.com/chodeus/appdata.cleanup.ng/issues/new/choose) with the bug report
  form. It asks for what is needed: your Unraid version, the plugin's version and the plugin's diagnostics file.
- **A feature:** open an issue first, and wait for an answer before you build it. A feature that does not fit the
  project can be turned down however good its code is.

## Send a change

1. Fork this repository and make your branch from `beta`. `beta` is the default branch, so your fork has it.
2. Make one change. The rules for code, comments and tests are in [AGENTS.md](AGENTS.md). They are the same for code
   written by hand.
3. Do the steps under **Before you open the pull request** in [AGENTS.md](AGENTS.md).
4. Open the pull request against `beta` of `chodeus/appdata.cleanup.ng`. This repository is a fork itself, so check
   the **base repository** menu on GitHub's **Open a pull request** page. Do not choose `main`: it is the stable
   channel, and a release moves `beta` into it.

## After you open it

- CI runs the lint, the tests on PHP 7.4 and PHP 8.4, and a test build. Fix a red check before you ask for a review.
- The maintainer reviews the pull request, with CodeRabbit's help. CodeRabbit uses the rules in
  [.coderabbit.yaml](.coderabbit.yaml). Fix each finding, or answer it and say why it does not apply.
- To try your change on a server before it is merged, ask in the pull request for a test build. When the maintainer
  adds the `test-build` label, a comment on the pull request gives the URL to install that build from.
- A merged change goes out in the next beta release, and after that in a stable release.

## If you use an AI assistant

You may use one. It must follow [AGENTS.md](AGENTS.md). Many coding agents read that file by themselves; if yours does
not, tell it to read the file before it starts.

You answer for every line of the pull request. Read the whole diff before you open it. A pull request that nobody has
read (long comments, changes that nobody asked for, text that says more than the code does) is sent back before
anything else in it is reviewed.
