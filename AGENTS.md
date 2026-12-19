# Notes for code agents

## Known issues (won't fix)

Before reporting a bug or a security issue, read [known-issues/README.md](known-issues/README.md). Do not report the issues listed there again, unless a change makes one worse than its file describes.

## Translations

Do not use `SwpmUtils::_()` or `SwpmUtils::e()` in new or changed code. Translation tools cannot extract strings from them. Use the standard WordPress functions (`__()`, `esc_html__()`, `esc_html_e()`, `esc_attr_e()`, `_n()`, or `printf()` with a `/* translators: */` comment) with the literal text domain `'simple-membership'`. Choose the escaping function that fits where the text is output. When you edit a line that still uses the old functions, convert it.

## Tests

[tests/TESTS.md](tests/TESTS.md) lists what the "Plugin Tests" GitHub Actions workflow covers. Update it when you add or change a test.
