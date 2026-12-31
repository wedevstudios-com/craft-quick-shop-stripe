# Working on Quick Shop Stripe

The add-on uses only `wedevstudios\quickshop\api` of Quick Shop; a test checks that. See `docs/add-ons.md` there.

Its tests need Quick Shop's repository in `../quick-shop`, and test sites in `../../qshop-craft4`, `qshop-craft5` and
`qshop-craft6` that have both plugins (as path repositories) and Pest. Quick Shop's DEVELOPMENT.md says how they're made.
The tests have their own databases, with `_3` after the names of Quick Shop's.

| What | How |
|---|---|
| Tests on Craft 4, 5 and 6 at once | `tests/run` |
| On one, or only some | `tests/run 5 --filter=refund` |
| On another database | `QSHOP_TEST_DB=mysql tests/run`, or `mariadb` |
| Static analysis and coding standard | `tests/static`, with `--fix` for the latter |

The tests talk to a pretended Stripe, `tests/Support/FakeStripe.php`. `BrowserTest` opens the checkout in a browser, with a
pretended Stripe.js. It's skipped when Quick Shop's npm packages aren't installed.

Texts are in English in the source, and in `src/translations` for each language. A test finds those that are missing.

`Client::VERSION` and `Stripe::SCRIPT` belong to the same release of Stripe's API. Change them together, and read Stripe's
changelog first.
