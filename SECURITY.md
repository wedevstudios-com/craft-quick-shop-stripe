# Security

## Reporting a problem

If you find a security problem in Quick Shop Stripe, please don't open a public issue. Report it privately, in one of
these ways:

- GitHub's private vulnerability reporting, under **Security → Report a vulnerability** in this repository;
- an email to support@wedevstudios.com with "Security" in the subject.

Please include:

- the version of Quick Shop Stripe and of Craft;
- what an attacker could do, and what they need for it (a visitor, a signed-in user with which permissions, an
  admin);
- the steps to reproduce it, or a proof of concept.

We confirm that we got your report, and keep you informed until it's fixed. Once a fix is released, we say so in
the [changelog](CHANGELOG.md) under "Security", and credit you if you like.

Please give us time to release a fix before you disclose the problem, and don't test on sites that aren't yours.

## Supported versions

Fixes go into the latest release. Update to it to get them.

## What's in scope

- how payments, refunds and disputes are looked up at Stripe, and which messages the add-on believes;
- how keys are kept, and what the pages show of them;
- what one customer could learn of another's saved cards.

Problems in Quick Shop itself belong in [its repository](https://github.com/wedevstudios-com/craft-quick-shop), and those
in Craft or at Stripe belong to them.
