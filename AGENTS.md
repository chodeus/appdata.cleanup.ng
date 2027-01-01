# AGENTS.md

Rules for an AI coding agent that works on Appdata Cleanup NG, and for the person who runs it. Code written by hand
follows the same rules. Where a change goes and how it is reviewed is in [CONTRIBUTING.md](CONTRIBUTING.md).

Appdata Cleanup NG is an Unraid plugin: PHP for Unraid's web interface and a `.plg` manifest. It deletes folders on
other people's servers, as root, on Unraid 6.10 up to the newest release.

## The pull request goes to `beta`

- Start your branch from `beta`, and open the pull request against `beta`. `beta` is the default branch: a fork has
  it, and GitHub offers it as the base.
- Do not open a pull request against `main`. `main` is the stable channel, and a release moves `beta` into it.
- This repository is a fork itself, and GitHub's base menu also lists the project it came from. The base repository
  must be `chodeus/appdata.cleanup.ng`.

## Before you write

- Read the code you are going to change, and the code that calls it.
- Do not write an Unraid function, file, script, page field or CSS class from memory. Find it in
  [unraid/webgui](https://github.com/unraid/webgui) at tag `6.10.0` and at the newest tag, and use only what both
  have.
- Read the rules for the files you change in [.coderabbit.yaml](.coderabbit.yaml), under `path_instructions`. The
  review of your pull request applies them.
- Make one change. Leave the code that the change does not need as it is: no reformatting, no renaming, no tidying.
- Keep a pull request under about 400 changed lines. Split a larger change into pull requests that each work alone.

## Comments

Add a comment only where a reader would otherwise make a mistake.

- A comment is one or two lines. A docstring is one line.
- It warns about a trap, or it points to related code. It does not say what the next line does, why you chose this
  way, or what the code was before.
- No banners, no section dividers, no `TODO`.
- A longer reason goes in the pull request text, not in the code.

```php
// Bad: it says what the code says
// Loop over the folders and check each one

// Good: it warns about a trap
// A failed read of the container list is not an empty list: refuse the delete
```

A comment, help text, label or test name that does not match the code is a bug. Check each one that you add or change.

## Code

`.coderabbit.yaml` has the rules for each path. The ones that most changes meet:

- PHP must run on PHP 7.4 and on PHP 8.4: the oldest and the newest that Unraid 6.10 and later ship. There is no
  Composer and no autoloader.
- Validate every request value before you use it. The security token arrives as a POST field.
- A delete refuses when the list of containers cannot be read. A failed read is not an empty list.
- Before a delete, resolve the real path of the target and check again that it is inside an appdata folder.
- Do not edit `CHANGELOG.md`, or the version, the md5, `pluginURL` and the `<CHANGES>` block in
  `plugins/appdata.cleanup.ng.plg`. A release writes them.
- Write the code yourself. Do not copy code from another plugin or project.

## Tests

- A change to what the plugin does comes with a test. A bug fix comes with a test that fails without the fix.
- A test runs the plugin's real code and checks what a user would see: a file's content, a page's text, a log line. It
  does not copy the code under test, and it does not put a stand-in in its place.
- Prove each new test: take your change out, see the test fail, put the change back.
- The tests are `.github/scripts/*.test.php`. They load the plugin's real `helpers.php` and call its functions.
- They write under `/boot/config` and `/mnt`. Run them only in a throwaway container, never on a server. A test that
  writes there calls `acngTestRefuseUnlessThrowaway()` before it creates anything.

## Before you open the pull request

1. Run the checks that need no Docker. They need `xmllint` and `php`:

   ```bash
   xmllint --noout plugins/appdata.cleanup.ng.plg
   find source -type f \( -name '*.php' -o -name '*.page' \) -exec php -d short_open_tag=1 -l {} \;
   php .github/scripts/check-plugin-functions.test.php
   php -d short_open_tag=1 .github/scripts/check-plugin-functions.php source
   ```

   The tests run in Docker. Their commands are in `.github/workflows/ci.yml`, in the step **Tests**. If you cannot run
   them, say so in the pull request.

2. Get a second review of the finished diff. Start a new session, or a second agent, that has not seen your work. Give
   it the diff, this file and `.coderabbit.yaml`. Do not give it your notes or your reasoning. Ask it for real
   failures only: an input or a state, and the wrong result that a user would see.

3. Reproduce each failure it reports, then fix it. If you leave one, say why in the pull request.

4. Read your whole diff once more. Take out debug output, every change that the pull request does not need, and every
   comment over two lines.

5. Fill in the pull request template, and check that the base is `beta` of `chodeus/appdata.cleanup.ng`.

## The pull request

- The title starts with `fix:`, `feat:`, `docs:`, `test:` or `ci:`, then says in plain words what a user gets. A pull
  request of one commit gives that commit the same subject. The release notes start from it.
- The text says what changes and how you tested it, in a few lines.
- The commits and the text describe the change and nothing else: no tool signature, no `Co-authored-by` line for a
  tool, no link to a chat session.
