---
paths:
  - "lib/Pdf/**"
  - "lib/Service/AttachmentService.php"
  - "lib/Service/MessageText.php"
  - "tests/unit/Pdf/**"
  - "composer.json"
---

# PDF attachments

- **Never use prinsfrank/pdfparser's `getMarkdown()`.** It inlines every link
  target, and a FlixBus boarding pass's manage-my-booking link carries an
  `auth_token` — which would then sit in `body_text` and go to the model. Text
  only, through `PrinsPdfReader`.
- **Owner-only PDFs are read without a password**: prinsfrank/pdfparser tries
  the empty user password itself, and decrypts RC4 since 4.10 (before that it
  failed to inflate RC4 streams). `PrinsPdfReaderTest::testAnOwnerOnlyFileIsReadWithoutAPassword`
  pins it. `PrinsPdfReader` still reports any failure on a file carrying
  `/Encrypt` as `encrypted`. Ghostscript writes only RC4, so AES was not tested.
- **The encrypted fixtures are Ghostscript rewrites of `columns.pdf`**, which
  merge each row into one text run: their column gaps read as spaces, not
  tabs, with or without encryption.
- **`ext-gd` is declared in `composer.json`'s `config.platform`**, not
  installed. prinsfrank requires GD for image rasterising, which this app never
  calls, and Nextcloud requires GD anyway; the declaration lets Composer resolve
  on a machine without it. The PDF tests run without GD.
